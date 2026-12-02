package dev.skynet.core.voice

import android.content.Context
import android.media.AudioAttributes
import android.media.MediaPlayer
import java.io.File
import kotlin.coroutines.resume
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext

/** Plays the PC's TTS audio (WAV bytes) at the chosen speed. */
class Speaker(private val context: Context) {

    @Volatile private var player: MediaPlayer? = null

    /** Suspends until playback ends; cancelling stops it. */
    suspend fun play(audio: ByteArray, speed: Float = 1f) {
        val file = withContext(Dispatchers.IO) {
            File.createTempFile("reply", ".wav", context.cacheDir).apply { writeBytes(audio) }
        }
        try {
            suspendCancellableCoroutine { continuation ->
                val mp = MediaPlayer()
                player = mp
                mp.setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ASSISTANT)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
                        .build(),
                )
                val finish = {
                    if (player === mp) player = null
                    runCatching { mp.release() }
                    if (continuation.isActive) continuation.resume(Unit)
                }
                mp.setOnCompletionListener { finish() }
                mp.setOnErrorListener { _, _, _ -> finish(); true }
                continuation.invokeOnCancellation { finish() }
                try {
                    mp.setDataSource(file.absolutePath)
                    mp.prepare()
                    mp.playbackParams = mp.playbackParams.setSpeed(speed.coerceIn(0.5f, 2f))
                    mp.start()
                } catch (e: Exception) {
                    finish()
                }
            }
        } finally {
            withContext(Dispatchers.IO) { file.delete() }
        }
    }

    fun stop() {
        player?.let { runCatching { it.stop() } }
    }
}
