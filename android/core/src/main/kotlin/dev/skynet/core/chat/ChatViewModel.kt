package dev.skynet.core.chat

import android.content.Context
import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import dev.skynet.core.net.ChatApi
import dev.skynet.core.net.ChatResponse
import dev.skynet.core.net.ChatSession
import dev.skynet.core.net.HistoryMessage
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetClient
import dev.skynet.core.net.SkynetUnreachableException
import dev.skynet.core.net.ToolCall
import dev.skynet.core.net.TurnMetrics
import dev.skynet.core.net.TurnTimings
import dev.skynet.core.store.DeviceCredentials
import java.util.UUID
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch

enum class Role { User, Assistant, Error }

/** Why a turn failed; the UI turns it into Spanish text. */
enum class ChatError { Unreachable, BrainDown, SttDown, NoSpeech, TooManySteps, Revoked, Server }

data class ChatItem(
    val id: String,
    val role: Role,
    val text: String,
    val toolCalls: List<ToolCall> = emptyList(),
    val error: ChatError? = null,
    /** The user turn was spoken; [text] is Whisper's transcript. */
    val spoken: Boolean = false,
)

/** What the last turn cost, for the lab's Chat tab. */
data class TurnStats(val metrics: TurnMetrics?, val timings: TurnTimings?, val clientMs: Long)

data class ChatUiState(
    val sessionId: String,
    val items: List<ChatItem> = emptyList(),
    val sending: Boolean = false,
    val loadingHistory: Boolean = false,
    val historyError: ChatError? = null,
    val sessions: List<ChatSession> = emptyList(),
    val lastTurn: TurnStats? = null,
)

/** Remembers the open thread between launches. */
interface ChatPrefs {
    var sessionId: String?

    companion object {
        /** The phone's stored choice, shared by the chat screen and the hands-free service. */
        fun of(context: Context): ChatPrefs = SharedChatPrefs(context)
    }
}

private class SharedChatPrefs(context: Context) : ChatPrefs {
    private val prefs = context.applicationContext.getSharedPreferences("skynet_chat", Context.MODE_PRIVATE)
    override var sessionId: String?
        get() = prefs.getString("session_id", null)
        set(value) = prefs.edit().putString("session_id", value).apply()
}

/**
 * One chat thread with Skynet on the PC. Turns run the same orchestrator as
 * the web chat; the phone only sends text or audio and shows the answer.
 */
class ChatViewModel(
    private val api: ChatApi,
    private val prefs: ChatPrefs,
    private val clock: () -> Long = System::currentTimeMillis,
) : ViewModel() {

    private val _state = MutableStateFlow(ChatUiState(sessionId = prefs.sessionId ?: newSessionId().also { prefs.sessionId = it }))
    val state: StateFlow<ChatUiState> = _state.asStateFlow()

    private val _replies = MutableSharedFlow<String>(extraBufferCapacity = 4)

    /** Each assistant reply as it arrives, so voice can speak it. */
    val replies: SharedFlow<String> = _replies.asSharedFlow()

    private val _errors = MutableSharedFlow<ChatError>(extraBufferCapacity = 4)

    /** A revoked token surfaces here so the session can unpair. */
    val errors: SharedFlow<ChatError> = _errors.asSharedFlow()

    init {
        loadHistory()
        refreshSessions()
    }

    /** Send a typed turn. [tools] limits the tools offered (the lab's toggles). */
    fun send(text: String, tools: List<String>? = null) {
        val message = text.trim()
        if (message.isEmpty() || _state.value.sending) return

        val pending = ChatItem(id = UUID.randomUUID().toString(), role = Role.User, text = message)
        runTurn(pending) { api.chat(message, _state.value.sessionId, tools) }
    }

    /** Send a spoken turn (16 kHz mono WAV); the PC transcribes it. */
    fun sendAudio(wav: ByteArray, tools: List<String>? = null) {
        if (_state.value.sending) return

        val pending = ChatItem(id = UUID.randomUUID().toString(), role = Role.User, text = "…", spoken = true)
        runTurn(pending) { api.chatAudio(wav, _state.value.sessionId, tools) }
    }

    private fun runTurn(pending: ChatItem, call: suspend () -> ChatResponse) {
        _state.update { it.copy(items = it.items + pending, sending = true) }
        val startedAt = clock()

        viewModelScope.launch {
            try {
                val response = call()
                val assistant = ChatItem(
                    id = UUID.randomUUID().toString(),
                    role = Role.Assistant,
                    text = response.reply,
                    toolCalls = response.toolCalls,
                )
                _state.update { state ->
                    val items = state.items.map { item ->
                        if (item.id == pending.id && pending.spoken) item.copy(text = response.transcript ?: item.text) else item
                    }
                    state.copy(
                        items = items + assistant,
                        sending = false,
                        lastTurn = TurnStats(response.metrics, response.timings, clock() - startedAt),
                    )
                }
                _replies.tryEmit(response.reply)
                refreshSessions()
            } catch (e: Exception) {
                val error = classify(e) ?: throw e
                _state.update { state ->
                    // A spoken turn that wasn't understood leaves no "…" bubble behind.
                    val items = if (pending.spoken) state.items.filterNot { it.id == pending.id } else state.items
                    state.copy(
                        items = items + ChatItem(UUID.randomUUID().toString(), Role.Error, "", error = error),
                        sending = false,
                    )
                }
                _errors.tryEmit(error)
            }
        }
    }

    /** Start a fresh thread; the old one stays on the PC and in the thread list. */
    fun newSession() {
        val id = newSessionId()
        prefs.sessionId = id
        _state.update { it.copy(sessionId = id, items = emptyList(), historyError = null, lastTurn = null) }
    }

    fun openSession(sessionId: String) {
        prefs.sessionId = sessionId
        _state.update { it.copy(sessionId = sessionId, items = emptyList(), lastTurn = null) }
        loadHistory()
    }

    fun loadHistory() {
        val sessionId = _state.value.sessionId
        _state.update { it.copy(loadingHistory = true, historyError = null) }

        viewModelScope.launch {
            try {
                val history = api.history(sessionId).history
                _state.update { state ->
                    if (state.sessionId != sessionId) state else state.copy(items = history.map(::toItem), loadingHistory = false)
                }
            } catch (e: Exception) {
                val error = classify(e) ?: throw e
                _state.update { it.copy(loadingHistory = false, historyError = error) }
                _errors.tryEmit(error)
            }
        }
    }

    fun refreshSessions() {
        viewModelScope.launch {
            runCatching { api.sessions().sessions }.onSuccess { sessions -> _state.update { it.copy(sessions = sessions) } }
        }
    }

    private fun toItem(message: HistoryMessage): ChatItem = ChatItem(
        id = UUID.randomUUID().toString(),
        role = if (message.role == "user") Role.User else Role.Assistant,
        text = message.content,
        toolCalls = message.toolTrace.orEmpty(),
    )

    companion object {
        /** Phone threads are named so they're easy to tell apart on the PC. */
        fun newSessionId(): String = "phone-" + UUID.randomUUID().toString().take(8)

        internal fun classify(e: Exception): ChatError? = when (e) {
            is SkynetUnreachableException -> ChatError.Unreachable
            is SkynetApiException -> when {
                e.status == 401 -> ChatError.Revoked
                e.error == "brain_unreachable" || e.error == "ollama_unreachable" -> ChatError.BrainDown
                e.error == "stt_unreachable" -> ChatError.SttDown
                e.error == "empty_transcript" -> ChatError.NoSpeech
                e.error == "max_iterations" -> ChatError.TooManySteps
                else -> ChatError.Server
            }
            else -> null
        }

        fun factory(context: Context, credentials: DeviceCredentials): ViewModelProvider.Factory = viewModelFactory {
            initializer { ChatViewModel(SkynetClient(credentials.baseUrl, credentials.token), SharedChatPrefs(context)) }
        }
    }
}
