package dev.skynet.core.voice

import kotlin.math.max
import kotlin.math.sqrt

/**
 * A cheap voice-activity detector: cuts one utterance out of a stream of
 * 16 kHz frames by energy, against a noise floor that adapts to the room.
 * This is all that runs on the phone in hands-free mode; deciding whether the
 * utterance held the wake word is the PC's Whisper's job.
 *
 * Feed frames with [feed]; it returns the utterance (with a little audio from
 * before speech started) once enough silence follows it, or when it reaches
 * [maxMs]. [timedOut] turns true when no speech starts within [startTimeoutMs].
 */
class SpeechSegmenter(
    private val silenceMs: Int = 700,
    private val maxMs: Int = 6_000,
    private val startTimeoutMs: Int? = null,
    private val preRollMs: Int = 300,
    private val minSpeechMs: Int = 250,
    /** RMS on the 16-bit scale below which nothing counts as speech, however quiet the room. */
    private val minRms: Double = 500.0,
    /** Speech must be this many times louder than the room's noise floor. */
    private val noiseFactor: Double = 3.0,
    /** The first frames only measure the room; nothing counts as speech yet. */
    private val calibrationMs: Int = 300,
    private val sampleRate: Int = SAMPLE_RATE,
) {
    private val preRoll = ArrayDeque<ShortArray>()
    private val utterance = ArrayList<ShortArray>()
    private var noiseFloor = 0.0
    private var calibratedMs = 0
    private var speaking = false
    private var speechMs = 0
    private var silenceRunMs = 0
    private var utteranceMs = 0
    private var waitedMs = 0

    var timedOut = false
        private set

    /** Feed one frame; returns the finished utterance, or null while still listening. */
    fun feed(frame: ShortArray): ShortArray? {
        val frameMs = frame.size * 1000 / sampleRate
        val energy = rms(frame)

        if (calibratedMs < calibrationMs) {
            // Running mean of the room's level before listening for real.
            noiseFloor = (noiseFloor * calibratedMs + energy * frameMs) / (calibratedMs + frameMs)
            calibratedMs += frameMs
            waitedMs += frameMs
            if (startTimeoutMs != null && waitedMs >= startTimeoutMs) timedOut = true
            return null
        }

        val loud = energy >= threshold()

        if (!speaking) {
            // Falls fast when the room goes quiet, rises slowly with steady noise,
            // so a hum lifts the bar but a voice doesn't.
            noiseFloor += (energy - noiseFloor) * if (energy < noiseFloor) 0.1 else 0.01
            preRoll.addLast(frame)
            while (preRoll.sumOf { it.size } * 1000 / sampleRate > preRollMs) preRoll.removeFirst()

            if (loud) {
                speechMs += frameMs
                if (speechMs >= START_MS) {
                    speaking = true
                    utterance.addAll(preRoll)
                    utteranceMs = preRoll.sumOf { it.size } * 1000 / sampleRate
                    preRoll.clear()
                }
            } else {
                speechMs = 0
                waitedMs += frameMs
                if (startTimeoutMs != null && waitedMs >= startTimeoutMs) timedOut = true
            }
            return null
        }

        utterance += frame
        utteranceMs += frameMs
        if (loud) {
            speechMs += frameMs
            silenceRunMs = 0
        } else {
            silenceRunMs += frameMs
        }

        val ended = silenceRunMs >= silenceMs || utteranceMs >= maxMs
        if (!ended) return null

        val result = if (speechMs >= minSpeechMs) concat(utterance) else null
        reset()
        return result
    }

    private fun threshold(): Double = max(minRms, noiseFloor * noiseFactor)

    private fun reset() {
        utterance.clear()
        speaking = false
        speechMs = 0
        silenceRunMs = 0
        utteranceMs = 0
    }

    companion object {
        /** Speech has to last this long before an utterance starts (ignores clicks). */
        private const val START_MS = 90

        fun rms(frame: ShortArray): Double {
            if (frame.isEmpty()) return 0.0
            var sum = 0.0
            frame.forEach { sum += it.toDouble() * it }
            return sqrt(sum / frame.size)
        }

        private fun concat(frames: List<ShortArray>): ShortArray {
            val out = ShortArray(frames.sumOf { it.size })
            var offset = 0
            frames.forEach { it.copyInto(out, offset); offset += it.size }
            return out
        }
    }
}
