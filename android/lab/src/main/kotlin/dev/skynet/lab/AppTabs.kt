package dev.skynet.lab

import android.content.Context
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material3.Button
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import dev.skynet.core.chat.ChatError
import dev.skynet.core.chat.ChatScreen
import dev.skynet.core.chat.ChatViewModel
import dev.skynet.core.net.LabApi
import dev.skynet.core.net.LabTool
import dev.skynet.core.net.ToolRunResponse
import dev.skynet.core.session.SessionState
import dev.skynet.core.voice.PushToTalkButton
import kotlinx.coroutines.launch

/** Tools switched off for the lab's chat (like the PC lab's toggles), kept on the phone. */
class LabToolPrefs(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("lab_tools", Context.MODE_PRIVATE)

    var off: Set<String>
        get() = prefs.getStringSet("off", emptySet()).orEmpty()
        set(value) = prefs.edit().putStringSet("off", value).apply()
}

/** The real Skynet chat (orchestrator, tools, memory), with per-turn tool toggles and timings. */
@Composable
fun LabChatTab(session: SessionState.Paired, api: LabApi, onRevoked: () -> Unit) {
    val context = LocalContext.current
    val chat: ChatViewModel = viewModel(key = "lab-chat-" + session.credentials.token.hashCode(), factory = ChatViewModel.factory(context, session.credentials))
    val state by chat.state.collectAsStateWithLifecycle()
    val toolPrefs = remember(context) { LabToolPrefs(context) }
    var tools by remember { mutableStateOf<List<String>>(emptyList()) }
    var off by remember { mutableStateOf(toolPrefs.off) }

    LaunchedEffect(api) { tools = runCatching { api.labTools().tools.map { it.name } }.getOrDefault(emptyList()) }
    LaunchedEffect(chat) { chat.errors.collect { if (it == ChatError.Revoked) onRevoked() } }

    // null = every tool (tools added to the app later start switched on).
    val offered: List<String>? = if (off.isEmpty() || tools.isEmpty()) null else tools.filterNot { it in off }

    ChatScreen(
        state = state,
        onSend = { chat.send(it, offered) },
        onNewSession = chat::newSession,
        onOpenSession = chat::openSession,
        onRetryHistory = chat::loadHistory,
        title = "Chat (app)",
        header = {
            Column(Modifier.padding(horizontal = 12.dp)) {
                Row(Modifier.horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    tools.forEach { name ->
                        FilterChip(
                            selected = name !in off,
                            onClick = {
                                off = if (name in off) off - name else off + name
                                toolPrefs.off = off
                            },
                            label = { Text(name) },
                        )
                    }
                }
                state.lastTurn?.let { turn ->
                    Metrics(
                        "Turno" to ms(turn.clientMs.toDouble()),
                        "STT" to ms(turn.timings?.sttMs),
                        "Brain" to ms(turn.metrics?.brainMs),
                        "Tools" to ms(turn.metrics?.toolsMs),
                        "Llamadas" to turn.metrics?.brainCalls?.toString(),
                    )
                }
            }
        },
        inputExtras = { PushToTalkButton(enabled = !state.sending, onRecorded = { chat.sendAudio(it, offered) }) },
    )
}

/** Run one registered tool directly, no brain. External tools still stop at the approval gate. */
@Composable
fun ToolsTab(api: LabApi) {
    val scope = rememberCoroutineScope()
    var tools by remember { mutableStateOf<List<LabTool>>(emptyList()) }
    var selected by rememberSaveable { mutableStateOf<String?>(null) }
    var args by rememberSaveable { mutableStateOf("{}") }
    var result by remember { mutableStateOf<ToolRunResponse?>(null) }
    var clientMs by remember { mutableStateOf<Double?>(null) }
    var running by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<Throwable?>(null) }

    LaunchedEffect(api) {
        runCatching { api.labTools().tools }.onSuccess { tools = it }.onFailure { error = it }
    }
    val tool = tools.firstOrNull { it.name == selected }

    LabPage {
        LabError(error)
        Row(Modifier.horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            tools.forEach { t ->
                FilterChip(
                    selected = t.name == selected,
                    onClick = {
                        selected = t.name
                        args = t.example?.let { pretty(it) } ?: "{}"
                        result = null
                    },
                    label = { Text(t.name) },
                )
            }
        }
        tool?.let { t ->
            Text(t.description, style = MaterialTheme.typography.bodyMedium)
            Text(
                when (t.effect) {
                    "external" -> "Afecta a otros: pedirá aprobación (notificación o chat)."
                    "internal" -> "Escribe en Skynet."
                    else -> "Solo lee."
                },
                style = MaterialTheme.typography.labelMedium,
                color = MaterialTheme.colorScheme.primary,
            )
            t.schema?.let { schema ->
                Text("Esquema", style = MaterialTheme.typography.labelMedium)
                MonoBlock(pretty(schema).take(1500))
            }
            JsonField("Argumentos (JSON)", args, { args = it }, minLines = 5)
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Button(enabled = !running, onClick = {
                    running = true
                    error = null
                    scope.launch {
                        val started = System.nanoTime()
                        try {
                            result = api.runTool(t.name, parseObject("Argumentos", args))
                            clientMs = (System.nanoTime() - started) / 1e6
                        } catch (e: Exception) {
                            error = e
                        } finally {
                            running = false
                        }
                    }
                }) { Text(if (running) "Ejecutando…" else "Ejecutar") }
                TextButton(onClick = { args = t.example?.let { pretty(it) } ?: "{}" }) { Text("Ejemplo") }
                TextButton(onClick = { args = "{}" }) { Text("Vaciar") }
            }
        }
        result?.let { r ->
            Metrics("Ida y vuelta" to ms(clientMs), "En la app" to ms(r.durationMs))
            if (r.error != null) {
                Text(listOfNotNull(r.error, r.message).joinToString(": "), color = MaterialTheme.colorScheme.error)
                r.validation?.forEach { Text("• $it", style = MaterialTheme.typography.bodySmall) }
            }
            r.result?.let { MonoBlock(pretty(it).take(6000)) }
        }
        if (tools.isEmpty() && error == null) Text("Cargando herramientas…")
    }
}
