package dev.skynet.core.voice

import android.Manifest
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Mic
import androidx.compose.material3.Card
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Slider
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import dev.skynet.core.R
import java.util.concurrent.atomic.AtomicBoolean
import kotlinx.coroutines.launch

/**
 * Hold to talk, release to send. The clip is 16 kHz WAV, so the PC's Whisper
 * transcribes it without converting. Clips under 300 ms count as a slip.
 */
@Composable
fun PushToTalkButton(enabled: Boolean, onRecorded: (ByteArray) -> Unit, modifier: Modifier = Modifier) {
    val context = LocalContext.current
    val mic = remember(context) { Microphone(context) }
    val scope = rememberCoroutineScope()
    var recording by remember { mutableStateOf(false) }
    val askPermission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) {}
    val hold = stringResource(R.string.voice_hold_to_talk)

    Surface(
        shape = CircleShape,
        color = if (recording) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.secondaryContainer,
        modifier = modifier
            .size(48.dp)
            .pointerInput(enabled) {
                if (!enabled) return@pointerInput
                detectTapGestures(onPress = {
                    if (!mic.hasPermission()) {
                        askPermission.launch(Manifest.permission.RECORD_AUDIO)
                        return@detectTapGestures
                    }
                    val held = AtomicBoolean(true)
                    recording = true
                    val capture = scope.launch {
                        val pcm = runCatching { mic.recordWhile(held::get) }.getOrNull()
                        if (pcm != null && pcm.size >= SAMPLE_RATE * 3 / 10) onRecorded(pcmToWav(pcm))
                    }
                    tryAwaitRelease()
                    held.set(false)
                    recording = false
                    capture.join()
                })
            },
    ) {
        Box(contentAlignment = Alignment.Center) {
            Icon(
                Icons.Filled.Mic,
                contentDescription = hold,
                tint = if (recording) MaterialTheme.colorScheme.onError else MaterialTheme.colorScheme.onSecondaryContainer,
            )
        }
    }
}

/** Ajustes → Voz: kept on the phone. */
@Composable
fun VoiceSettingsCard(modifier: Modifier = Modifier) {
    val context = LocalContext.current
    val prefs = remember(context) { VoicePrefs.get(context) }
    val settings by prefs.settings.collectAsStateWithLifecycle()

    Card(modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(stringResource(R.string.voice_settings_title), style = MaterialTheme.typography.titleMedium)
            SettingSwitch(stringResource(R.string.voice_speak_replies), settings.speakReplies) { on -> prefs.update { it.copy(speakReplies = on) } }
            SettingSwitch(stringResource(R.string.voice_wake_beep), settings.wakeBeep) { on -> prefs.update { it.copy(wakeBeep = on) } }
            Text(stringResource(R.string.voice_speed, settings.speed), style = MaterialTheme.typography.bodyMedium)
            Slider(
                value = settings.speed,
                onValueChange = { speed -> prefs.update { it.copy(speed = (speed * 10).toInt() / 10f) } },
                valueRange = 0.7f..1.6f,
                steps = 8,
            )
            Text(stringResource(R.string.voice_privacy_note), style = MaterialTheme.typography.bodySmall)
        }
    }
}

@Composable
fun SettingSwitch(label: String, checked: Boolean, onChange: (Boolean) -> Unit) {
    Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
        Text(label, Modifier.weight(1f), style = MaterialTheme.typography.bodyLarge)
        Switch(checked = checked, onCheckedChange = onChange)
    }
}
