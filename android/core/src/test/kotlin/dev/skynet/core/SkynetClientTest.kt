package dev.skynet.core

import dev.skynet.core.net.SkynetApiException
import dev.skynet.core.net.SkynetClient
import dev.skynet.core.net.SkynetUnreachableException
import kotlinx.coroutines.test.runTest
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test

class SkynetClientTest {

    private lateinit var server: MockWebServer

    @Before
    fun start() {
        server = MockWebServer().apply { start() }
    }

    @After
    fun stop() {
        server.shutdown()
    }

    private fun base() = server.url("/mobile").toString()

    @Test
    fun `pairs without a token and reads the device`() = runTest {
        server.enqueue(
            MockResponse().setResponseCode(201).setBody(
                """{"token":"t0k3n","device":{"id":3,"name":"Pixel 9","scopes":["chat","lab"],"paired_at":"2026-11-30T10:00:00+00:00"}}""",
            ),
        )

        val paired = SkynetClient(base()).pair("CODE1234", "Pixel 9")

        val request = server.takeRequest()
        assertEquals("/mobile/pair", request.path)
        assertNull(request.getHeader("Authorization"))
        assertEquals("""{"code":"CODE1234","device_name":"Pixel 9"}""", request.body.readUtf8())
        assertEquals("t0k3n", paired.token)
        assertTrue(paired.device.hasScope("lab"))
    }

    @Test
    fun `sends the device token and ignores fields it does not know`() = runTest {
        server.enqueue(
            MockResponse().setBody(
                """{"device":{"id":3,"name":"Pixel","scopes":["chat"],"extra":1},"server":{"name":"Skynet","timezone":"Europe/Madrid"},"new":true}""",
            ),
        )

        val me = SkynetClient(base(), token = "t0k3n").me()

        assertEquals("Bearer t0k3n", server.takeRequest().getHeader("Authorization"))
        assertEquals("Europe/Madrid", me.server.timezone)
    }

    @Test
    fun `sends a spoken turn as multipart WAV with the thread`() = runTest {
        server.enqueue(MockResponse().setBody("""{"reply":"Hola","session_id":"phone-1","input":"audio","transcript":"hola"}"""))

        val response = SkynetClient(base(), token = "t").chatAudio(byteArrayOf(1, 2, 3), "phone-1", tools = emptyList())

        val request = server.takeRequest()
        val body = request.body.readUtf8()
        assertEquals("/mobile/chat", request.path)
        assertTrue(request.getHeader("Content-Type")!!.startsWith("multipart/form-data"))
        assertTrue(body.contains("name=\"audio\"; filename=\"turn.wav\""))
        assertTrue(body.contains("Content-Type: audio/wav"))
        assertTrue(body.contains("name=\"session_id\"\r\nContent-Length: 7\r\n\r\nphone-1"))
        // No tools: one blank tools[] entry, as the server expects.
        assertTrue(body.contains("name=\"tools[]\"\r\nContent-Length: 0"))
        assertEquals("hola", response.transcript)
    }

    @Test
    fun `asks for a long history of one thread and omits null tools in text turns`() = runTest {
        server.enqueue(MockResponse().setBody("""{"session_id":"phone-1","history":[{"role":"user","content":"Hola","tool_trace":null}]}"""))
        server.enqueue(MockResponse().setBody("""{"reply":"Hola","tool_calls":[{"name":"consultar_agenda","arguments":{"dias":1},"result":{"eventos":[]},"duration_ms":12.5}]}"""))

        val history = SkynetClient(base(), token = "t").history("phone-1", limit = 100)
        val turn = SkynetClient(base(), token = "t").chat("Hola", "phone-1")

        assertEquals("/mobile/chat/history?session_id=phone-1&limit=100", server.takeRequest().path)
        assertEquals("""{"message":"Hola","session_id":"phone-1"}""", server.takeRequest().body.readUtf8())
        assertEquals("Hola", history.history.single().content)
        assertEquals(12.5, turn.toolCalls.single().durationMs!!, 0.0)
    }

    @Test
    fun `streams the lab brain's server-sent events in order`() = runTest {
        server.enqueue(
            MockResponse().setHeader("Content-Type", "text/event-stream").setBody(
                "data: {\"type\":\"reasoning\",\"text\":\"pienso\"}\n\n" +
                    "data: {\"type\":\"content\",\"text\":\"Ho\"}\n\n" +
                    ": keep-alive\n\n" +
                    "data: {\"type\":\"content\",\"text\":\"la\"}\n\n" +
                    "data: {\"type\":\"metrics\",\"metrics\":{\"ttftMs\":120.5,\"totalMs\":900,\"usage\":{\"promptTokens\":30,\"completionTokens\":2,\"totalTokens\":32}}}\n\n",
            ),
        )
        val events = mutableListOf<dev.skynet.core.net.BrainEvent>()

        SkynetClient(base(), token = "t").labBrain(
            dev.skynet.core.net.BrainRequest(listOf(dev.skynet.core.net.LabMessage("user", "hola")), thinking = false),
        ) { events += it }

        assertEquals("/mobile/lab/brain", server.takeRequest().path)
        assertEquals(
            listOf(
                dev.skynet.core.net.BrainEvent.Reasoning("pienso"),
                dev.skynet.core.net.BrainEvent.Content("Ho"),
                dev.skynet.core.net.BrainEvent.Content("la"),
            ),
            events.take(3),
        )
        val metrics = (events[3] as dev.skynet.core.net.BrainEvent.Metrics).metrics
        assertEquals(120.5, metrics.ttftMs!!, 0.0)
        assertEquals(30, metrics.usage!!.promptTokens)
    }

    @Test
    fun `returns a tool's validation errors instead of throwing`() = runTest {
        server.enqueue(MockResponse().setResponseCode(422).setBody("""{"error":"invalid_arguments","validation":["consulta is required"]}"""))

        val run = SkynetClient(base(), token = "t").runTool("buscar_notas", kotlinx.serialization.json.JsonObject(emptyMap()))

        assertEquals("""{"arguments":{}}""", server.takeRequest().body.readUtf8())
        assertEquals("invalid_arguments", run.error)
    }

    @Test
    fun `revokes with DELETE on me`() = runTest {
        server.enqueue(MockResponse().setResponseCode(204))

        SkynetClient(base(), token = "t0k3n").revoke()

        val request = server.takeRequest()
        assertEquals("DELETE", request.method)
        assertEquals("/mobile/me", request.path)
    }

    @Test
    fun `turns error statuses into SkynetApiException with the error code`() = runTest {
        server.enqueue(MockResponse().setResponseCode(422).setBody("""{"error":"invalid_pairing_code"}"""))

        try {
            SkynetClient(base()).pair("CODE1234", null)
            fail("expected SkynetApiException")
        } catch (e: SkynetApiException) {
            assertEquals(422, e.status)
            assertEquals("invalid_pairing_code", e.error)
        }
    }

    @Test
    fun `reports an unreachable server separately`() = runTest {
        val url = base()
        server.shutdown()

        try {
            SkynetClient(url, token = "t").me()
            fail("expected SkynetUnreachableException")
        } catch (e: SkynetUnreachableException) {
            // Tailscale off or PC asleep: the UI says so instead of a server error.
        }
    }
}
