package dev.skynet.lab

import dev.skynet.core.net.DecisionMetrics
import dev.skynet.core.net.DecisionResponse
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

class LabHelpersTest {

    @Test
    fun `spreads repeated runs like the PC lab`() {
        assertEquals(Spread(200.0, 100.0, 900.0), spread(listOf(900.0, 100.0, 200.0)))
        assertEquals(Spread(150.0, 100.0, 200.0), spread(listOf(200.0, 100.0)))
        assertNull(spread(emptyList()))
    }

    @Test
    fun `formats durations`() {
        assertEquals("850 ms", ms(850.0))
        assertEquals("1.50 s", ms(1500.0).orEmpty().replace(',', '.'))
        assertNull(ms(null))
    }

    @Test
    fun `reads Laya's tool route`() {
        val result = Json.parseToJsonElement("""{"answers":{"herramienta":{"choice":"calendario","probabilities":{}}}}""")

        assertEquals("calendario", routeOf(DecisionResponse(result, DecisionMetrics())))
        assertNull(routeOf(DecisionResponse(Json.parseToJsonElement("{}"), DecisionMetrics())))
    }

    @Test
    fun `refuses editor text that isn't a JSON object, saying which field`() {
        assertEquals(0, parseObject("Estado", "").size)
        try {
            parseObject("Estado", "[1, 2]")
            fail("expected IllegalArgumentException")
        } catch (e: IllegalArgumentException) {
            assertTrue(e.message!!.startsWith("Estado: JSON no válido"))
        }
    }
}
