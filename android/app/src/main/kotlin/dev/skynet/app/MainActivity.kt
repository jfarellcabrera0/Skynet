package dev.skynet.app

import android.os.Bundle
import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.widget.Toast
import androidx.lifecycle.compose.LifecycleResumeEffect
import dev.skynet.core.chat.chatErrorText
import dev.skynet.core.settings.GoogleAccountsCard
import dev.skynet.core.settings.IntegrationsCard
import dev.skynet.core.settings.OwntracksCard
import dev.skynet.core.settings.SettingsViewModel
import dev.skynet.core.settings.ToolsCard
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.material.icons.filled.Hearing
import androidx.compose.material.icons.outlined.Hearing
import androidx.compose.material3.IconToggleButton
import androidx.compose.material3.LocalContentColor
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.remember
import dev.skynet.core.net.SkynetClient
import dev.skynet.core.voice.HandsFree
import dev.skynet.core.voice.PushToTalkButton
import dev.skynet.core.voice.Speaker
import dev.skynet.core.voice.VoiceBus
import dev.skynet.core.voice.VoicePrefs
import dev.skynet.core.voice.VoiceSettingsCard
import kotlinx.coroutines.flow.collectLatest
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Chat
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import dev.skynet.core.chat.ChatError
import dev.skynet.core.chat.ChatScreen
import dev.skynet.core.chat.ChatViewModel
import dev.skynet.core.net.Scopes
import dev.skynet.core.session.SessionState
import dev.skynet.core.session.SessionViewModel
import dev.skynet.core.ui.ConnectionCard
import dev.skynet.core.ui.PairingScreen
import dev.skynet.core.ui.SkynetTheme

/** The production app: chat (with voice) and settings, once the phone is paired. */
class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        setContent {
            SkynetTheme {
                val session: SessionViewModel = viewModel(factory = SessionViewModel.factory(application, Scopes.CHAT))
                val state by session.state.collectAsStateWithLifecycle()

                when (val current = state) {
                    is SessionState.Unpaired -> Scaffold { padding ->
                        PairingScreen(
                            appName = stringResource(R.string.app_name),
                            state = current,
                            forLab = false,
                            onPair = session::pair,
                            modifier = Modifier.padding(padding),
                        )
                    }
                    is SessionState.Paired -> Home(current, onRefresh = session::refresh, onUnpair = session::unpair)
                }
            }
        }
    }
}

private enum class Tab { Chat, Settings }

@Composable
private fun ChatTab(session: SessionState.Paired, onRevoked: () -> Unit, modifier: Modifier = Modifier) {
    val context = LocalContext.current
    // Keyed by token: pairing again gives a fresh client.
    val chat: ChatViewModel = viewModel(
        key = "chat-" + session.credentials.token.hashCode(),
        factory = ChatViewModel.factory(context, session.credentials),
    )
    val state by chat.state.collectAsStateWithLifecycle()
    val handsFree by VoiceBus.state.collectAsStateWithLifecycle()
    val client = remember(session.credentials) { SkynetClient(session.credentials.baseUrl, session.credentials.token) }
    val speaker = remember(context) { Speaker(context) }
    val askPermissions = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { granted ->
        if (granted[Manifest.permission.RECORD_AUDIO] == true) VoiceService.start(context)
    }

    LaunchedEffect(chat) {
        chat.errors.collect { if (it == ChatError.Revoked) onRevoked() }
    }
    // Hands-free turns happen in the service; show them here too.
    LaunchedEffect(chat) {
        VoiceBus.turns.collect { sessionId -> if (sessionId == chat.state.value.sessionId) chat.loadHistory() else chat.refreshSessions() }
    }
    // Read typed and push-to-talk replies aloud (hands-free speaks its own).
    LaunchedEffect(chat) {
        chat.replies.collectLatest { reply ->
            val settings = VoicePrefs.get(context).settings.value
            if (settings.speakReplies && VoiceBus.state.value == HandsFree.Off) {
                runCatching { speaker.play(client.tts(reply), settings.speed) }
            }
        }
    }
    DisposableEffect(speaker) { onDispose { speaker.stop() } }

    ChatScreen(
        state = state,
        onSend = { speaker.stop(); chat.send(it) },
        onNewSession = chat::newSession,
        onOpenSession = chat::openSession,
        onRetryHistory = chat::loadHistory,
        modifier = modifier,
        statusLine = if (handsFree != HandsFree.Off) stringResource(VoiceService.handsFreeLabel(handsFree)) else null,
        topActions = {
            val on = handsFree != HandsFree.Off
            IconToggleButton(
                checked = on,
                onCheckedChange = { enable ->
                    if (!enable) {
                        VoiceService.stop(context)
                    } else {
                        val needed = buildList {
                            add(Manifest.permission.RECORD_AUDIO)
                            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) add(Manifest.permission.POST_NOTIFICATIONS)
                        }
                        askPermissions.launch(needed.toTypedArray())
                    }
                },
            ) {
                Icon(
                    if (on) Icons.Filled.Hearing else Icons.Outlined.Hearing,
                    contentDescription = stringResource(R.string.hands_free_toggle),
                    tint = if (on) MaterialTheme.colorScheme.primary else LocalContentColor.current,
                )
            }
        },
        inputExtras = {
            PushToTalkButton(
                enabled = !state.sending && handsFree == HandsFree.Off,
                onRecorded = { wav -> speaker.stop(); chat.sendAudio(wav) },
            )
        },
    )
}

@Composable
private fun SettingsTab(session: SessionState.Paired, onRefresh: () -> Unit, onUnpair: () -> Unit, modifier: Modifier = Modifier) {
    val context = LocalContext.current
    val settings: SettingsViewModel = viewModel(
        key = "settings-" + session.credentials.token.hashCode(),
        factory = SettingsViewModel.factory(session.credentials),
    )
    val state by settings.state.collectAsStateWithLifecycle()
    val missingApp = stringResource(dev.skynet.core.R.string.settings_app_missing)

    // Back from the browser (Google consent) or OwnTracks: reload.
    LifecycleResumeEffect(settings) {
        settings.refresh()
        onPauseOrDispose { }
    }
    LaunchedEffect(settings) {
        settings.open.collect { link ->
            try {
                context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(link)))
            } catch (_: ActivityNotFoundException) {
                Toast.makeText(context, missingApp, Toast.LENGTH_LONG).show()
            }
        }
    }

    Column(
        modifier = modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(16.dp),
    ) {
        ConnectionCard(session, onRefresh = onRefresh, onUnpair = onUnpair)
        state.error?.let { Text(chatErrorText(it), color = MaterialTheme.colorScheme.error) }
        GoogleAccountsCard(
            state = state,
            onAdd = settings::addGoogleAccount,
            onSync = settings::syncAccount,
            onSelect = settings::selectCalendar,
            onDisconnect = settings::disconnectAccount,
        )
        VoiceSettingsCard()
        OwntracksCard(state.owntracks, onOpen = settings::openLink)
        ToolsCard(
            state.tools,
            onEnabled = settings::setToolEnabled,
            onPreapproved = settings::setToolPreapproved,
            confirmation = state.confirmation,
            onDismissConfirmation = settings::dismissConfirmation,
        )
        IntegrationsCard(state.integrations, onOpen = settings::openLink)
    }
}

@Composable
private fun Home(state: SessionState.Paired, onRefresh: () -> Unit, onUnpair: () -> Unit) {
    var tab by rememberSaveable { mutableStateOf(Tab.Chat) }

    Scaffold(
        bottomBar = {
            NavigationBar {
                NavigationBarItem(
                    selected = tab == Tab.Chat,
                    onClick = { tab = Tab.Chat },
                    icon = { Icon(Icons.AutoMirrored.Filled.Chat, contentDescription = null) },
                    label = { Text(stringResource(R.string.tab_chat)) },
                )
                NavigationBarItem(
                    selected = tab == Tab.Settings,
                    onClick = { tab = Tab.Settings },
                    icon = { Icon(Icons.Filled.Settings, contentDescription = null) },
                    label = { Text(stringResource(R.string.tab_settings)) },
                )
            }
        },
    ) { padding ->
        when (tab) {
            Tab.Chat -> ChatTab(state, onRevoked = onRefresh, modifier = Modifier.padding(padding))
            Tab.Settings -> SettingsTab(state, onRefresh, onUnpair, Modifier.padding(padding))
        }
    }
}
