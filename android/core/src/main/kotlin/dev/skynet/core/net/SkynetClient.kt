package dev.skynet.core.net

import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.json.Json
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

/**
 * Client for the app's /mobile API. [baseUrl] already ends in /mobile.
 * Every call but [pair] sends the device token as a Bearer token.
 */
class SkynetClient(
    private val baseUrl: String,
    private val token: String? = null,
    private val http: OkHttpClient = defaultHttp,
) : SkynetApi, ChatApi, VoiceApi, SettingsApi {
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
