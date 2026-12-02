package dev.skynet.core.voice

import dev.skynet.core.net.ChatApi
import dev.skynet.core.net.ChatResponse
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetUnreachableException
import dev.skynet.core.net.VoiceApi
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlin.coroutines.coroutineContext

/**
 * Hands-free conversation, like the web's voice page:
 *
 * 1. Listen with the phone's voice detector until someone speaks.
 * 2. Send that short clip to the PC; its Whisper decides whether it held the
 *    wake word ("Oye Skynet…").
 * 3. If the command came in the same breath, run it as a text turn;
 *    otherwise beep and record the command, which the PC transcribes.
 * 4. Speak the reply with the PC's TTS, then listen again.
 *
 * The microphone is off while Skynet thinks and speaks, so it can't wake
 * itself. Audio only ever goes to the PC.
 */
class HandsFreeLoop(
    private val api: ChatApi,
    private val voice: VoiceApi,
    /** Capture one utterance with this segmenter; null on timeout. */
    private val listen: suspend (SpeechSegmenter) -> ShortArray?,
    private val speak: suspend (ByteArray) -> Unit,
    private val beep: () -> Unit,
    private val sessionId: () -> String,
    private val settings: () -> VoiceSettings,
    private val onState: (HandsFree) -> Unit,
    private val onTurn: (String) -> Unit,
    /** Back-off after the PC didn't answer, before listening again. */
    private val offlineRetryMs: Long = 5_000,
) {
    suspend fun run() {
        try {
            while (coroutineContext.isActive) {
                step()
            }
        } finally {
            onState(HandsFree.Off)
        }
    }

    /** One listen → wake check → turn → reply cycle. */
    internal suspend fun step() {
        onState(HandsFree.Listening)
        val clip = listen(SpeechSegmenter(silenceMs = 600, maxMs = 8_000)) ?: return

        try {
            onState(HandsFree.Checking)
            val wake = voice.wake(pcmToWav(clip))
            if (!wake.matched) return

            val session = sessionId()
            val response: ChatResponse = if (wake.command.isNotBlank()) {
                onState(HandsFree.Thinking)
                api.chat(wake.command, session)
            } else {
                if (settings().wakeBeep) beep()
                onState(HandsFree.Command)
                val command = listen(SpeechSegmenter(silenceMs = 1_000, maxMs = 20_000, startTimeoutMs = 6_000)) ?: return
                onState(HandsFree.Thinking)
                api.chatAudio(pcmToWav(command), session)
            }
            onTurn(session)

            onState(HandsFree.Speaking)
            runCatching { speak(api.tts(response.reply)) }.onFailure { if (it is CancellationException) throw it }
        } catch (e: SkynetUnreachableException) {
            onState(HandsFree.Offline)
            delay(offlineRetryMs)
        } catch (e: SkynetApiException) {
            // A turn the PC couldn't run (STT down, nothing understood…): listen again.
            if (e.status == 401) throw e
        }
    }
}
