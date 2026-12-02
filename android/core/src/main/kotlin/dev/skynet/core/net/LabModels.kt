package dev.skynet.core.net

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject

// Wire types of the model lab (tools/model-lab/shared/api.ts), reached
// through /mobile/lab/*. Field names follow the lab's camelCase.

@Serializable
data class ServiceHealth(
    val name: String,
    val ok: Boolean,
    val status: String = "",
    val latencyMs: Double? = null,
    val model: String? = null,
)

@Serializable
data class LabHealth(val services: List<ServiceHealth> = emptyList())

@Serializable
data class GpuSample(
    val name: String,
    val utilizationPct: Double = 0.0,
    val memoryUsedMiB: Double = 0.0,
    val memoryTotalMiB: Double = 0.0,
    val temperatureC: Double? = null,
    val powerW: Double? = null,
)

@Serializable
data class ContainerUsage(
    val service: String,
    val state: String = "",
    val cpuPct: Double = 0.0,
    val memMiB: Double = 0.0,
    val memLimitMiB: Double = 0.0,
)

@Serializable
data class BrainServerStats(
    val requestsProcessing: Double? = null,
    val avgPrefillTps: Double? = null,
    val avgDecodeTps: Double? = null,
    val nCtx: Double? = null,
)

@Serializable
data class SystemSnapshot(
    val at: Long = 0,
    val gpus: List<GpuSample> = emptyList(),
    val gpuError: String? = null,
    val containers: List<ContainerUsage> = emptyList(),
    val containersError: String? = null,
    val brain: BrainServerStats? = null,
)

@Serializable
data class LabMessage(val role: String, val content: String)

@Serializable
data class BrainRequest(
    val messages: List<LabMessage>,
    val thinking: Boolean,
    val temperature: Double? = null,
    @SerialName("top_p") val topP: Double? = null,
    @SerialName("top_k") val topK: Int? = null,
    @SerialName("max_tokens") val maxTokens: Int? = null,
)

@Serializable
data class BrainTimings(
    val promptTokens: Int = 0,
    val promptPerSecond: Double = 0.0,
    val predictedTokens: Int = 0,
    val predictedPerSecond: Double = 0.0,
    val cachedTokens: Int = 0,
)

@Serializable
data class BrainUsage(val promptTokens: Int = 0, val completionTokens: Int = 0, val totalTokens: Int = 0)

@Serializable
data class BrainRunMetrics(
    val ttftMs: Double? = null,
    val ttfaMs: Double? = null,
    val totalMs: Double = 0.0,
    val usage: BrainUsage? = null,
    val clientTokensPerSecond: Double? = null,
    val server: BrainTimings? = null,
    val finishReason: String? = null,
)

/** One server-sent event of a brain run. */
sealed interface BrainEvent {
    data class Reasoning(val text: String) : BrainEvent
    data class Content(val text: String) : BrainEvent
    data class Metrics(val metrics: BrainRunMetrics) : BrainEvent
    data class Error(val message: String) : BrainEvent
}

@Serializable
data class SttRunMetrics(val totalMs: Double = 0.0, val audioSec: Double = 0.0, val rtf: Double? = null, val language: String? = null)

@Serializable
data class SttResponse(val text: String, val metrics: SttRunMetrics)

@Serializable
data class LabTtsRequest(
    val engine: String = "llama",
    val input: String,
    val lang: String? = "es",
    val stream: Boolean = false,
)

@Serializable
data class TtsRunMetrics(
    val ttfbMs: Double? = null,
    val totalMs: Double = 0.0,
    val audioSec: Double = 0.0,
    val rtf: Double? = null,
    val charsPerSecond: Double? = null,
)

@Serializable
data class LabTtsResponse(val audioB64: String, val mime: String = "audio/wav", val metrics: TtsRunMetrics)

@Serializable
data class DecisionRequest(val state: JsonObject, val questions: JsonObject, val model: String? = null)

@Serializable
data class DecisionMetrics(val totalMs: Double = 0.0, val model: String? = null, val inputTokens: Int? = null)

@Serializable
data class DecisionResponse(val result: JsonElement? = null, val metrics: DecisionMetrics)

/** One tool as the app's /tools lists it. */
@Serializable
data class LabTool(
    val name: String,
    val description: String,
    val schema: JsonObject? = null,
    val effect: String = "read",
    val example: JsonObject? = null,
)

@Serializable
data class LabToolsResponse(val tools: List<LabTool> = emptyList())

@Serializable
data class ToolRunResponse(
    val name: String? = null,
    val result: JsonElement? = null,
    val effect: String? = null,
    @SerialName("duration_ms") val durationMs: Double? = null,
    val error: String? = null,
    val message: String? = null,
    val validation: List<String>? = null,
)

@Serializable
internal data class ToolRunRequest(val arguments: JsonObject)
