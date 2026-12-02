package com.tenantpro.app.data.repository

import com.tenantpro.app.data.api.ApiService
import com.tenantpro.app.data.api.ApiErrorMapper
import com.tenantpro.app.data.local.CacheKeys
import com.tenantpro.app.data.local.CachePolicy
import com.tenantpro.app.data.local.SafeResponseCache
import com.tenantpro.app.data.model.InitiatePaymentRequest
import com.tenantpro.app.data.model.InitiatePaymentResponse
import com.tenantpro.app.data.model.ManualPaymentInstructions
import com.tenantpro.app.data.model.ManualPaymentInstructionsRequest
import com.tenantpro.app.data.model.Payment
import com.tenantpro.app.data.model.PaymentStatusResponse
import com.tenantpro.app.utils.Resource
import com.tenantpro.app.utils.NetworkConnectivityObserver
import com.google.gson.Gson
import com.google.gson.JsonArray
import com.google.gson.JsonElement
import com.google.gson.reflect.TypeToken
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.first

@Singleton
class PaymentRepository @Inject constructor(
    private val api: ApiService,
    private val cache: SafeResponseCache,
    private val connectivity: NetworkConnectivityObserver
) {
    private val gson = Gson()
    private val paymentListType = object : TypeToken<List<Payment>>() {}.type

    suspend fun getManualPaymentInstructions(invoiceIds: List<String>): Resource<ManualPaymentInstructions> {
        val key = CacheKeys.manualPaymentInstructions(invoiceIds)
        return try {
            val response = api.getManualPaymentInstructions(ManualPaymentInstructionsRequest(invoiceIds))
            val body = response.body()
            if (response.isSuccessful && body != null) {
                cache.write(key, gson.toJson(body))
                Resource.Success(body)
            } else if (response.isSuccessful) {
                Resource.Error("Manual payment details were empty.")
            } else if (response.code() == 408 || response.code() >= 500) {
                cachedManualInstructions(key)?.let { Resource.Success(it, fromCache = true) }
                    ?: Resource.Error(ApiErrorMapper.fromResponse(response))
            } else {
                Resource.Error(ApiErrorMapper.fromResponse(response))
            }
        } catch (e: Exception) {
            if (ApiErrorMapper.isConnectivityError(e)) {
                cachedManualInstructions(key)?.let { return Resource.Success(it, fromCache = true) }
            }
            Resource.Error(ApiErrorMapper.fromThrowable(e))
        }
    }

    private suspend fun cachedManualInstructions(key: String): ManualPaymentInstructions? =
        cache.read(key, CachePolicy.OFFLINE_MAX_AGE_MS)?.let {
            runCatching { gson.fromJson(it, ManualPaymentInstructions::class.java) }.getOrNull()
        }

    /** Triggers an M-Pesa STK Push for the given invoice. */
    suspend fun initiatePayment(
        invoiceIds: List<String>,
        phoneNumber: String,
        amount: Double? = null
    ): Resource<InitiatePaymentResponse> {
        if (!connectivity.isConnected.first()) {
            return Resource.Error("Internet is required to start an M-Pesa payment. Your invoices remain available offline.")
        }
        return try {
        val response = api.initiatePayment(
            InitiatePaymentRequest(
                // Always include the primary invoice for compatibility with
                // production servers that predate multi-invoice payments.
                invoiceId = invoiceIds.firstOrNull(),
                invoiceIds = invoiceIds.takeIf { it.size > 1 },
                phoneNumber = phoneNumber,
                amount = amount
            )
        )
        if (response.isSuccessful) {
            cache.remove(CacheKeys.INVOICES)
            cache.remove(CacheKeys.PAYMENTS)
            invoiceIds.forEach { cache.remove(CacheKeys.paymentsForInvoice(it)) }
            Resource.Success(response.body() ?: InitiatePaymentResponse("STK Push sent. Check your phone.", null, null))
        } else {
            Resource.Error(ApiErrorMapper.fromResponse(response))
        }
    } catch (e: Exception) {
        Resource.Error(ApiErrorMapper.fromThrowable(e))
        }
    }

    sealed class PaymentStatusResult {
        data class Available(val status: PaymentStatusResponse) : PaymentStatusResult()
        /** The server predates the status endpoint; the client cannot confirm the result. */
        data object Unsupported : PaymentStatusResult()
        data class Error(val message: String) : PaymentStatusResult()
    }

    /** Polls the settlement status of an initiated M-Pesa payment. */
    suspend fun getPaymentStatus(paymentId: String): PaymentStatusResult = try {
        val response = api.getPaymentStatus(paymentId)
        when {
            response.isSuccessful && response.body() != null ->
                PaymentStatusResult.Available(response.body()!!)
            response.code() == 404 -> PaymentStatusResult.Unsupported
            else -> PaymentStatusResult.Error(ApiErrorMapper.fromResponse(response))
        }
    } catch (e: Exception) {
        PaymentStatusResult.Error(ApiErrorMapper.fromThrowable(e))
    }

    /** Drops billing caches so invoice and payment screens refetch fresh data immediately. */
    suspend fun clearBillingCaches(invoiceIds: List<String> = emptyList()) {
        cache.remove(CacheKeys.INVOICES)
        cache.remove(CacheKeys.PAYMENTS)
        invoiceIds.forEach { cache.remove(CacheKeys.paymentsForInvoice(it)) }
    }

    /** Fetches payment records for a specific invoice. */
    suspend fun getPayments(forceRefresh: Boolean = false): Resource<List<Payment>> {
        if (!forceRefresh) {
            cachedPayments(CacheKeys.PAYMENTS, CachePolicy.SHORT_LIVED_MS)?.let {
                return Resource.Success(it, fromCache = true)
            }
        }
        return try {
            val response = api.getPayments()
            if (response.isSuccessful) {
                val payload = response.body()
                val payments = parsePayments(payload)
                payload?.let { cache.write(CacheKeys.PAYMENTS, it.toString()) }
                Resource.Success(payments)
            } else {
                cachedPayments(CacheKeys.PAYMENTS, CachePolicy.OFFLINE_MAX_AGE_MS)?.let {
                    Resource.Success(it, fromCache = true)
                } ?: Resource.Error(ApiErrorMapper.fromResponse(response))
            }
        } catch (e: Exception) {
            cachedPayments(CacheKeys.PAYMENTS, CachePolicy.OFFLINE_MAX_AGE_MS)?.let {
                Resource.Success(it, fromCache = true)
            } ?: Resource.Error(ApiErrorMapper.fromThrowable(e))
        }
    }

    private fun parsePayments(payload: JsonElement?): List<Payment> {
        if (payload == null || payload.isJsonNull) return emptyList()

        val paymentArray = when {
            payload.isJsonArray -> payload.asJsonArray
            payload.isJsonObject -> {
                val obj = payload.asJsonObject
                listOf("data", "payments", "items", "results")
                    .firstNotNullOfOrNull { key ->
                        obj.get(key)?.takeIf { it.isJsonArray }?.asJsonArray
                    }
                    ?: throw IllegalStateException(
                        obj.get("message")?.asString
                            ?: obj.get("error")?.asString
                            ?: "Unexpected payment-history response from server"
                    )
            }
            else -> JsonArray()
        }

        return gson.fromJson(paymentArray, paymentListType)
    }

    suspend fun getPaymentsByInvoice(invoiceId: String, forceRefresh: Boolean = false): Resource<List<Payment>> {
        val key = CacheKeys.paymentsForInvoice(invoiceId)
        if (!forceRefresh) {
            cachedPayments(key, CachePolicy.SHORT_LIVED_MS)?.let {
                return Resource.Success(it, fromCache = true)
            }
        }
        return try {
            val response = api.getPaymentsByInvoice(invoiceId)
            if (response.isSuccessful) {
                val payments = response.body() ?: emptyList()
                cache.write(key, gson.toJson(payments))
                Resource.Success(payments)
            } else {
                cachedPayments(key, CachePolicy.OFFLINE_MAX_AGE_MS)?.let {
                    Resource.Success(it, fromCache = true)
                } ?: Resource.Error(ApiErrorMapper.fromResponse(response))
            }
        } catch (e: Exception) {
            cachedPayments(key, CachePolicy.OFFLINE_MAX_AGE_MS)?.let {
                Resource.Success(it, fromCache = true)
            } ?: Resource.Error(ApiErrorMapper.fromThrowable(e))
        }
    }

    private suspend fun cachedPayments(key: String, maxAgeMillis: Long?): List<Payment>? =
        cache.read(key, maxAgeMillis)?.let { payload ->
            runCatching { parsePayments(com.google.gson.JsonParser.parseString(payload)) }.getOrNull()
        }
}
