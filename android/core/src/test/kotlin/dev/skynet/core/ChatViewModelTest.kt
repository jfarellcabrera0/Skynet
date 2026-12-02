package dev.skynet.core

import dev.skynet.core.chat.ChatError
import dev.skynet.core.chat.ChatPrefs
import dev.skynet.core.chat.ChatViewModel
import dev.skynet.core.chat.Role
import dev.skynet.core.net.ChatApi
import dev.skynet.core.net.ChatResponse
import dev.skynet.core.net.ChatSession
import dev.skynet.core.net.HistoryMessage
import dev.skynet.core.net.HistoryResponse
import dev.skynet.core.net.SessionsResponse
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetUnreachableException
import dev.skynet.core.net.ToolCall
import java.io.IOException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class ChatViewModelTest {

    private class MemoryPrefs(override var sessionId: String? = null) : ChatPrefs

    private class FakeChat : ChatApi {
        val sent = mutableListOf<Triple<String, String?, List<String>?>>()
        var chatError: Exception? = null
        var transcript = "¿Qué tengo mañana?"
        var history = listOf(HistoryMessage("user", "Hola"), HistoryMessage("assistant", "¡Hola!"))

        override suspend fun chat(message: String, sessionId: String?, tools: List<String>?): ChatResponse {
            sent += Triple(message, sessionId, tools)
            chatError?.let { throw it }
            return ChatResponse(reply = "Respuesta a $message", toolCalls = listOf(ToolCall("consultar_agenda")), sessionId = sessionId)
        }

        override suspend fun chatAudio(wav: ByteArray, sessionId: String?, tools: List<String>?): ChatResponse {
            sent += Triple("audio:${wav.size}", sessionId, tools)
            chatError?.let { throw it }
            return ChatResponse(reply = "Mañana nada.", sessionId = sessionId, input = "audio", transcript = transcript)
        }

        override suspend fun history(sessionId: String?, limit: Int) = HistoryResponse(sessionId, history)

        override suspend fun sessions() = SessionsResponse(listOf(ChatSession("phone-1", "Hola", "¡Hola!", 2)))

        override suspend fun tts(text: String) = ByteArray(0)
    }

    private val api = FakeChat()
    private val prefs = MemoryPrefs("phone-1")

    @Before
    fun setUp() = Dispatchers.setMain(UnconfinedTestDispatcher())

    @After
    fun tearDown() = Dispatchers.resetMain()

    @Test
    fun `opens the remembered thread with its history and the thread list`() {
        val vm = ChatViewModel(api, prefs)

        val state = vm.state.value
        assertEquals("phone-1", state.sessionId)
        assertEquals(listOf("Hola", "¡Hola!"), state.items.map { it.text })
        assertEquals(listOf(Role.User, Role.Assistant), state.items.map { it.role })
        assertEquals(1, state.sessions.size)
    }

    @Test
    fun `starts a phone thread when none is remembered`() {
        val fresh = MemoryPrefs(null)

        val vm = ChatViewModel(api, fresh)

        assertTrue(vm.state.value.sessionId.startsWith("phone-"))
        assertEquals(vm.state.value.sessionId, fresh.sessionId)
    }

    @Test
    fun `sends a turn in the open thread and shows the tools it used`() {
        api.history = emptyList()
        val vm = ChatViewModel(api, prefs)

        vm.send("  Hola  ", tools = listOf("consultar_agenda"))

        assertEquals(Triple("Hola", "phone-1", listOf("consultar_agenda")), api.sent.single())
        val items = vm.state.value.items
        assertEquals(listOf(Role.User, Role.Assistant), items.map { it.role })
        assertEquals("consultar_agenda", items.last().toolCalls.single().name)
        assertFalse(vm.state.value.sending)
        assertTrue(vm.state.value.lastTurn != null)
    }

    @Test
    fun `ignores blank messages`() {
        val vm = ChatViewModel(api, prefs)

        vm.send("   ")

        assertTrue(api.sent.isEmpty())
    }

    @Test
    fun `shows the transcript of a spoken turn`() {
        api.history = emptyList()
        val vm = ChatViewModel(api, prefs)

        vm.sendAudio(ByteArray(3200))

        val user = vm.state.value.items.first()
        assertTrue(user.spoken)
        assertEquals("¿Qué tengo mañana?", user.text)
        assertEquals("audio:3200", api.sent.single().first)
    }

    @Test
    fun `turns failures into errors the user can read`() {
        api.history = emptyList()
        val vm = ChatViewModel(api, prefs)

        api.chatError = SkynetApiException(502, "brain_unreachable", "down")
        vm.send("Hola")
        assertEquals(ChatError.BrainDown, vm.state.value.items.last().error)

        api.chatError = SkynetUnreachableException(IOException("no route"))
        vm.send("Hola otra vez")
        assertEquals(ChatError.Unreachable, vm.state.value.items.last().error)

        api.chatError = SkynetApiException(422, "empty_transcript", null)
        vm.sendAudio(ByteArray(10))
        // The "…" bubble of the misunderstood turn is dropped.
        assertFalse(vm.state.value.items.any { it.spoken })
        assertEquals(ChatError.NoSpeech, vm.state.value.items.last().error)
    }

    @Test
    fun `a new thread gets its own id and an empty view`() {
        val vm = ChatViewModel(api, prefs)

        vm.newSession()

        assertNotEquals("phone-1", vm.state.value.sessionId)
        assertTrue(vm.state.value.items.isEmpty())
        assertEquals(vm.state.value.sessionId, prefs.sessionId)
    }

    @Test
    fun `classifies a revoked token`() {
        assertEquals(ChatError.Revoked, ChatViewModel.classify(SkynetApiException(401, "unauthenticated", null)))
    }
}
