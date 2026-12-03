package com.tenantpro.app.data.api

import com.google.gson.JsonArray
import com.google.gson.JsonElement

internal fun extractApiList(payload: JsonElement?, keys: List<String>, description: String): JsonArray {
    if (payload == null || payload.isJsonNull) return JsonArray()
    if (payload.isJsonArray) return payload.asJsonArray
    if (payload.isJsonObject) {
        val obj = payload.asJsonObject
        return keys.firstNotNullOfOrNull { key -> obj.get(key)?.takeIf { it.isJsonArray }?.asJsonArray }
            ?: throw IllegalStateException(
                obj.get("message")?.asString
                    ?: obj.get("error")?.asString
                    ?: "Unexpected $description response from server"
            )
    }
    throw IllegalStateException("Unexpected $description response from server")
}
