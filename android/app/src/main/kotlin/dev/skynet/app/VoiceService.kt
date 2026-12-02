package dev.skynet.app

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.media.AudioManager
import android.media.ToneGenerator
import android.os.IBinder
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import androidx.core.content.ContextCompat
import dev.skynet.core.chat.ChatPrefs
import dev.skynet.core.chat.ChatViewModel
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetClient
import dev.skynet.core.store.CredentialStore
import dev.skynet.core.voice.HandsFree
import dev.skynet.core.voice.HandsFreeLoop
import dev.skynet.core.voice.Microphone
import dev.skynet.core.voice.Speaker
import dev.skynet.core.voice.VoiceBus
import dev.skynet.core.voice.VoicePrefs
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch

/**
 * Hands-free mode: a microphone foreground service (so it keeps listening
 * with the screen off) running [HandsFreeLoop]. The ongoing notification
 * shows what it's doing and has a Stop button.
 */
class VoiceService : Service() {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private var loop: Job? = null
    private lateinit var mic: Microphone
    private lateinit var speaker: Speaker
    private val tones by lazy { ToneGenerator(AudioManager.STREAM_MUSIC, 70) }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onCreate() {
        super.onCreate()
        mic = Microphone(this)
        speaker = Speaker(this)
        createChannel()
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == ACTION_STOP) {
            stopSelf()
            return START_NOT_STICKY
        }

        val credentials = CredentialStore(this).load()
        if (credentials == null || !mic.hasPermission()) {
            stopSelf()
            return START_NOT_STICKY
        }

        ServiceCompat.startForeground(this, NOTIFICATION_ID, notification(HandsFree.Listening), ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE)

        if (loop?.isActive != true) {
            val client = SkynetClient(credentials.baseUrl, credentials.token)
            val prefs = ChatPrefs.of(this)
            val voicePrefs = VoicePrefs.get(this)
            val handsFree = HandsFreeLoop(
                api = client,
                voice = client,
                listen = { segmenter -> mic.nextUtterance(segmenter) },
                speak = { audio -> speaker.play(audio, voicePrefs.settings.value.speed) },
                beep = { tones.startTone(ToneGenerator.TONE_PROP_ACK, 150) },
                sessionId = { prefs.sessionId ?: ChatViewModel.newSessionId().also { prefs.sessionId = it } },
                settings = { voicePrefs.settings.value },
                onState = VoiceBus::set,
                onTurn = VoiceBus::turnCompleted,
            )
            loop = scope.launch {
                try {
                    handsFree.run()
                } catch (e: SkynetApiException) {
                    // Token revoked on the PC: stop; the app unpairs on its next check.
                    stopSelf()
                }
            }
            scope.launch {
                VoiceBus.state.collectLatest { state ->
                    if (state != HandsFree.Off) getSystemService(NotificationManager::class.java).notify(NOTIFICATION_ID, notification(state))
                }
            }
        }
        return START_NOT_STICKY
    }

    override fun onDestroy() {
        mic.stop()
        speaker.stop()
        scope.cancel()
        VoiceBus.set(HandsFree.Off)
        runCatching { tones.release() }
        super.onDestroy()
    }

    private fun createChannel() {
        val channel = NotificationChannel(CHANNEL, getString(R.string.voice_channel), NotificationManager.IMPORTANCE_LOW)
        getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
    }

    private fun notification(state: HandsFree): Notification {
        val open = PendingIntent.getActivity(
            this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
        val stop = PendingIntent.getService(
            this, 1, Intent(this, VoiceService::class.java).setAction(ACTION_STOP), PendingIntent.FLAG_IMMUTABLE,
        )
        return NotificationCompat.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_launcher_foreground)
            .setContentTitle(getString(R.string.voice_notification_title))
            .setContentText(getString(handsFreeLabel(state)))
            .setOngoing(true)
            .setSilent(true)
            .setContentIntent(open)
            .addAction(0, getString(R.string.voice_stop), stop)
            .build()
    }

    companion object {
        private const val CHANNEL = "hands_free"
        private const val NOTIFICATION_ID = 7
        private const val ACTION_STOP = "dev.skynet.app.STOP_HANDS_FREE"

        fun start(context: Context) {
            ContextCompat.startForegroundService(context, Intent(context, VoiceService::class.java))
        }

        fun stop(context: Context) {
            context.startService(Intent(context, VoiceService::class.java).setAction(ACTION_STOP))
        }

        fun handsFreeLabel(state: HandsFree): Int = when (state) {
            HandsFree.Off -> R.string.hands_free_off
            HandsFree.Listening -> R.string.hands_free_listening
            HandsFree.Checking -> R.string.hands_free_checking
            HandsFree.Command -> R.string.hands_free_command
            HandsFree.Thinking -> R.string.hands_free_thinking
            HandsFree.Speaking -> R.string.hands_free_speaking
            HandsFree.Offline -> R.string.hands_free_offline
        }
    }
}
