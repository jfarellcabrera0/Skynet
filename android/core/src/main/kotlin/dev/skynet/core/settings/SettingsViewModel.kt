package dev.skynet.core.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import dev.skynet.core.chat.ChatError
import dev.skynet.core.chat.ChatViewModel
import dev.skynet.core.net.GoogleAccountInfo
import dev.skynet.core.net.Integration
import dev.skynet.core.net.OwntracksStatus
import dev.skynet.core.net.PreapprovalConfirmation
import dev.skynet.core.net.SettingsApi
import dev.skynet.core.net.SkynetClient
import dev.skynet.core.net.ToolSetting
import dev.skynet.core.store.DeviceCredentials
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch

data class SettingsUiState(
    val loading: Boolean = false,
    val accounts: List<GoogleAccountInfo> = emptyList(),
    val redirectUri: String? = null,
    val tools: List<ToolSetting> = emptyList(),
    val owntracks: OwntracksStatus? = null,
    val integrations: List<Integration> = emptyList(),
    /** A pre-approval the owner still has to confirm (push or PC). */
    val confirmation: PreapprovalConfirmation? = null,
    /** Which account is resyncing, to show progress on it. */
    val syncing: Int? = null,
    val error: ChatError? = null,
)

/** Ajustes: everything here lives on the PC; the phone only shows and switches it. */
class SettingsViewModel(private val api: SettingsApi) : ViewModel() {

    private val _state = MutableStateFlow(SettingsUiState())
    val state: StateFlow<SettingsUiState> = _state.asStateFlow()

    private val _open = MutableSharedFlow<String>(extraBufferCapacity = 2)

    /** Links to open in the browser or another app (Google consent, OwnTracks, ntfy). */
    val open: SharedFlow<String> = _open.asSharedFlow()

    /** Reload everything; called on resume, so a consent finished in the browser shows up. */
    fun refresh() {
        _state.update { it.copy(loading = true, error = null) }
        viewModelScope.launch {
            guarded {
                val accounts = api.googleAccounts()
                val tools = api.tools().tools
                val owntracks = api.owntracks()
                val integrations = api.integrations().integrations
                _state.update {
                    it.copy(
                        loading = false,
                        accounts = accounts.accounts,
                        redirectUri = accounts.redirectUri,
                        tools = tools,
                        owntracks = owntracks,
                        integrations = integrations,
                    )
                }
            }
            _state.update { it.copy(loading = false) }
        }
    }

    /** Start adding a Google account: the consent runs in the browser. */
    fun addGoogleAccount() {
        viewModelScope.launch { guarded { _open.tryEmit(api.googleLink().url) } }
    }

    fun syncAccount(id: Int) {
        _state.update { it.copy(syncing = id) }
        viewModelScope.launch {
            guarded {
                val account = api.syncGoogleAccount(id)
                _state.update { state -> state.copy(accounts = state.accounts.map { if (it.id == id) account else it }) }
            }
            _state.update { it.copy(syncing = null) }
        }
    }

    fun selectCalendar(accountId: Int, calendarId: Int, selected: Boolean) {
        // Optimistic: flip it now, put it back if the PC refuses.
        setCalendar(accountId, calendarId, selected)
        viewModelScope.launch {
            val ok = guarded { api.selectCalendar(calendarId, selected) }
            if (!ok) setCalendar(accountId, calendarId, !selected)
        }
    }

    fun disconnectAccount(id: Int) {
        viewModelScope.launch {
            guarded {
                api.disconnectGoogleAccount(id)
                _state.update { state -> state.copy(accounts = state.accounts.filterNot { it.id == id }) }
            }
        }
    }

    fun setToolEnabled(name: String, enabled: Boolean) {
        viewModelScope.launch { guarded { _state.update { it.copy(tools = api.updateTool(name, enabled = enabled).tools) } } }
    }

    /**
     * Turning a pre-approval off applies at once; turning it on only asks: the
     * owner confirms from the notification or on the PC, then [refresh] shows it.
     */
    fun setToolPreapproved(name: String, preapproved: Boolean) {
        viewModelScope.launch {
            guarded {
                val response = api.updateTool(name, preapproved = preapproved)
                _state.update { it.copy(tools = response.tools, confirmation = response.confirmation) }
            }
        }
    }

    fun dismissConfirmation() {
        _state.update { it.copy(confirmation = null) }
    }

    fun openLink(link: String) {
        _open.tryEmit(link)
    }

    private fun setCalendar(accountId: Int, calendarId: Int, selected: Boolean) {
        _state.update { state ->
            state.copy(accounts = state.accounts.map { account ->
                if (account.id != accountId) account
                else account.copy(calendars = account.calendars.map { if (it.id == calendarId) it.copy(selected = selected) else it })
            })
        }
    }

    /** Runs [block]; a failure becomes the screen's error. True when it succeeded. */
    private suspend fun guarded(block: suspend () -> Unit): Boolean = try {
        block()
        true
    } catch (e: Exception) {
        val error = ChatViewModel.classify(e) ?: throw e
        _state.update { it.copy(error = error) }
        false
    }

    companion object {
        fun factory(credentials: DeviceCredentials): ViewModelProvider.Factory = viewModelFactory {
            initializer { SettingsViewModel(SkynetClient(credentials.baseUrl, credentials.token)) }
        }
    }
}
