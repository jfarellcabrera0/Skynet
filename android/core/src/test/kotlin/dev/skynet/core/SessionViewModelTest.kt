package dev.skynet.core

import dev.skynet.core.net.DeviceInfo
import dev.skynet.core.net.MeResponse
import dev.skynet.core.net.PairResponse
import dev.skynet.core.net.Scopes
import dev.skynet.core.net.ServerInfo
import dev.skynet.core.net.SkynetApi
import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetUnreachableException
import dev.skynet.core.session.Connection
import dev.skynet.core.session.SessionError
import dev.skynet.core.session.SessionState
import dev.skynet.core.session.SessionViewModel
import dev.skynet.core.store.CredentialRepository
import dev.skynet.core.store.DeviceCredentials
import java.io.IOException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class SessionViewModelTest {

    private val link = "skynet://pair?url=https%3A%2F%2Fpc.ts.net%3A8446%2Fmobile&code=CODE12345678"

    private class MemoryStore(var saved: DeviceCredentials? = null) : CredentialRepository {
        override fun load() = saved
        override fun save(credentials: DeviceCredentials) { saved = credentials }
        override fun clear() { saved = null }
    }

    private class FakeApi(
        var scopes: List<String> = listOf(Scopes.CHAT),
        var meError: Exception? = null,
        var pairError: Exception? = null,
    ) : SkynetApi {
        val calls = mutableListOf<String>()

        override suspend fun pair(code: String, deviceName: String?): PairResponse {
            calls += "pair:$code:$deviceName"
            pairError?.let { throw it }
            return PairResponse("t0k3n", DeviceInfo(1, deviceName ?: "Android", scopes))
        }

        override suspend fun me(): MeResponse {
            calls += "me"
            meError?.let { throw it }
            return MeResponse(DeviceInfo(1, "Pixel", scopes), ServerInfo("Skynet", "Europe/Madrid"))
        }

        override suspend fun revoke() {
            calls += "revoke"
        }
    }

    private val store = MemoryStore()
    private val api = FakeApi()

    private fun viewModel(scope: String = Scopes.CHAT) = SessionViewModel(store, scope, "Pixel") { _, _ -> api }

    @Before
    fun setUp() {
        Dispatchers.setMain(UnconfinedTestDispatcher())
    }

    @After
    fun tearDown() {
        Dispatchers.resetMain()
    }

    @Test
    fun `pairs, stores the token and checks the connection`() {
        val vm = viewModel()

        vm.pair(link)

        val state = vm.state.value as SessionState.Paired
        assertEquals(Connection.Online, state.connection)
        assertEquals("https://pc.ts.net:8446/mobile", store.saved?.baseUrl)
        assertEquals("t0k3n", store.saved?.token)
        assertEquals(listOf("pair:CODE12345678:Pixel", "me"), api.calls)
    }

    @Test
    fun `refuses a link it cannot parse without calling the server`() {
        val vm = viewModel()

        vm.pair("hello")

        assertEquals(SessionState.Unpaired(SessionError.InvalidLink), vm.state.value)
        assertTrue(api.calls.isEmpty())
    }

    @Test
    fun `gives back a token that lacks the scope the app needs`() {
        val vm = viewModel(Scopes.LAB)

        vm.pair(link)

        assertEquals(SessionState.Unpaired(SessionError.MissingScope), vm.state.value)
        assertNull(store.saved)
        assertEquals("revoke", api.calls.last())
    }

    @Test
    fun `maps used codes and unreachable servers to their errors`() {
        api.pairError = SkynetApiException(422, "invalid_pairing_code", null)
        val vm = viewModel()
        vm.pair(link)
        assertEquals(SessionState.Unpaired(SessionError.InvalidCode), vm.state.value)

        api.pairError = SkynetUnreachableException(IOException("timeout"))
        vm.pair(link)
        assertEquals(SessionState.Unpaired(SessionError.Unreachable), vm.state.value)
    }

    @Test
    fun `restores a saved pairing and shows offline when the PC does not answer`() {
        store.saved = DeviceCredentials("https://pc.ts.net/mobile", "t0k3n", "Pixel", listOf(Scopes.CHAT))
        api.meError = SkynetUnreachableException(IOException("no route"))

        val vm = viewModel()

        val state = vm.state.value as SessionState.Paired
        assertEquals(Connection.Offline, state.connection)
        assertEquals("t0k3n", store.saved?.token)
    }

    @Test
    fun `forgets a token the PC revoked`() {
        store.saved = DeviceCredentials("https://pc.ts.net/mobile", "t0k3n", "Pixel", listOf(Scopes.CHAT))
        api.meError = SkynetApiException(401, "unauthenticated", null)

        val vm = viewModel()

        assertEquals(SessionState.Unpaired(SessionError.Revoked), vm.state.value)
        assertNull(store.saved)
    }

    @Test
    fun `unpairing clears the phone and revokes on the server`() {
        store.saved = DeviceCredentials("https://pc.ts.net/mobile", "t0k3n", "Pixel", listOf(Scopes.CHAT))
        val vm = viewModel()

        vm.unpair()

        assertEquals(SessionState.Unpaired(), vm.state.value)
        assertNull(store.saved)
        assertEquals("revoke", api.calls.last())
    }
}
