package dev.skynet.core.chat

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Build
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.Mic
import androidx.compose.material3.AssistChip
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalDrawerSheet
import androidx.compose.material3.ModalNavigationDrawer
import androidx.compose.material3.NavigationDrawerItem
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.rememberDrawerState
import androidx.compose.material3.DrawerValue
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import dev.skynet.core.R
import dev.skynet.core.net.ToolCall
import kotlinx.coroutines.launch
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement

/**
 * The chat thread with a drawer of past threads. [inputExtras] adds controls
 * next to the send button (the mic in the production app), [header] adds
 * content above the thread (the lab's tool toggles and turn stats).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ChatScreen(
    state: ChatUiState,
    onSend: (String) -> Unit,
    onNewSession: () -> Unit,
    onOpenSession: (String) -> Unit,
    onRetryHistory: () -> Unit,
    modifier: Modifier = Modifier,
    title: String = stringResource(R.string.chat_title),
    statusLine: String? = null,
    header: @Composable () -> Unit = {},
    topActions: @Composable RowScope.() -> Unit = {},
    inputExtras: @Composable RowScope.() -> Unit = {},
) {
    val drawer = rememberDrawerState(DrawerValue.Closed)
    val scope = rememberCoroutineScope()

    ModalNavigationDrawer(
        drawerState = drawer,
        modifier = modifier,
        drawerContent = {
            ModalDrawerSheet {
                Text(stringResource(R.string.chat_threads), style = MaterialTheme.typography.titleMedium, modifier = Modifier.padding(16.dp))
                NavigationDrawerItem(
                    label = { Text(stringResource(R.string.chat_new_thread)) },
                    icon = { Icon(Icons.Filled.Add, contentDescription = null) },
                    selected = false,
                    onClick = { onNewSession(); scope.launch { drawer.close() } },
                    modifier = Modifier.padding(horizontal = 12.dp),
                )
                HorizontalDivider(Modifier.padding(vertical = 8.dp))
                LazyColumn {
                    items(state.sessions, key = { it.sessionId }) { session ->
                        NavigationDrawerItem(
                            label = {
                                Column {
                                    Text(session.title.ifBlank { session.sessionId }, maxLines = 1, overflow = TextOverflow.Ellipsis)
                                    Text(
                                        session.preview,
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis,
                                        style = MaterialTheme.typography.bodySmall,
                                    )
                                }
                            },
                            selected = session.sessionId == state.sessionId,
                            onClick = { onOpenSession(session.sessionId); scope.launch { drawer.close() } },
                            modifier = Modifier.padding(horizontal = 12.dp),
                        )
                    }
                }
            }
        },
    ) {
        Column(Modifier.fillMaxSize().imePadding()) {
            TopAppBar(
                // The host Scaffold already pads for the status bar.
                windowInsets = WindowInsets(0),
                title = {
                    Column {
                        Text(title)
                        statusLine?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
                    }
                },
                navigationIcon = {
                    IconButton(onClick = { scope.launch { drawer.open() } }) {
                        Icon(Icons.Filled.Menu, contentDescription = stringResource(R.string.chat_threads))
                    }
                },
                actions = {
                    topActions()
                    IconButton(onClick = onNewSession) {
                        Icon(Icons.Filled.Add, contentDescription = stringResource(R.string.chat_new_thread))
                    }
                },
            )
            header()
            Thread(state, onRetryHistory, Modifier.weight(1f))
            Composer(sending = state.sending, onSend = onSend, extras = inputExtras)
        }
    }
}

@Composable
private fun Thread(state: ChatUiState, onRetryHistory: () -> Unit, modifier: Modifier) {
    val list = rememberLazyListState()
    LaunchedEffect(state.items.size, state.sending) {
        val last = state.items.size + if (state.sending) 1 else 0
        if (last > 0) list.animateScrollToItem(last - 1)
    }

    Box(modifier.fillMaxWidth()) {
        when {
            state.loadingHistory && state.items.isEmpty() ->
                CircularProgressIndicator(Modifier.align(Alignment.Center))
            state.historyError != null && state.items.isEmpty() -> Column(
                Modifier.align(Alignment.Center).padding(24.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                Text(chatErrorText(state.historyError), color = MaterialTheme.colorScheme.error)
                TextButton(onClick = onRetryHistory) { Text(stringResource(R.string.chat_retry)) }
            }
            state.items.isEmpty() -> Text(
                stringResource(R.string.chat_empty),
                style = MaterialTheme.typography.bodyLarge,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.align(Alignment.Center).padding(24.dp),
            )
        }

        LazyColumn(
            state = list,
            modifier = Modifier.fillMaxSize(),
            contentPadding = androidx.compose.foundation.layout.PaddingValues(12.dp),
            verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            items(state.items, key = { it.id }) { item -> Bubble(item) }
            if (state.sending) {
                item(key = "thinking") {
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        CircularProgressIndicator(Modifier.size(16.dp), strokeWidth = 2.dp)
                        Text(stringResource(R.string.chat_thinking), style = MaterialTheme.typography.bodyMedium)
                    }
                }
            }
        }
    }
}

@Composable
private fun Bubble(item: ChatItem) {
    when (item.role) {
        Role.User -> Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
            Surface(
                color = MaterialTheme.colorScheme.primaryContainer,
                shape = RoundedCornerShape(16.dp, 16.dp, 4.dp, 16.dp),
                modifier = Modifier.widthIn(max = 320.dp),
            ) {
                Row(Modifier.padding(12.dp), verticalAlignment = Alignment.CenterVertically) {
                    if (item.spoken) Icon(Icons.Filled.Mic, contentDescription = null, modifier = Modifier.size(16.dp).padding(end = 4.dp))
                    Text(item.text, style = MaterialTheme.typography.bodyLarge)
                }
            }
        }
        Role.Assistant -> Column(Modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            if (item.toolCalls.isNotEmpty()) ToolCalls(item.toolCalls)
            Surface(color = MaterialTheme.colorScheme.surfaceVariant, shape = RoundedCornerShape(16.dp, 16.dp, 16.dp, 4.dp)) {
                MarkdownText(item.text, Modifier.padding(12.dp))
            }
        }
        Role.Error -> Text(
            chatErrorText(item.error ?: ChatError.Server),
            color = MaterialTheme.colorScheme.error,
            style = MaterialTheme.typography.bodyMedium,
            modifier = Modifier.padding(horizontal = 4.dp),
        )
    }
}

private val prettyJson = Json { prettyPrint = true }

/** Which tools a turn used; tap one for its arguments and result. */
@Composable
private fun ToolCalls(calls: List<ToolCall>) {
    var open by rememberSaveable { mutableStateOf<Int?>(null) }

    Row(Modifier.horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(6.dp)) {
        calls.forEachIndexed { index, call ->
            AssistChip(
                onClick = { open = if (open == index) null else index },
                label = { Text(call.name + (call.durationMs?.let { " · %.0f ms".format(it) } ?: "")) },
                leadingIcon = { Icon(Icons.Filled.Build, contentDescription = null, modifier = Modifier.size(16.dp)) },
            )
        }
    }
    val call = open?.let { calls.getOrNull(it) }
    AnimatedVisibility(visible = call != null) {
        call?.let {
            Column(
                Modifier
                    .fillMaxWidth()
                    .background(MaterialTheme.colorScheme.surfaceContainerHighest, RoundedCornerShape(8.dp))
                    .clickable { open = null }
                    .padding(8.dp),
            ) {
                JsonBlock(stringResource(R.string.chat_tool_arguments), it.arguments)
                JsonBlock(stringResource(R.string.chat_tool_result), it.result)
            }
        }
    }
}

@Composable
private fun JsonBlock(label: String, value: JsonElement?) {
    Text(label, style = MaterialTheme.typography.labelMedium)
    Text(
        value?.let { prettyJson.encodeToString(JsonElement.serializer(), it) }?.take(4000) ?: "—",
        style = MaterialTheme.typography.bodySmall,
        fontFamily = FontFamily.Monospace,
        modifier = Modifier.padding(bottom = 6.dp),
    )
}

@Composable
private fun Composer(sending: Boolean, onSend: (String) -> Unit, extras: @Composable RowScope.() -> Unit) {
    var text by rememberSaveable { mutableStateOf("") }
    val canSend = !sending && text.isNotBlank()

    Row(
        Modifier.fillMaxWidth().padding(8.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(4.dp),
    ) {
        OutlinedTextField(
            value = text,
            onValueChange = { text = it },
            placeholder = { Text(stringResource(R.string.chat_placeholder)) },
            maxLines = 5,
            modifier = Modifier.weight(1f),
        )
        extras()
        IconButton(onClick = { onSend(text); text = "" }, enabled = canSend) {
            Icon(Icons.AutoMirrored.Filled.Send, contentDescription = stringResource(R.string.chat_send))
        }
    }
}

@Composable
fun chatErrorText(error: ChatError): String = stringResource(
    when (error) {
        ChatError.Unreachable -> R.string.chat_error_unreachable
        ChatError.BrainDown -> R.string.chat_error_brain
        ChatError.SttDown -> R.string.chat_error_stt
        ChatError.NoSpeech -> R.string.chat_error_no_speech
        ChatError.TooManySteps -> R.string.chat_error_steps
        ChatError.Revoked -> R.string.error_revoked
        ChatError.Server -> R.string.error_server
    },
)
