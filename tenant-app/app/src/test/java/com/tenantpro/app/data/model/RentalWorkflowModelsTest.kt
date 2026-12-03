package com.tenantpro.app.data.model

import com.google.gson.Gson
import org.junit.Assert.assertEquals
import org.junit.Test

class RentalWorkflowModelsTest {
    private val gson = Gson()

    @Test
    fun maintenanceReadsLaravelDatesEventsAndPhotos() {
        val item = gson.fromJson(
            """{"id":"request","created_at":"2026-12-01T10:00:00Z","resolved_at":"2026-12-02T10:00:00Z","events":[{"description":"Request submitted.","created_at":"2026-12-01T10:00:00Z"}],"photos":[{"id":42}]}""",
            MaintenanceRequestItem::class.java
        )
        assertEquals("2026-12-01T10:00:00Z", item.createdAt)
        assertEquals("2026-12-02T10:00:00Z", item.resolvedAt)
        assertEquals("Request submitted.", item.events.single().description)
        assertEquals("2026-12-01T10:00:00Z", item.events.single().createdAt)
        assertEquals(42L, item.photos.single().id)
    }

    @Test
    fun inspectionReadsChecklistAndTenantResponse() {
        val item = gson.fromJson(
            """{"id":"inspection","type_label":"Move-In Inspection","checklist_data":[{"item_name":"Walls","condition":"DAMAGED"}],"tenant_response":"DISPUTED","tenant_response_note":"Existing damage","photos":[{"id":9}]}""",
            InspectionItem::class.java
        )
        assertEquals("Move-In Inspection", item.typeLabel)
        assertEquals("Walls", item.checklist?.single()?.itemName)
        assertEquals("DISPUTED", item.response)
        assertEquals("Existing damage", item.responseNote)
        assertEquals(9L, item.photos.single().id)
    }
}
