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

/** One tool the brain called in a turn, with what it got back. */
@Serializable
data class ToolCall(
    val name: String,
    val arguments: kotlinx.serialization.json.JsonElement? = null,
    val result: kotlinx.serialization.json.JsonElement? = null,
    @SerialName("duration_ms") val durationMs: Double? = null,
)

/** A stored message: what `/chat/history` and the turn's `history` return. */
@Serializable
data class HistoryMessage(
    val role: String,
    val content: String,
    @SerialName("tool_trace") val toolTrace: List<ToolCall>? = null,
)

@Serializable
data class TurnMetrics(
    @SerialName("brain_calls") val brainCalls: Int = 0,
    @SerialName("brain_ms") val brainMs: Double = 0.0,
    @SerialName("tools_ms") val toolsMs: Double = 0.0,
)

@Serializable
data class TurnTimings(
    @SerialName("stt_ms") val sttMs: Double? = null,
    @SerialName("total_ms") val totalMs: Double? = null,
)

/** The answer to one chat turn (`POST /chat`). */
@Serializable
data class ChatResponse(
    val reply: String,
    @SerialName("tool_calls") val toolCalls: List<ToolCall> = emptyList(),
    @SerialName("session_id") val sessionId: String? = null,
    val history: List<HistoryMessage> = emptyList(),
    val metrics: TurnMetrics? = null,
    val input: String? = null,
    val transcript: String? = null,
    val timings: TurnTimings? = null,
)

@Serializable
data class HistoryResponse(
    @SerialName("session_id") val sessionId: String? = null,
    val history: List<HistoryMessage> = emptyList(),
)

/** A chat thread to pick from. */
@Serializable
data class ChatSession(
    @SerialName("session_id") val sessionId: String,
    val title: String,
    val preview: String,
    @SerialName("message_count") val messageCount: Int,
    @SerialName("updated_at") val updatedAt: String? = null,
)

@Serializable
data class SessionsResponse(val sessions: List<ChatSession> = emptyList())

@Serializable
internal data class ChatRequest(
    val message: String,
    @SerialName("session_id") val sessionId: String?,
    val tools: List<String>? = null,
)

@Serializable
internal data class TtsRequest(val text: String)

/** Whether a hands-free clip woke Skynet, and the command said after the wake word. */
@Serializable
data class WakeResponse(val matched: Boolean, val command: String = "", val transcript: String? = null)
