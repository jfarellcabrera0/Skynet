package dev.skynet.core

import dev.skynet.core.chat.ChatError
import dev.skynet.core.net.GoogleAccountInfo
import dev.skynet.core.net.GoogleAccountsResponse
import dev.skynet.core.net.GoogleCalendarInfo
import dev.skynet.core.net.GoogleLinkResponse
import dev.skynet.core.net.Integration
import dev.skynet.core.net.IntegrationsResponse
import dev.skynet.core.net.OwntracksStatus
import dev.skynet.core.net.PreapprovalConfirmation
import dev.skynet.core.net.SettingsApi
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.ToolSetting
import dev.skynet.core.net.ToolSettingsResponse
import dev.skynet.core.settings.SettingsViewModel
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class SettingsViewModelTest {

    private class Fake : SettingsApi {
        val calls = mutableListOf<String>()
        var selectFails = false
        var tools = listOf(ToolSetting("crear_evento", "Crea eventos", "external", enabled = true, preapproved = false))
        val accounts = listOf(
            GoogleAccountInfo(1, "me@gmail.com", primary = true, calendars = listOf(GoogleCalendarInfo(10, "Yo", primary = true, selected = true))),
            GoogleAccountInfo(2, "work@company.com", calendars = listOf(GoogleCalendarInfo(20, "Trabajo", selected = false))),
        )

        override suspend fun googleAccounts() = GoogleAccountsResponse("https://pc/mobile/google/callback", accounts)
        override suspend fun googleLink(): GoogleLinkResponse {
            calls += "link"
            return GoogleLinkResponse("https://pc/mobile/google/start/abc", "https://pc/mobile/google/callback")
        }
        override suspend fun syncGoogleAccount(id: Int) = accounts.first { it.id == id }.copy(calendars = listOf(GoogleCalendarInfo(21, "Nuevo")))
        override suspend fun selectCalendar(id: Int, selected: Boolean) {
            calls += "select:$id:$selected"
            if (selectFails) throw SkynetApiException(500, null, null)
        }
        override suspend fun disconnectGoogleAccount(id: Int) {
            calls += "disconnect:$id"
        }
        override suspend fun tools() = ToolSettingsResponse(tools)
        override suspend fun updateTool(name: String, enabled: Boolean?, preapproved: Boolean?): ToolSettingsResponse {
            calls += "tool:$name:$enabled:$preapproved"
            // Like the server: turning a pre-approval on only asks for confirmation.
            if (preapproved == true) return ToolSettingsResponse(tools, PreapprovalConfirmation(name, "push"))
            tools = tools.map { if (it.name == name) it.copy(enabled = enabled ?: it.enabled, preapproved = preapproved ?: it.preapproved) else it }
            return ToolSettingsResponse(tools)
        }
        override suspend fun owntracks() = OwntracksStatus(enabled = true, configLink = "owntracks:///config?inline=x")
        override suspend fun integrations() = IntegrationsResponse(listOf(Integration("push", "ntfy", "ok", actionLink = "ntfy://pc/skynet")))
    }

    private val api = Fake()

    @Before
    fun setUp() = Dispatchers.setMain(UnconfinedTestDispatcher())

    @After
    fun tearDown() = Dispatchers.resetMain()

    @Test
    fun `loads accounts, tools, OwnTracks and integrations`() {
        val vm = SettingsViewModel(api)

        vm.refresh()

        val state = vm.state.value
        assertEquals(2, state.accounts.size)
        assertEquals("https://pc/mobile/google/callback", state.redirectUri)
        assertEquals("crear_evento", state.tools.single().name)
        assertTrue(state.owntracks!!.enabled)
        assertFalse(state.loading)
    }

    @Test
    fun `opens the Google consent link in the browser`() = runTest {
        val vm = SettingsViewModel(api)
        var opened: String? = null
        val job = launch(UnconfinedTestDispatcher(testScheduler)) { opened = vm.open.first() }

        vm.addGoogleAccount()
        job.join()

        assertEquals("https://pc/mobile/google/start/abc", opened)
    }

    @Test
    fun `selects a calendar at once and puts it back when the PC refuses`() {
        val vm = SettingsViewModel(api).apply { refresh() }

        vm.selectCalendar(2, 20, true)
        assertTrue(vm.state.value.accounts[1].calendars.single().selected)

        api.selectFails = true
        vm.selectCalendar(2, 20, false)
        assertTrue(vm.state.value.accounts[1].calendars.single().selected)
        assertEquals(ChatError.Server, vm.state.value.error)
    }

    @Test
    fun `resyncs and disconnects accounts`() {
        val vm = SettingsViewModel(api).apply { refresh() }

        vm.syncAccount(2)
        assertEquals("Nuevo", vm.state.value.accounts[1].calendars.single().summary)

        vm.disconnectAccount(2)
        assertEquals(listOf(1), vm.state.value.accounts.map { it.id })
    }

    @Test
    fun `switches tools and pre-approvals`() {
        val vm = SettingsViewModel(api).apply { refresh() }

        vm.setToolPreapproved("crear_evento", true)
        vm.setToolEnabled("crear_evento", false)

        assertEquals(listOf("tool:crear_evento:null:true", "tool:crear_evento:false:null"), api.calls)
        assertFalse(vm.state.value.tools.single().enabled)
        // Not pre-approved yet: it waits for the push confirmation.
        assertFalse(vm.state.value.tools.single().preapproved)
        assertEquals(PreapprovalConfirmation("crear_evento", "push"), vm.state.value.confirmation)

        vm.dismissConfirmation()
        assertEquals(null, vm.state.value.confirmation)
    }
}
