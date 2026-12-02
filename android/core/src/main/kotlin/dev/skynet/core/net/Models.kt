package dev.skynet.core.net

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/** A paired phone, as the server describes it. */
@Serializable
data class DeviceInfo(
    val id: Int,
    val name: String,
    val scopes: List<String>,
    @SerialName("paired_at") val pairedAt: String? = null,
) {
    fun hasScope(scope: String): Boolean = scope in scopes
}

@Serializable
data class PairResponse(val token: String, val device: DeviceInfo)

@Serializable
data class ServerInfo(val name: String, val timezone: String)

@Serializable
data class MeResponse(val device: DeviceInfo, val server: ServerInfo)

@Serializable
internal data class PairRequest(
    val code: String,
    @SerialName("device_name") val deviceName: String?,
)

@Serializable
internal data class ErrorBody(val error: String? = null, val message: String? = null)

/** Scopes a device can be paired with (`device:pair`, `device:pair --lab`). */
object Scopes {
    const val CHAT = "chat"
    const val LAB = "lab"
}
