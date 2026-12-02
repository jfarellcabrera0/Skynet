package dev.skynet.core.voice

import android.content.Context
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/** Voice settings kept on the phone (Ajustes → Voz). */
data class VoiceSettings(
    /** Speak replies to typed and push-to-talk turns too, not only hands-free ones. */
    val speakReplies: Boolean = true,
    val speed: Float = 1f,
    /** Beep after the wake word, when Skynet waits for the command. */
    val wakeBeep: Boolean = true,
)

class VoicePrefs private constructor(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("skynet_voice", Context.MODE_PRIVATE)
    private val _settings = MutableStateFlow(read())
    val settings: StateFlow<VoiceSettings> = _settings.asStateFlow()

    fun update(transform: (VoiceSettings) -> VoiceSettings) {
        val next = transform(_settings.value)
        prefs.edit()
            .putBoolean("speak_replies", next.speakReplies)
            .putFloat("speed", next.speed)
            .putBoolean("wake_beep", next.wakeBeep)
            .apply()
        _settings.value = next
    }

    private fun read() = VoiceSettings(
        speakReplies = prefs.getBoolean("speak_replies", true),
        speed = prefs.getFloat("speed", 1f),
        wakeBeep = prefs.getBoolean("wake_beep", true),
    )

    companion object {
        @Volatile private var instance: VoicePrefs? = null

        fun get(context: Context): VoicePrefs =
            instance ?: synchronized(this) { instance ?: VoicePrefs(context).also { instance = it } }
    }
}
