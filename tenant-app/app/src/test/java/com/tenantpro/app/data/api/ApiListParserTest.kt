package com.tenantpro.app.data.api

import com.google.gson.Gson
import com.google.gson.JsonParser
import com.google.gson.reflect.TypeToken
import com.tenantpro.app.data.model.Payment
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class ApiListParserTest {
    @Test
    fun `payment history accepts the paginated Laravel response`() {
        val payload = JsonParser.parseString(
            """{"data":[{"id":"payment","amount":"25.00","status":"SUCCESSFUL","payment_phone":"254700000000","metadata":{"invoice_allocations":[{"invoice_id":"invoice","amount":25}]},"invoice":{"billing_type":"RENT","period_month":12,"period_year":2026},"transactions":[]}]}"""
        )
        val items = extractApiList(payload, listOf("data", "payments", "items", "results"), "payment-history")
        val type = object : TypeToken<List<Payment>>() {}.type
        val payments: List<Payment> = Gson().fromJson(items, type)

        assertEquals(25.0, payments.single().amount, 0.0)
        assertEquals("invoice", payments.single().metadata?.invoiceAllocations?.single()?.invoiceId)
        assertEquals("RENT", payments.single().invoice?.billingType)
    }

    @Test
    fun `unexpected scalar responses are errors instead of empty invoices or payments`() {
        val scalar = JsonParser.parseString(""""unexpected response"""")
        for (description in listOf("invoice", "payment-history")) {
            val error = runCatching { extractApiList(scalar, listOf("data"), description) }.exceptionOrNull()
            assertTrue(error is IllegalStateException)
            assertEquals("Unexpected $description response from server", error?.message)
        }
    }

    @Test
    fun `legacy direct arrays and backend error messages remain supported`() {
        val direct = JsonParser.parseString("""[{"id":"invoice"}]""")
        assertEquals(1, extractApiList(direct, listOf("data"), "invoice").size())
        val error = runCatching {
            extractApiList(JsonParser.parseString("""{"message":"Service unavailable"}"""), listOf("data"), "invoice")
        }.exceptionOrNull()
        assertEquals("Service unavailable", error?.message)
    }
}
