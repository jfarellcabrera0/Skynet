package dev.skynet.core.net

import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlin.coroutines.coroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.HttpUrl.Companion.toHttpUrl
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody

/** The server answered with an error status (`{"error": "..."}` in the body). */
class SkynetApiException(val status: Int, val error: String?, message: String?) :
    Exception(message ?: error ?: "HTTP $status")

/** The server couldn't be reached at all (Tailscale off, PC asleep, wrong URL). */
class SkynetUnreachableException(cause: IOException) : Exception(cause.message, cause)

/** The /mobile API; [SkynetClient] over HTTP, fakes in tests. */
interface SkynetApi {
    /** Trade a one-time pairing code for a device token. */
    suspend fun pair(code: String, deviceName: String?): PairResponse

    /** Who this token is, and that the server answers. */
    suspend fun me(): MeResponse

    /** Revoke this device's own token (unpairing). */
    suspend fun revoke()
}

/** Chat turns and threads; [SkynetClient] over HTTP, fakes in tests. */
interface ChatApi {
    /** One text turn. [tools] limits the tools offered (null = all of them). */
    suspend fun chat(message: String, sessionId: String?, tools: List<String>? = null): ChatResponse

    /** One spoken turn: the PC transcribes [wav] with Whisper, then runs the same turn. */
    suspend fun chatAudio(wav: ByteArray, sessionId: String?, tools: List<String>? = null): ChatResponse

    suspend fun history(sessionId: String?, limit: Int = 100): HistoryResponse

    suspend fun sessions(): SessionsResponse

    /** Speak [text] with the PC's TTS; returns the audio bytes (WAV). */
    suspend fun tts(text: String): ByteArray
}

/** Hands-free wake word check on the PC; [SkynetClient] over HTTP. */
interface VoiceApi {
    /** Did this short clip (16 kHz WAV) hold the wake word, and what followed it? */
    suspend fun wake(wav: ByteArray): WakeResponse
}

/** Ajustes: Google accounts, tools, OwnTracks, integrations. */
interface SettingsApi {
    suspend fun googleAccounts(): GoogleAccountsResponse
    suspend fun googleLink(): GoogleLinkResponse
    suspend fun syncGoogleAccount(id: Int): GoogleAccountInfo
    suspend fun selectCalendar(id: Int, selected: Boolean)
    suspend fun disconnectGoogleAccount(id: Int)
    suspend fun tools(): ToolSettingsResponse
    suspend fun updateTool(name: String, enabled: Boolean? = null, preapproved: Boolean? = null): ToolSettingsResponse
    suspend fun owntracks(): OwntracksStatus
    suspend fun integrations(): IntegrationsResponse
}

/** The test lab: model tabs through /mobile/lab, tools through /mobile/tools. */
interface LabApi {
    suspend fun labHealth(): LabHealth
    suspend fun labSystem(): SystemSnapshot
    /** Streams the brain's events to [onEvent] until the run ends. */
    suspend fun labBrain(request: BrainRequest, onEvent: (BrainEvent) -> Unit)
    suspend fun labStt(wav: ByteArray, language: String? = "es"): SttResponse
    suspend fun labTts(request: LabTtsRequest): LabTtsResponse
    suspend fun labDecision(request: DecisionRequest): DecisionResponse
    suspend fun labTools(): LabToolsResponse
    /** A direct run, no brain; validation errors come back in the response, not as exceptions. */
    suspend fun runTool(name: String, arguments: kotlinx.serialization.json.JsonObject): ToolRunResponse
}

/**
 * Client for the app's /mobile API. [baseUrl] already ends in /mobile.
 * Every call but [pair] sends the device token as a Bearer token.
 */
class SkynetClient(
    private val baseUrl: String,
    private val token: String? = null,
    private val http: OkHttpClient = defaultHttp,
) : SkynetApi, ChatApi, VoiceApi, SettingsApi, LabApi {
    override suspend fun labHealth(): LabHealth = json.decodeFromString(LabHealth.serializer(), get("/lab/health"))

    override suspend fun labSystem(): SystemSnapshot = json.decodeFromString(SystemSnapshot.serializer(), get("/lab/system"))

    override suspend fun labBrain(request: BrainRequest, onEvent: (BrainEvent) -> Unit) = withContext(Dispatchers.IO) {
        val body = json.encodeToString(BrainRequest.serializer(), request).toRequestBody(JSON)
        val call = request("/lab/brain").header("Accept", "text/event-stream").post(body).build()
        val response = try {
            http.newCall(call).execute()
        } catch (e: IOException) {
            throw SkynetUnreachableException(e)
        }
        response.use {
            if (!it.isSuccessful) {
                val error = runCatching { json.decodeFromString(ErrorBody.serializer(), it.body?.string().orEmpty()) }.getOrNull()
                throw SkynetApiException(it.code, error?.error, error?.message)
            }
            val source = it.body?.source() ?: return@use
            try {
                while (true) {
                    coroutineContext.ensureActive()
                    val line = source.readUtf8Line() ?: break
                    if (line.startsWith("data:")) parseBrainEvent(line.removePrefix("data:").trim())?.let(onEvent)
                }
            } catch (e: IOException) {
                throw SkynetUnreachableException(e)
            }
        }
    }

    override suspend fun labStt(wav: ByteArray, language: String?): SttResponse {
        val url = (baseUrl.trimEnd('/') + "/lab/stt").toHttpUrl().newBuilder()
            .apply { language?.let { addQueryParameter("language", it) } }
            .build()
        val call = authorized(Request.Builder().url(url)).post(wav.toRequestBody(WAV)).build()
        return json.decodeFromString(SttResponse.serializer(), execute(call))
    }

    override suspend fun labTts(request: LabTtsRequest): LabTtsResponse {
        val body = json.encodeToString(LabTtsRequest.serializer(), request).toRequestBody(JSON)
        return json.decodeFromString(LabTtsResponse.serializer(), post("/lab/tts", body))
    }

    override suspend fun labDecision(request: DecisionRequest): DecisionResponse {
        val body = json.encodeToString(DecisionRequest.serializer(), request).toRequestBody(JSON)
        return json.decodeFromString(DecisionResponse.serializer(), post("/lab/decision", body))
    }

    override suspend fun labTools(): LabToolsResponse = json.decodeFromString(LabToolsResponse.serializer(), get("/tools"))

    override suspend fun runTool(name: String, arguments: kotlinx.serialization.json.JsonObject): ToolRunResponse {
        val body = json.encodeToString(ToolRunRequest.serializer(), ToolRunRequest(arguments)).toRequestBody(JSON)
        return try {
            json.decodeFromString(ToolRunResponse.serializer(), post("/tools/$name", body))
        } catch (e: SkynetApiException) {
            if (e.status == 422 || e.status == 404) ToolRunResponse(name = name, error = e.error, message = e.message) else throw e
        }
    }

    override suspend fun googleAccounts(): GoogleAccountsResponse =
        json.decodeFromString(GoogleAccountsResponse.serializer(), get("/google/accounts"))

    override suspend fun googleLink(): GoogleLinkResponse =
        json.decodeFromString(GoogleLinkResponse.serializer(), post("/google/link", "{}".toRequestBody(JSON)))

    override suspend fun syncGoogleAccount(id: Int): GoogleAccountInfo =
        json.decodeFromString(GoogleAccountResponse.serializer(), post("/google/accounts/$id/sync", "{}".toRequestBody(JSON))).account

    override suspend fun selectCalendar(id: Int, selected: Boolean) {
        val body = json.encodeToString(SelectCalendarRequest.serializer(), SelectCalendarRequest(selected)).toRequestBody(JSON)
        execute(request("/google/calendars/$id").patch(body).build())
    }

    override suspend fun disconnectGoogleAccount(id: Int) {
        execute(request("/google/accounts/$id").delete().build())
    }

    override suspend fun tools(): ToolSettingsResponse =
        json.decodeFromString(ToolSettingsResponse.serializer(), get("/settings/tools"))

    override suspend fun updateTool(name: String, enabled: Boolean?, preapproved: Boolean?): ToolSettingsResponse {
        val body = json.encodeToString(ToolUpdateRequest.serializer(), ToolUpdateRequest(enabled, preapproved)).toRequestBody(JSON)
        return json.decodeFromString(ToolSettingsResponse.serializer(), execute(request("/settings/tools/$name").patch(body).build()))
    }

    override suspend fun owntracks(): OwntracksStatus =
        json.decodeFromString(OwntracksStatus.serializer(), get("/settings/owntracks"))

    override suspend fun integrations(): IntegrationsResponse =
        json.decodeFromString(IntegrationsResponse.serializer(), get("/settings/integrations"))

    override suspend fun wake(wav: ByteArray): WakeResponse {
        val form = MultipartBody.Builder().setType(MultipartBody.FORM)
            .addFormDataPart("audio", "wake.wav", wav.toRequestBody(WAV))
            .build()
        return json.decodeFromString(WakeResponse.serializer(), post("/voice/wake", form))
    }

    override suspend fun chat(message: String, sessionId: String?, tools: List<String>?): ChatResponse {
        val body = json.encodeToString(ChatRequest.serializer(), ChatRequest(message, sessionId, tools))
        return json.decodeFromString(ChatResponse.serializer(), post("/chat", body.toRequestBody(JSON)))
    }

    override suspend fun chatAudio(wav: ByteArray, sessionId: String?, tools: List<String>?): ChatResponse {
        val form = MultipartBody.Builder().setType(MultipartBody.FORM)
            .addFormDataPart("audio", "turn.wav", wav.toRequestBody(WAV))
            .apply {
                sessionId?.let { addFormDataPart("session_id", it) }
                // Multipart can't send an empty list; one blank entry means "no tools".
                tools?.let { list -> if (list.isEmpty()) addFormDataPart("tools[]", "") else list.forEach { addFormDataPart("tools[]", it) } }
            }
            .build()
        return json.decodeFromString(ChatResponse.serializer(), post("/chat", form))
    }

    override suspend fun history(sessionId: String?, limit: Int): HistoryResponse {
        val url = (baseUrl.trimEnd('/') + "/chat/history").toHttpUrl().newBuilder()
            .apply { sessionId?.let { addQueryParameter("session_id", it) } }
            .addQueryParameter("limit", limit.toString())
            .build()
        return json.decodeFromString(HistoryResponse.serializer(), execute(authorized(Request.Builder().url(url)).get().build()))
    }

    override suspend fun sessions(): SessionsResponse =
        json.decodeFromString(SessionsResponse.serializer(), get("/chat/sessions"))

    override suspend fun tts(text: String): ByteArray {
        val body = json.encodeToString(TtsRequest.serializer(), TtsRequest(text)).toRequestBody(JSON)
        return executeBytes(request("/tts").post(body).build())
    }

    override suspend fun pair(code: String, deviceName: String?): PairResponse {
        val body = json.encodeToString(PairRequest.serializer(), PairRequest(code, deviceName))
        return json.decodeFromString(PairResponse.serializer(), post("/pair", body.toRequestBody(JSON)))
    }

    override suspend fun me(): MeResponse =
        json.decodeFromString(MeResponse.serializer(), get("/me"))

    override suspend fun revoke() {
        execute(request("/me").delete().build())
    }

    private suspend fun get(path: String): String =
        execute(request(path).get().build())

    private suspend fun post(path: String, body: RequestBody): String =
        execute(request(path).post(body).build())

    private fun request(path: String): Request.Builder =
        authorized(Request.Builder().url(baseUrl.trimEnd('/') + path))

    private fun authorized(builder: Request.Builder): Request.Builder =
        builder
            .header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }

    private suspend fun execute(request: Request): String =
        executeBytes(request).decodeToString()

    private suspend fun executeBytes(request: Request): ByteArray = withContext(Dispatchers.IO) {
        val response = try {
            http.newCall(request).execute()
        } catch (e: IOException) {
            throw SkynetUnreachableException(e)
        }

        response.use {
            val body = try {
                it.body?.bytes() ?: ByteArray(0)
            } catch (e: IOException) {
                throw SkynetUnreachableException(e)
            }
            if (!it.isSuccessful) {
                val error = runCatching { json.decodeFromString(ErrorBody.serializer(), body.decodeToString()) }.getOrNull()
                throw SkynetApiException(it.code, error?.error, error?.message)
            }
            body
        }
    }

    companion object {
        /** One `data:` line of the lab's brain stream; null for anything unknown. */
        internal fun parseBrainEvent(data: String): BrainEvent? {
            val obj = runCatching { json.parseToJsonElement(data).jsonObject }.getOrNull() ?: return null
            val text = obj["text"]?.jsonPrimitive?.contentOrNull.orEmpty()
            return when (obj["type"]?.jsonPrimitive?.contentOrNull) {
                "reasoning" -> BrainEvent.Reasoning(text)
                "content" -> BrainEvent.Content(text)
                "metrics" -> obj["metrics"]?.let { BrainEvent.Metrics(json.decodeFromJsonElement(BrainRunMetrics.serializer(), it)) }
                "error" -> BrainEvent.Error(obj["message"]?.jsonPrimitive?.contentOrNull ?: "error")
                else -> null
            }
        }

        private val JSON = "application/json".toMediaType()
        private val WAV = "audio/wav".toMediaType()

        internal val json = Json {
            ignoreUnknownKeys = true
            explicitNulls = false
        }

        /** A chat turn can run several brain and tool calls on the PC, so reads wait long. */
        val defaultHttp: OkHttpClient by lazy {
            OkHttpClient.Builder()
                .connectTimeout(10, TimeUnit.SECONDS)
                .readTimeout(180, TimeUnit.SECONDS)
                .writeTimeout(60, TimeUnit.SECONDS)
                .build()
        }
    }
}
