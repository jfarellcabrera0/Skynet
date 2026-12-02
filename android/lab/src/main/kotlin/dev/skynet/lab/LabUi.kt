package dev.skynet.lab

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Card
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.unit.dp
import dev.skynet.core.chat.ChatError
import dev.skynet.core.chat.ChatViewModel
import dev.skynet.core.chat.chatErrorText
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject

/** A scrolling tab body with the lab's spacing. */
@Composable
fun LabPage(content: @Composable ColumnScope.() -> Unit) {
    Column(
        Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
        content = content,
    )
}

/** Metric tiles, like the PC lab's MetricGrid. Null values show as "—". */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun Metrics(vararg items: Pair<String, String?>) {
    FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        items.forEach { (label, value) ->
            Card(Modifier.widthIn(min = 100.dp)) {
                Column(Modifier.padding(horizontal = 12.dp, vertical = 8.dp)) {
                    Text(label, style = MaterialTheme.typography.labelSmall)
                    Text(value ?: "—", style = MaterialTheme.typography.titleMedium)
                }
            }
        }
    }
}

@Composable
fun JsonField(label: String, value: String, onChange: (String) -> Unit, minLines: Int = 4) {
    OutlinedTextField(
        value = value,
        onValueChange = onChange,
        label = { Text(label) },
        minLines = minLines,
        textStyle = TextStyle(fontFamily = FontFamily.Monospace, fontSize = MaterialTheme.typography.bodySmall.fontSize),
        modifier = Modifier.fillMaxWidth(),
    )
}

@Composable
fun MonoBlock(text: String) {
    Text(text, style = MaterialTheme.typography.bodySmall, fontFamily = FontFamily.Monospace)
}

/** An error line for a failed lab call. */
@Composable
fun LabError(error: Throwable?) {
    error ?: return
    val known = (error as? Exception)?.let { ChatViewModel.classify(it) }
    Text(
        if (known != null && known != ChatError.Server) chatErrorText(known) else error.message ?: error.toString(),
        color = MaterialTheme.colorScheme.error,
        style = MaterialTheme.typography.bodyMedium,
    )
}

val prettyJson = Json { prettyPrint = true }

fun pretty(element: JsonElement?): String =
    element?.let { prettyJson.encodeToString(JsonElement.serializer(), it) } ?: "—"

/** Parse an editor's text as a JSON object; throws with a readable message. */
fun parseObject(label: String, text: String): JsonObject = try {
    Json.parseToJsonElement(text.ifBlank { "{}" }).jsonObject
} catch (e: Exception) {
    throw IllegalArgumentException("$label: JSON no válido (${e.message?.take(80)})")
}

fun ms(value: Double?): String? = value?.let { if (it >= 1000) "%.2f s".format(it / 1000) else "%.0f ms".format(it) }

fun num(value: Double?, digits: Int = 1): String? = value?.let { "%.${digits}f".format(it) }

/** p50 / min / max of repeated runs, like the PC lab's Brain tab. */
data class Spread(val p50: Double, val min: Double, val max: Double)

fun spread(values: List<Double>): Spread? {
    if (values.isEmpty()) return null
    val sorted = values.sorted()
    val mid = sorted.size / 2
    val p50 = if (sorted.size % 2 == 1) sorted[mid] else (sorted[mid - 1] + sorted[mid]) / 2
    return Spread(p50, sorted.first(), sorted.last())
}
