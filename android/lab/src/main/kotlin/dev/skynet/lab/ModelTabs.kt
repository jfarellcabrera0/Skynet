package dev.skynet.lab

import android.util.Base64
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.ui.unit.dp
import dev.skynet.core.net.BrainEvent
import dev.skynet.core.net.BrainRequest
import dev.skynet.core.net.BrainRunMetrics
import dev.skynet.core.net.DecisionRequest
import dev.skynet.core.net.DecisionResponse
import dev.skynet.core.net.LabApi
import dev.skynet.core.net.LabHealth
import dev.skynet.core.net.LabMessage
import dev.skynet.core.net.LabTtsRequest
import dev.skynet.core.net.LabTtsResponse
import dev.skynet.core.net.SttResponse
import dev.skynet.core.net.SystemSnapshot
import dev.skynet.core.voice.SettingSwitch
import dev.skynet.core.voice.PushToTalkButton
import dev.skynet.core.voice.Speaker
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/** GPU, brain averages and containers, polled every 2 s while the tab is open (the PC lab's sidebar). */
@Composable
fun SystemTab(api: LabApi) {
    var snapshot by remember { mutableStateOf<SystemSnapshot?>(null) }
    var health by remember { mutableStateOf<LabHealth?>(null) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LaunchedEffect(api) {
        health = runCatching { api.labHealth() }.getOrNull()
        while (true) {
            runCatching { api.labSystem() }
                .onSuccess { snapshot = it; error = null }
                .onFailure { error = it }
            delay(2_000)
        }
    }

    LabPage {
        LabError(error)
        snapshot?.let { s ->
            s.gpus.forEach { gpu ->
                Text(gpu.name, style = MaterialTheme.typography.titleMedium)
                LinearProgressIndicator(progress = { (gpu.utilizationPct / 100).toFloat() }, modifier = Modifier.fillMaxWidth())
                Metrics(
                    "GPU" to "%.0f %%".format(gpu.utilizationPct),
                    "VRAM" to "%.1f / %.1f GB".format(gpu.memoryUsedMiB / 1024, gpu.memoryTotalMiB / 1024),
                    "Temp." to gpu.temperatureC?.let { "%.0f °C".format(it) },
                    "Potencia" to gpu.powerW?.let { "%.0f W".format(it) },
                )
            }
            s.gpuError?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
            s.brain?.let { b ->
                Text("Brain (llama-server)", style = MaterialTheme.typography.titleMedium)
                Metrics(
                    "Prefill" to b.avgPrefillTps?.let { "%.0f tok/s".format(it) },
                    "Decode" to b.avgDecodeTps?.let { "%.1f tok/s".format(it) },
                    "En curso" to num(b.requestsProcessing, 0),
                    "n_ctx" to num(b.nCtx, 0),
                )
            }
            if (s.containers.isNotEmpty()) {
                Text("Contenedores", style = MaterialTheme.typography.titleMedium)
                s.containers.forEach { c ->
                    Row(Modifier.fillMaxWidth()) {
                        Text(c.service, Modifier.weight(1f), style = MaterialTheme.typography.bodyMedium)
                        Text("%.0f %% · %.0f MiB".format(c.cpuPct, c.memMiB), style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
            s.containersError?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
        }
        health?.let { h ->
            HorizontalDivider()
            Text("Servicios", style = MaterialTheme.typography.titleMedium)
            h.services.forEach { svc ->
                Row(Modifier.fillMaxWidth()) {
                    Text((if (svc.ok) "● " else "○ ") + svc.name, Modifier.weight(1f), color = if (svc.ok) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.error)
                    Text(listOfNotNull(svc.model, ms(svc.latencyMs)).joinToString(" · "), style = MaterialTheme.typography.bodySmall)
                }
            }
        }
    }
}

/** Stream a completion, optionally N times, with the lab's timing metrics. */
@Composable
fun BrainTab(api: LabApi) {
    val scope = rememberCoroutineScope()
    var system by rememberSaveable { mutableStateOf("Eres Skynet, un asistente personal. Responde en español.") }
    var prompt by rememberSaveable { mutableStateOf("Explica en dos frases qué es un LLM.") }
    var thinking by rememberSaveable { mutableStateOf(false) }
    var repeat by rememberSaveable { mutableStateOf("1") }
    var maxTokens by rememberSaveable { mutableStateOf("512") }
    var reasoning by remember { mutableStateOf("") }
    var content by remember { mutableStateOf("") }
    var metrics by remember { mutableStateOf<BrainRunMetrics?>(null) }
    val totals = remember { mutableStateListOf<Double>() }
    var running by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LabPage {
        OutlinedTextField(system, { system = it }, label = { Text("System") }, modifier = Modifier.fillMaxWidth(), minLines = 2)
        OutlinedTextField(prompt, { prompt = it }, label = { Text("Prompt") }, modifier = Modifier.fillMaxWidth(), minLines = 3)
        SettingSwitch("Thinking", thinking) { thinking = it }
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedTextField(repeat, { repeat = it.filter(Char::isDigit) }, label = { Text("Repetir") }, modifier = Modifier.weight(1f), keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
            OutlinedTextField(maxTokens, { maxTokens = it.filter(Char::isDigit) }, label = { Text("max_tokens") }, modifier = Modifier.weight(1f), keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number))
        }
        Button(
            enabled = !running && prompt.isNotBlank(),
            onClick = {
                running = true
                error = null
                totals.clear()
                scope.launch {
                    try {
                        repeat((repeat.toIntOrNull() ?: 1).coerceIn(1, 20)) {
                            reasoning = ""
                            content = ""
                            api.labBrain(
                                BrainRequest(
                                    messages = listOf(LabMessage("system", system), LabMessage("user", prompt)),
                                    thinking = thinking,
                                    // Qwen3.5 card presets (thinking on / off), as in the PC lab.
                                    temperature = if (thinking) 0.6 else 0.7,
                                    topP = if (thinking) 0.95 else 0.8,
                                    topK = 20,
                                    maxTokens = maxTokens.toIntOrNull(),
                                ),
                            ) { event ->
                                when (event) {
                                    is BrainEvent.Reasoning -> reasoning += event.text
                                    is BrainEvent.Content -> content += event.text
                                    is BrainEvent.Metrics -> { metrics = event.metrics; totals += event.metrics.totalMs }
                                    is BrainEvent.Error -> error = IllegalStateException(event.message)
                                }
                            }
                        }
                    } catch (e: Exception) {
                        error = e
                    } finally {
                        running = false
                    }
                }
            },
        ) { Text(if (running) "Generando…" else "Enviar") }
        LabError(error)
        metrics?.let { m ->
            Metrics(
                "TTFT" to ms(m.ttftMs),
                "1.ª respuesta" to ms(m.ttfaMs),
                "Total" to ms(m.totalMs),
                "Decode (srv)" to m.server?.let { "%.1f tok/s".format(it.predictedPerSecond) },
                "Prefill (srv)" to m.server?.let { "%.0f tok/s".format(it.promptPerSecond) },
                "Decode (cliente)" to m.clientTokensPerSecond?.let { "%.1f tok/s".format(it) },
                "Prompt" to m.usage?.promptTokens?.toString(),
                "Caché" to m.server?.cachedTokens?.toString(),
                "Salida" to m.usage?.completionTokens?.toString(),
            )
        }
        spread(totals.toList())?.takeIf { totals.size > 1 }?.let { s ->
            Metrics("Ejecuciones" to totals.size.toString(), "p50" to ms(s.p50), "mín." to ms(s.min), "máx." to ms(s.max))
        }
        if (reasoning.isNotEmpty()) {
            Card { Column(Modifier.padding(12.dp)) { Text("Razonamiento", style = MaterialTheme.typography.labelMedium); Text(reasoning, style = MaterialTheme.typography.bodySmall) } }
        }
        if (content.isNotEmpty()) Text(content, style = MaterialTheme.typography.bodyLarge)
    }
}

/** Hold to record, release to transcribe with whisper.cpp. */
@Composable
fun SttTab(api: LabApi) {
    val scope = rememberCoroutineScope()
    var result by remember { mutableStateOf<SttResponse?>(null) }
    var running by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LabPage {
        Text("Mantén pulsado el micrófono y habla; al soltar se transcribe en el PC.", style = MaterialTheme.typography.bodyMedium)
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            PushToTalkButton(enabled = !running, onRecorded = { wav ->
                running = true
                error = null
                scope.launch {
                    runCatching { api.labStt(wav, "es") }.onSuccess { result = it }.onFailure { error = it }
                    running = false
                }
            })
            if (running) Text("Transcribiendo…")
        }
        LabError(error)
        result?.let { r ->
            Metrics(
                "Latencia" to ms(r.metrics.totalMs),
                "Audio" to "%.1f s".format(r.metrics.audioSec),
                "RTF" to num(r.metrics.rtf, 2),
                "× tiempo real" to r.metrics.rtf?.takeIf { it > 0 }?.let { "%.1f×".format(1 / it) },
            )
            Text(r.text, style = MaterialTheme.typography.bodyLarge)
        }
    }
}

/** Synthesize with Qwen3-TTS (llama-server) or the optional PyTorch engine, and play it. */
@Composable
fun TtsTab(api: LabApi) {
    val context = LocalContext.current
    val speaker = remember(context) { Speaker(context) }
    val scope = rememberCoroutineScope()
    var text by rememberSaveable { mutableStateOf("Hola, soy Skynet. Esto es una prueba de síntesis de voz.") }
    var engine by rememberSaveable { mutableStateOf("llama") }
    var stream by rememberSaveable { mutableStateOf(false) }
    var result by remember { mutableStateOf<LabTtsResponse?>(null) }
    var running by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LabPage {
        OutlinedTextField(text, { text = it }, label = { Text("Texto") }, modifier = Modifier.fillMaxWidth(), minLines = 3)
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(selected = engine == "llama", onClick = { engine = "llama" }, label = { Text("llama-server") })
            FilterChip(selected = engine == "python", onClick = { engine = "python" }, label = { Text("tts-python") })
        }
        SettingSwitch("Streaming", stream) { stream = it }
        Button(enabled = !running && text.isNotBlank(), onClick = {
            running = true
            error = null
            scope.launch {
                try {
                    val r = api.labTts(LabTtsRequest(engine = engine, input = text, stream = stream))
                    result = r
                    speaker.play(Base64.decode(r.audioB64, Base64.DEFAULT))
                } catch (e: Exception) {
                    error = e
                } finally {
                    running = false
                }
            }
        }) { Text(if (running) "Sintetizando…" else "Sintetizar") }
        LabError(error)
        result?.let { r ->
            Metrics(
                "1.er byte" to ms(r.metrics.ttfbMs),
                "Total" to ms(r.metrics.totalMs),
                "Audio" to "%.1f s".format(r.metrics.audioSec),
                "RTF" to num(r.metrics.rtf, 2),
                "car./s" to num(r.metrics.charsPerSecond, 0),
            )
            TextButton(onClick = { scope.launch { speaker.play(Base64.decode(r.audioB64, Base64.DEFAULT)) } }) { Text("Volver a escuchar") }
        }
    }
}

/** The PC lab's Laya presets (typed questions: choice / score / noul). */
private val DECISION_PRESETS = linkedMapOf(
    "Router de herramientas" to (
        """{"mensaje": "¿Tengo algo en la agenda mañana por la tarde?"}""" to
            """{
  "herramienta": {"type": "choice", "instructions": "¿Qué herramienta necesita el asistente para responder a `mensaje`?",
    "criteria": {"calendario": "eventos, reuniones, agenda, disponibilidad", "correo": "emails, Gmail, bandeja de entrada, responder correos", "pedidos": "Amazon, envíos, paquetes, seguimiento", "notas": "Obsidian, guardar o buscar notas personales", "web": "buscar información pública en internet", "ninguna": "saludo, charla, opinión, nada que consultar"}},
  "urgencia": {"type": "score", "instructions": "¿Qué tan urgente es `mensaje` para el usuario?", "criteria": ["nada urgente, puede esperar", "algo urgente, hoy", "muy urgente, ahora mismo"]},
  "accion_irreversible": {"type": "noul", "instructions": "¿`mensaje` pide una acción irreversible, como enviar, borrar o comprar?"}
}"""
        ),
    "Triage de email" to (
        """{"asunto": "Factura pendiente - vence el viernes", "cuerpo": "Hola, te recordamos que la factura 2026-118 vence este viernes. Puedes pagarla desde el enlace."}""" to
            """{
  "categoria": {"type": "choice", "instructions": "¿A qué categoría pertenece el email (`asunto`, `cuerpo`)?", "criteria": {"facturas": "pagos, facturas, cobros", "trabajo": "proyectos, reuniones, clientes", "personal": "amigos, familia", "spam": "publicidad, phishing"}},
  "notificar": {"type": "noul", "instructions": "¿Debería el asistente avisar al usuario de este email ahora?"}
}"""
        ),
)

/** Ask Laya typed questions about a JSON state. */
@Composable
fun DecisionTab(api: LabApi) {
    val scope = rememberCoroutineScope()
    val first = DECISION_PRESETS.entries.first()
    var preset by rememberSaveable { mutableStateOf(first.key) }
    var state by rememberSaveable { mutableStateOf(first.value.first) }
    var questions by rememberSaveable { mutableStateOf(first.value.second) }
    var model by rememberSaveable { mutableStateOf("") }
    var result by remember { mutableStateOf<DecisionResponse?>(null) }
    var running by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LabPage {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            DECISION_PRESETS.forEach { (name, value) ->
                FilterChip(selected = preset == name, onClick = { preset = name; state = value.first; questions = value.second }, label = { Text(name) })
            }
        }
        JsonField("Estado (JSON)", state, { state = it }, minLines = 3)
        JsonField("Preguntas (JSON)", questions, { questions = it }, minLines = 8)
        OutlinedTextField(model, { model = it }, label = { Text("Modelo (vacío = el router elige)") }, modifier = Modifier.fillMaxWidth(), singleLine = true)
        Button(enabled = !running, onClick = {
            running = true
            error = null
            scope.launch {
                try {
                    result = api.labDecision(DecisionRequest(parseObject("Estado", state), parseObject("Preguntas", questions), model.ifBlank { null }))
                } catch (e: Exception) {
                    error = e
                } finally {
                    running = false
                }
            }
        }) { Text(if (running) "Preguntando…" else "Preguntar a Laya") }
        LabError(error)
        result?.let { r ->
            Metrics("Latencia" to ms(r.metrics.totalMs), "Modelo" to r.metrics.model, "Tokens" to r.metrics.inputTokens?.toString())
            MonoBlock(pretty(r.result))
        }
    }
}

private data class Stage(val name: String, val ms: Double?, val detail: String)

private const val PIPELINE_SYSTEM = "Eres Skynet, un asistente personal por voz. Responde en español en una o dos frases cortas, sin listas ni markdown."

/** Voice round trip: mic → STT → Laya route → brain → TTS, timing each stage. */
@Composable
fun PipelineTab(api: LabApi) {
    val context = LocalContext.current
    val speaker = remember(context) { Speaker(context) }
    val scope = rememberCoroutineScope()
    var useDecision by rememberSaveable { mutableStateOf(true) }
    val stages = remember { mutableStateListOf<Stage>() }
    var transcript by remember { mutableStateOf("") }
    var reply by remember { mutableStateOf("") }
    var total by remember { mutableStateOf<Double?>(null) }
    var running by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LabPage {
        Text("Mantén pulsado y habla: se mide cada etapa hasta oír la respuesta.", style = MaterialTheme.typography.bodyMedium)
        SettingSwitch("Pasar por Laya (ruta)", useDecision) { useDecision = it }
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            PushToTalkButton(enabled = !running, onRecorded = { wav ->
                running = true
                error = null
                stages.clear()
                transcript = ""
                reply = ""
                total = null
                scope.launch {
                    val started = System.nanoTime()
                    try {
                        val stt = api.labStt(wav, "es")
                        transcript = stt.text
                        stages += Stage("STT", stt.metrics.totalMs, "%.1f s de audio".format(stt.metrics.audioSec))

                        if (useDecision) {
                            val d = api.labDecision(
                                DecisionRequest(
                                    state = parseObject("estado", """{"mensaje": ${kotlinx.serialization.json.JsonPrimitive(stt.text)}}"""),
                                    questions = parseObject(
                                        "preguntas",
                                        """{"herramienta": {"type": "choice", "instructions": "¿Qué herramienta necesita el asistente para responder a `mensaje`?", "criteria": {"calendario": "agenda y reuniones", "correo": "emails", "pedidos": "paquetes Amazon", "notas": "notas personales", "web": "buscar en internet", "ninguna": "charla"}}}""",
                                    ),
                                ),
                            )
                            stages += Stage("Decisión", d.metrics.totalMs, routeOf(d) ?: "—")
                        }

                        var brainMetrics: BrainRunMetrics? = null
                        api.labBrain(
                            BrainRequest(
                                messages = listOf(LabMessage("system", PIPELINE_SYSTEM), LabMessage("user", stt.text)),
                                thinking = false, temperature = 0.7, topP = 0.8, topK = 20, maxTokens = 200,
                            ),
                        ) { event ->
                            when (event) {
                                is BrainEvent.Content -> reply += event.text
                                is BrainEvent.Metrics -> brainMetrics = event.metrics
                                is BrainEvent.Error -> throw IllegalStateException(event.message)
                                is BrainEvent.Reasoning -> Unit
                            }
                        }
                        stages += Stage("Brain", brainMetrics?.totalMs, "TTFT " + (ms(brainMetrics?.ttftMs) ?: "—"))

                        val tts = api.labTts(LabTtsRequest(input = reply.ifBlank { "Sin respuesta." }))
                        stages += Stage("TTS", tts.metrics.totalMs, "%.1f s de audio".format(tts.metrics.audioSec))
                        total = (System.nanoTime() - started) / 1e6
                        speaker.play(Base64.decode(tts.audioB64, Base64.DEFAULT))
                    } catch (e: Exception) {
                        error = e
                    } finally {
                        running = false
                    }
                }
            })
            if (running) Text("Procesando…")
        }
        LabError(error)
        if (stages.isNotEmpty()) {
            Metrics(*(stages.map { it.name to ms(it.ms) } + ("Extremo a extremo" to ms(total))).toTypedArray())
            stages.forEach { Text("${it.name}: ${it.detail}", style = MaterialTheme.typography.bodySmall) }
        }
        if (transcript.isNotEmpty()) Text("Tú: $transcript", style = MaterialTheme.typography.bodyMedium)
        if (reply.isNotEmpty()) Text("Skynet: $reply", style = MaterialTheme.typography.bodyLarge)
    }
}

/** Laya's choice for the `herramienta` question, from its `answers` block. */
internal fun routeOf(response: DecisionResponse): String? = runCatching {
    (response.result as JsonObject)["answers"]!!.jsonObject["herramienta"]!!.jsonObject["choice"]!!.jsonPrimitive.contentOrNull
}.getOrNull()
