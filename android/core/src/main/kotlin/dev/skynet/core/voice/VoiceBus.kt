package dev.skynet.core.voice

import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow

/** Where the hands-free loop is, for the chat screen and the notification. */
enum class HandsFree { Off, Listening, Checking, Command, Thinking, Speaking, Offline }

/**
 * In-process link between the hands-free service and the chat screen: the
 * service reports its state and finished turns, the screen reloads the thread.
 */
object VoiceBus {
    private val _state = MutableStateFlow(HandsFree.Off)
    val state: StateFlow<HandsFree> = _state.asStateFlow()

    private val _turns = MutableSharedFlow<String>(extraBufferCapacity = 8)

    /** Session ids of turns the service completed. */
    val turns: SharedFlow<String> = _turns.asSharedFlow()

    fun set(state: HandsFree) {
        _state.value = state
    }

    fun turnCompleted(sessionId: String) {
        _turns.tryEmit(sessionId)
    }
}
