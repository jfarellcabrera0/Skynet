package dev.skynet.core

import dev.skynet.core.net.ChatApi
import dev.skynet.core.net.ChatResponse
import dev.skynet.core.net.HistoryResponse
import dev.skynet.core.net.SessionsResponse
import dev.skynet.core.net.SkynetUnreachableException
import dev.skynet.core.net.VoiceApi
import dev.skynet.core.net.WakeResponse
import dev.skynet.core.voice.HandsFree
import dev.skynet.core.voice.HandsFreeLoop
import dev.skynet.core.voice.VoiceSettings
import java.io.IOException
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class HandsFreeLoopTest {

    private class Fake : ChatApi, VoiceApi {
        val calls = mutableListOf<String>()
        var wake = WakeResponse(matched = true, command = "qué tengo mañana")
        var wakeError: Exception? = null

        override suspend fun wake(wav: ByteArray): WakeResponse {
            calls += "wake:${wav.size}"
            wakeError?.let { throw it }
            return wake
        }

        override suspend fun chat(message: String, sessionId: String?, tools: List<String>?): ChatResponse {
            calls += "chat:$message:$sessionId"
            return ChatResponse(reply = "Nada.")
        }

        override suspend fun chatAudio(wav: ByteArray, sessionId: String?, tools: List<String>?): ChatResponse {
            calls += "audio:${wav.size}:$sessionId"
            return ChatResponse(reply = "Apuntado.")
        }

        override suspend fun history(sessionId: String?, limit: Int) = HistoryResponse()
        override suspend fun sessions() = SessionsResponse()

        override suspend fun tts(text: String): ByteArray {
            calls += "tts:$text"
            return byteArrayOf(9)
        }
    }

    private val api = Fake()
    private val states = mutableListOf<HandsFree>()
    private val turns = mutableListOf<String>()
    private val spoken = mutableListOf<Int>()
    private var beeps = 0

    private fun loop(utterances: MutableList<ShortArray?>) = HandsFreeLoop(
        api = api,
        voice = api,
        listen = { utterances.removeFirstOrNull() },
        speak = { spoken += it.size },
        beep = { beeps++ },
        sessionId = { "phone-1" },
        settings = { VoiceSettings() },
        onState = { states += it },
        onTurn = { turns += it },
        offlineRetryMs = 0,
    )

    private val clip = ShortArray(1600)

    @Test
    fun `runs the command said with the wake word as a text turn and speaks the reply`() = runTest {
        loop(mutableListOf(clip)).step()

        assertEquals(listOf("wake:3244", "chat:qué tengo mañana:phone-1", "tts:Nada."), api.calls)
        assertEquals(listOf("phone-1"), turns)
        assertEquals(listOf(1), spoken)
        assertEquals(0, beeps)
        assertEquals(listOf(HandsFree.Listening, HandsFree.Checking, HandsFree.Thinking, HandsFree.Speaking), states)
    }

    @Test
    fun `beeps and records the command when only the wake word was said`() = runTest {
        api.wake = WakeResponse(matched = true, command = "")

        loop(mutableListOf(clip, ShortArray(8000))).step()

        assertEquals(listOf("wake:3244", "audio:16044:phone-1", "tts:Apuntado."), api.calls)
        assertEquals(1, beeps)
        assertTrue(HandsFree.Command in states)
    }

    @Test
    fun `ignores speech that was not for Skynet`() = runTest {
        api.wake = WakeResponse(matched = false)

        loop(mutableListOf(clip)).step()

        assertEquals(listOf("wake:3244"), api.calls)
        assertTrue(turns.isEmpty())
    }

    @Test
    fun `gives up quietly when no command follows the wake word`() = runTest {
        api.wake = WakeResponse(matched = true, command = "")

        loop(mutableListOf(clip, null)).step()

        assertEquals(listOf("wake:3244"), api.calls)
        assertTrue(turns.isEmpty())
    }

    @Test
    fun `shows offline and keeps going when the PC does not answer`() = runTest {
        api.wakeError = SkynetUnreachableException(IOException("no route"))

        loop(mutableListOf(clip)).step()

        assertEquals(HandsFree.Offline, states.last())
    }
}
