package com.tenantpro.app.data.repository

import com.tenantpro.app.data.api.ApiService
import com.tenantpro.app.data.api.ApiErrorMapper
import com.tenantpro.app.data.api.extractApiList
import com.tenantpro.app.data.local.CacheKeys
import com.tenantpro.app.data.local.CachePolicy
import com.tenantpro.app.data.local.SafeResponseCache
import com.tenantpro.app.data.model.Invoice
import com.tenantpro.app.utils.Resource
import com.google.gson.Gson
import com.google.gson.JsonElement
import com.google.gson.reflect.TypeToken
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class InvoiceRepository @Inject constructor(
    private val api: ApiService,
    private val cache: SafeResponseCache
) {
    private val gson = Gson()
    private val invoiceListType = object : TypeToken<List<Invoice>>() {}.type

    suspend fun getInvoices(forceRefresh: Boolean = false): Resource<List<Invoice>> {
        if (!forceRefresh) {
            cachedInvoices(CachePolicy.SHORT_LIVED_MS)?.let {
                return it
            }
        }
        return try {
            val response = api.getInvoices()
            if (response.isSuccessful) {
                val payload = response.body()
                val invoices = parseInvoices(payload)
                payload?.let { cache.write(CacheKeys.INVOICES, it.toString()) }
                Resource.Success(invoices, retrievedAtMillis = System.currentTimeMillis())
            } else {
                cachedInvoices(CachePolicy.OFFLINE_MAX_AGE_MS) ?: Resource.Error(ApiErrorMapper.fromResponse(response))
            }
        } catch (e: Exception) {
            cachedInvoices(CachePolicy.OFFLINE_MAX_AGE_MS) ?: Resource.Error(ApiErrorMapper.fromThrowable(e))
        }
    }

    suspend fun invalidateCache() = cache.remove(CacheKeys.INVOICES)

    private suspend fun cachedInvoices(maxAgeMillis: Long?): Resource.Success<List<Invoice>>? =
        cache.readWithTimestamp(CacheKeys.INVOICES, maxAgeMillis)?.let { entry ->
            runCatching { parseInvoices(com.google.gson.JsonParser.parseString(entry.payload)) }
                .getOrNull()
                ?.let { Resource.Success(it, fromCache = true, retrievedAtMillis = entry.updatedAt) }
        }

    private fun parseInvoices(payload: JsonElement?): List<Invoice> {
        val invoiceArray = extractApiList(payload, listOf("data", "invoices", "items", "results"), "invoice")
        return gson.fromJson(invoiceArray, invoiceListType)
    }
}
