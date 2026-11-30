package dev.skynet.core

import dev.skynet.core.chat.isWebLink
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class LinkPolicyTest {

    @Test
    fun `opens only web links from replies`() {
        assertTrue(isWebLink("https://example.com/a?b=c"))
        assertTrue(isWebLink("HTTP://example.com"))

        listOf(
            "intent://scan/#Intent;scheme=zxing;end",
            "skynet://pair?url=https%3A%2F%2Fevil.example&code=AAAAAAAA",
            "javascript:alert(1)",
            "file:///sdcard/x",
            "content://contacts",
            "tel:123",
            "https:",
            "example.com",
        ).forEach { assertFalse(it, isWebLink(it)) }
    }
}
