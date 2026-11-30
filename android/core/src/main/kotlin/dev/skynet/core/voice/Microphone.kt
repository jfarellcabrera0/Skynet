package dev.skynet.core.voice

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.media.AudioFormat
import android.media.AudioRecord
import android.media.MediaRecorder
import androidx.core.content.ContextCompat
import kotlin.coroutines.coroutineContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.withContext

/** 16 kHz mono 16-bit capture from the phone's microphone. */
class Microphone(private val context: Context) {

    @Volatile private var record: AudioRecord? = null

    fun hasPermission(): Boolean =
        ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

    /**
     * Push-to-talk: record while [held] says so (checked every 30 ms, so a
     * release before the recorder even started still ends it), then return
     * everything captured. Capped at [maxMs].
     */
    suspend fun recordWhile(held: () -> Boolean, maxMs: Int = 60_000): ShortArray = withContext(Dispatchers.IO) {
        val chunks = ArrayList<ShortArray>()
        var total = 0
        if (held()) {
            capture { frame ->
                chunks += frame
                total += frame.size
                held() && total * 1000L / SAMPLE_RATE < maxMs
            }
        }
        ShortArray(total).also { out ->
            var offset = 0
            chunks.forEach { it.copyInto(out, offset); offset += it.size }
        }
    }

    /** Hands-free: listen until [segmenter] cuts an utterance; null on timeout or stop. */
    suspend fun nextUtterance(segmenter: SpeechSegmenter): ShortArray? = withContext(Dispatchers.IO) {
        var result: ShortArray? = null
        capture { frame ->
            result = segmenter.feed(frame)
            result == null && !segmenter.timedOut
        }
        result
    }

    /** Stop the capture in progress (the waiting call then returns what it has). */
    fun stop() {
        record?.let { runCatching { it.stop() } }
    }

    /** Reads 30 ms frames into [onFrame] until it returns false, the record stops, or the coroutine ends. */
    @SuppressLint("MissingPermission") // Callers check hasPermission(); a refusal throws SecurityException.
    private suspend fun capture(onFrame: (ShortArray) -> Boolean) {
        val minBuffer = AudioRecord.getMinBufferSize(SAMPLE_RATE, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT)
        val audio = AudioRecord(
            MediaRecorder.AudioSource.VOICE_RECOGNITION,
            SAMPLE_RATE,
            AudioFormat.CHANNEL_IN_MONO,
            AudioFormat.ENCODING_PCM_16BIT,
            maxOf(minBuffer, FRAME * 2 * 8),
        )
        check(audio.state == AudioRecord.STATE_INITIALIZED) { "Microphone unavailable" }

        record = audio
        try {
            audio.startRecording()
            val buffer = ShortArray(FRAME)
            while (true) {
                coroutineContext.ensureActive()
                val read = audio.read(buffer, 0, FRAME)
                if (read <= 0 || audio.recordingState != AudioRecord.RECORDSTATE_RECORDING) break
                if (!onFrame(buffer.copyOf(read))) break
            }
        } finally {
            record = null
            runCatching { audio.stop() }
            audio.release()
        }
    }

    private companion object {
        /** 30 ms at 16 kHz. */
        const val FRAME = 480
    }
}
