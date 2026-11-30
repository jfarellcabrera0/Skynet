package dev.skynet.core.pairing

import java.net.URI
import java.net.URLDecoder

/**
 * What the pairing QR code from `php artisan device:pair` holds:
 * `skynet://pair?url=<base URL of /mobile>&code=<one-time code>`.
 */
data class PairingLink(val baseUrl: String, val code: String) {

    companion object {
        private val CODE = Regex("^[A-Za-z0-9]{8,255}$")

        /** Null when [raw] isn't a valid pairing link. */
        fun parse(raw: String): PairingLink? {
            val uri = runCatching { URI(raw.trim()) }.getOrNull() ?: return null
            if (!uri.scheme.equals("skynet", ignoreCase = true) || uri.authority != "pair") return null

            val query = (uri.rawQuery ?: return null)
                .split('&')
                .mapNotNull { pair ->
                    val key = pair.substringBefore('=', missingDelimiterValue = "")
                    if (key.isEmpty()) null else key to decode(pair.substringAfter('='))
                }
                .toMap()

            val baseUrl = query["url"]?.trimEnd('/') ?: return null
            val code = query["code"] ?: return null
            if (!isServerUrl(baseUrl) || !CODE.matches(code)) return null

            return PairingLink(baseUrl, code)
        }

        private fun isServerUrl(url: String): Boolean {
            val parsed = runCatching { URI(url) }.getOrNull() ?: return false
            return parsed.scheme in setOf("http", "https") && !parsed.host.isNullOrBlank()
        }

        private fun decode(value: String): String = URLDecoder.decode(value, Charsets.UTF_8.name())
    }
}
