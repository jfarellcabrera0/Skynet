package dev.skynet.core

import dev.skynet.core.pairing.PairingLink
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class PairingLinkTest {

    private val code = "AbCdEfGhIjKlMnOpQrStUvWxYz012345"

    @Test
    fun `parses the link device pair prints`() {
        val link = PairingLink.parse("skynet://pair?url=https%3A%2F%2Fpc.tailnet.ts.net%3A8446%2Fmobile&code=$code")

        assertEquals(PairingLink("https://pc.tailnet.ts.net:8446/mobile", code), link)
    }

    @Test
    fun `tolerates surrounding whitespace and a trailing slash`() {
        val link = PairingLink.parse("  skynet://pair?code=$code&url=http%3A%2F%2F10.0.2.2%3A8010%2Fmobile%2F \n")

        assertEquals("http://10.0.2.2:8010/mobile", link?.baseUrl)
    }

    @Test
    fun `rejects anything that is not a pairing link`() {
        listOf(
            "",
            "https://pc.tailnet.ts.net/mobile",
            "skynet://other?url=https%3A%2F%2Fpc&code=$code",
            "skynet://pair?url=https%3A%2F%2Fpc",
            "skynet://pair?code=$code",
            "skynet://pair?url=ftp%3A%2F%2Fpc&code=$code",
            "skynet://pair?url=https%3A%2F%2Fpc&code=short",
            "skynet://pair?url=https%3A%2F%2Fpc&code=has%20space%20in%20it",
        ).forEach { raw -> assertNull(raw, PairingLink.parse(raw)) }
    }
}
