package dev.skynet.core

import dev.skynet.core.voice.SpeechSegmenter
import dev.skynet.core.voice.pcmToWav
import java.nio.ByteBuffer
import java.nio.ByteOrder
import kotlin.math.PI
import kotlin.math.sin
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class VoiceTest {

    /** 30 ms frames at 16 kHz. */
    private fun silence() = ShortArray(480)

    private fun speech(amplitude: Int = 6000) = ShortArray(480) { i -> (amplitude * sin(2 * PI * 220 * i / 16000)).toInt().toShort() }

    private fun SpeechSegmenter.feedAll(frames: List<ShortArray>): List<ShortArray> = frames.mapNotNull { feed(it) }

    @Test
    fun `writes a 16 kHz mono 16-bit WAV header`() {
        val wav = pcmToWav(shortArrayOf(1, -1, 300))
        val header = ByteBuffer.wrap(wav).order(ByteOrder.LITTLE_ENDIAN)

        assertEquals("RIFF", String(wav, 0, 4))
        assertEquals("WAVE", String(wav, 8, 4))
        assertEquals(1, header.getShort(22).toInt()) // mono
        assertEquals(16_000, header.getInt(24))
        assertEquals(16, header.getShort(34).toInt())
        assertEquals(6, header.getInt(40)) // data bytes
        assertEquals(50, wav.size)
        assertArrayEquals(byteArrayOf(1, 0, -1, -1, 44, 1), wav.copyOfRange(44, 50))
    }

    @Test
    fun `cuts one utterance after enough silence, with a little audio before it`() {
        val segmenter = SpeechSegmenter(silenceMs = 300, preRollMs = 90)
        val frames = List(10) { silence() } + List(20) { speech() } + List(12) { silence() }

        val utterances = segmenter.feedAll(frames)

        assertEquals(1, utterances.size)
        // The utterance starts on the 3rd loud frame with 90 ms of pre-roll (the
        // first 3 speech frames), then 17 more speech frames and 300 ms (10 frames)
        // of silence.
        assertEquals((3 + 17 + 10) * 480, utterances.single().size)
    }

    @Test
    fun `ignores clicks shorter than the minimum speech`() {
        val segmenter = SpeechSegmenter(silenceMs = 300, minSpeechMs = 250)
        val frames = List(12) { silence() } + List(4) { speech() } + List(15) { silence() }

        assertTrue(segmenter.feedAll(frames).isEmpty())
    }

    @Test
    fun `cuts long speech at the maximum length`() {
        val segmenter = SpeechSegmenter(maxMs = 600)

        val utterance = segmenter.feedAll(List(10) { silence() } + List(60) { speech() }).first()

        assertTrue(utterance.size * 1000 / 16000 <= 600 + 30)
    }

    @Test
    fun `adapts to a noisy room instead of firing on the noise`() {
        val segmenter = SpeechSegmenter(silenceMs = 300)
        // Steady hum above the absolute minimum, then speech well above it.
        val hum = List(100) { speech(amplitude = 1000) }
        val talk = List(20) { speech(amplitude = 9000) }

        val utterances = segmenter.feedAll(hum + talk + hum.take(15))

        assertEquals(1, utterances.size)
    }

    @Test
    fun `times out when nobody starts speaking`() {
        val segmenter = SpeechSegmenter(startTimeoutMs = 300)

        val result = List(11) { silence() }.map { segmenter.feed(it) }

        assertNull(result.lastOrNull { it != null })
        assertTrue(segmenter.timedOut)
        assertNotNull(SpeechSegmenter.rms(speech()))
    }
}
