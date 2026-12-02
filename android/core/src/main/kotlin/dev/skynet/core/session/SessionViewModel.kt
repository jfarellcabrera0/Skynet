package dev.skynet.core.session

import android.app.Application
import android.os.Build
import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import dev.skynet.core.net.MeResponse
import dev.skynet.core.net.SkynetApi
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetClient
import dev.skynet.core.net.SkynetUnreachableException
import dev.skynet.core.pairing.PairingLink
import dev.skynet.core.store.CredentialRepository
import dev.skynet.core.store.CredentialStore
import dev.skynet.core.store.DeviceCredentials
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch

/** Why pairing or the connection check failed; the UI turns it into text. */
enum class SessionError {
    InvalidLink,
    InvalidCode,
    MissingScope,
    Unreachable,
    Revoked,
    Server,
}

enum class Connection { Checking, Online, Offline }

sealed interface SessionState {
    data class Unpaired(val error: SessionError? = null, val busy: Boolean = false) : SessionState

    data class Paired(
        val credentials: DeviceCredentials,
        val me: MeResponse? = null,
        val connection: Connection = Connection.Checking,
    ) : SessionState
}

/**
 * The phone's pairing with Skynet, shared by both apps. [requiredScope] is
 * what the app needs (chat for the production app, lab for the test lab); a
 * code paired without it is refused before any credential is stored.
 */
class SessionViewModel(
    private val store: CredentialRepository,
    private val requiredScope: String,
    private val deviceName: String?,
    private val api: (baseUrl: String, token: String?) -> SkynetApi,
) : ViewModel() {

    private val _state = MutableStateFlow<SessionState>(
        store.load()?.let { SessionState.Paired(it) } ?: SessionState.Unpaired(),
    )
    val state: StateFlow<SessionState> = _state.asStateFlow()

    init {
        if (_state.value is SessionState.Paired) refresh()
    }

    /** Pair from a scanned or pasted `skynet://pair?…` link. */
    fun pair(raw: String) {
        val link = PairingLink.parse(raw)
        if (link == null) {
            _state.value = SessionState.Unpaired(SessionError.InvalidLink)
            return
        }

        _state.value = SessionState.Unpaired(busy = true)
        viewModelScope.launch {
            _state.value = try {
                val paired = api(link.baseUrl, null).pair(link.code, deviceName)
                val credentials = DeviceCredentials(link.baseUrl, paired.token, paired.device.name, paired.device.scopes)
                if (!paired.device.hasScope(requiredScope)) {
                    // Don't keep a token this app can't use; give it back.
                    runCatching { api(link.baseUrl, paired.token).revoke() }
                    SessionState.Unpaired(SessionError.MissingScope)
                } else {
                    store.save(credentials)
                    SessionState.Paired(credentials)
                }
            } catch (e: SkynetApiException) {
                SessionState.Unpaired(if (e.status == 422) SessionError.InvalidCode else SessionError.Server)
            } catch (e: SkynetUnreachableException) {
                SessionState.Unpaired(SessionError.Unreachable)
            }
            if (_state.value is SessionState.Paired) refresh()
        }
    }

    /** Check the token against the server; a revoked token unpairs the phone. */
    fun refresh() {
        val current = _state.value as? SessionState.Paired ?: return
        _state.value = current.copy(connection = Connection.Checking)

        viewModelScope.launch {
            _state.value = try {
                val me = api(current.credentials.baseUrl, current.credentials.token).me()
                current.copy(me = me, connection = Connection.Online)
            } catch (e: SkynetApiException) {
                if (e.status == 401) {
                    store.clear()
                    SessionState.Unpaired(SessionError.Revoked)
                } else {
                    current.copy(connection = Connection.Offline)
                }
            } catch (e: SkynetUnreachableException) {
                current.copy(connection = Connection.Offline)
            }
        }
    }

    /** Forget the pairing here and revoke the token on the server if it answers. */
    fun unpair() {
        val current = _state.value as? SessionState.Paired ?: return
        store.clear()
        _state.value = SessionState.Unpaired()
        viewModelScope.launch {
            runCatching { api(current.credentials.baseUrl, current.credentials.token).revoke() }
        }
    }

    companion object {
        fun factory(application: Application, requiredScope: String): ViewModelProvider.Factory = viewModelFactory {
            initializer {
                SessionViewModel(
                    store = CredentialStore(application),
                    requiredScope = requiredScope,
                    deviceName = listOf(Build.MANUFACTURER, Build.MODEL).joinToString(" ").trim().ifEmpty { null },
                    api = { baseUrl, token -> SkynetClient(baseUrl, token) },
                )
            }
        }
    }
}
