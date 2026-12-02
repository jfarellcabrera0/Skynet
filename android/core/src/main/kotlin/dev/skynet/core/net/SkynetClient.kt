package dev.skynet.core.net

import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.json.Json
import okhttp3.MediaType.Companion.toMediaType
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

/**
 * Client for the app's /mobile API. [baseUrl] already ends in /mobile.
 * Every call but [pair] sends the device token as a Bearer token.
 */
class SkynetClient(
    private val baseUrl: String,
    private val token: String? = null,
    private val http: OkHttpClient = defaultHttp,
) : SkynetApi {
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
        Request.Builder()
            .url(baseUrl.trimEnd('/') + path)
            .header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }

    private suspend fun execute(request: Request): String = withContext(Dispatchers.IO) {
        val response = try {
            http.newCall(request).execute()
        } catch (e: IOException) {
            throw SkynetUnreachableException(e)
        }

        response.use {
            val body = it.body?.string().orEmpty()
            if (!it.isSuccessful) {
                val error = runCatching { json.decodeFromString(ErrorBody.serializer(), body) }.getOrNull()
                throw SkynetApiException(it.code, error?.error, error?.message)
            }
            body
        }
    }

    companion object {
        private val JSON = "application/json".toMediaType()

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
