package com.tenantpro.app.ui.payment

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.tenantpro.app.data.model.InitiatePaymentResponse
import com.tenantpro.app.data.model.ManualPaymentInstructions
import com.tenantpro.app.data.repository.AuthRepository
import com.tenantpro.app.data.repository.PaymentRepository
import com.tenantpro.app.utils.Resource
import com.tenantpro.app.utils.normalizeKenyanPhone
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class PaymentViewModel @Inject constructor(
    private val paymentRepository: PaymentRepository,
    private val authRepository: AuthRepository
) : ViewModel() {

    sealed class PaymentPhase {
        data object Processing : PaymentPhase()
        data class Succeeded(val amount: Double, val receipt: String?) : PaymentPhase()
        data class Failed(val message: String) : PaymentPhase()
        /** Prompt was sent but the result could not be confirmed in time. */
        data class Unconfirmed(val message: String) : PaymentPhase()
    }

    private val _payState = MutableStateFlow<Resource<InitiatePaymentResponse>?>(null)
    val payState: StateFlow<Resource<InitiatePaymentResponse>?> = _payState.asStateFlow()

    private val _paymentPhase = MutableStateFlow<PaymentPhase?>(null)
    val paymentPhase: StateFlow<PaymentPhase?> = _paymentPhase.asStateFlow()

    private var statusPollJob: Job? = null
    private var lastInvoiceIds: List<String> = emptyList()

    private val _savedPhone = MutableStateFlow<String?>(null)
    val savedPhone: StateFlow<String?> = _savedPhone.asStateFlow()

    private val _manualInstructions = MutableStateFlow<Resource<ManualPaymentInstructions>?>(null)
    val manualInstructions: StateFlow<Resource<ManualPaymentInstructions>?> = _manualInstructions.asStateFlow()

    init {
        viewModelScope.launch {
            val cachedPhone = authRepository.getSavedPhone()?.trim().orEmpty()
            val cachedMpesaPhone = cachedPhone.asMpesaDisplayNumber()
            if (cachedMpesaPhone != null) {
                _savedPhone.value = cachedMpesaPhone
            }

            // Show the locally saved number immediately, then reconcile it with
            // the server without clearing a usable value when the device is offline.
            when (val profile = authRepository.getMyProfile(forceRefresh = true)) {
                is Resource.Success -> _savedPhone.value = profile.data.phoneNumber
                    .trim()
                    .asMpesaDisplayNumber()
                    ?: _savedPhone.value
                is Resource.Error, Resource.Loading -> Unit
            }
        }
    }

    /**
     * Triggers an M-Pesa STK Push.
     * @param amount null means pay the full remaining balance.
     */
    fun pay(invoiceIds: List<String>, phoneNumber: String, amount: Double?) {
        viewModelScope.launch {
            lastInvoiceIds = invoiceIds
            _payState.value = Resource.Loading
            val result = paymentRepository.initiatePayment(invoiceIds, phoneNumber, amount)
            _payState.value = result
            if (result is Resource.Success) {
                val paymentId = result.data.paymentId
                if (paymentId.isNullOrBlank()) {
                    // Older servers don't return the payment id; we cannot confirm the result.
                    _paymentPhase.value = PaymentPhase.Unconfirmed(
                        result.data.message
                            ?: "STK prompt sent. Confirm on your phone, then check Payment History."
                    )
                } else {
                    _paymentPhase.value = PaymentPhase.Processing
                    startStatusPolling(paymentId)
                }
            }
        }
    }

    private fun startStatusPolling(paymentId: String) {
        statusPollJob?.cancel()
        statusPollJob = viewModelScope.launch {
            val deadline = System.currentTimeMillis() + STATUS_TIMEOUT_MS
            while (isActive && System.currentTimeMillis() < deadline) {
                when (val result = paymentRepository.getPaymentStatus(paymentId)) {
                    is PaymentRepository.PaymentStatusResult.Available -> {
                        val status = result.status
                        when (status.status.uppercase()) {
                            "SUCCESSFUL" -> {
                                paymentRepository.clearBillingCaches(lastInvoiceIds)
                                _paymentPhase.value = PaymentPhase.Succeeded(status.amount, status.mpesaReceipt)
                                return@launch
                            }
                            "CANCELLED" -> {
                                _paymentPhase.value = PaymentPhase.Failed("You cancelled the M-Pesa prompt. No money was deducted.")
                                return@launch
                            }
                            "EXPIRED" -> {
                                _paymentPhase.value = PaymentPhase.Failed("The M-Pesa prompt expired before it was confirmed. No money was deducted.")
                                return@launch
                            }
                            "FAILED", "REVERSED" -> {
                                _paymentPhase.value = PaymentPhase.Failed("The payment could not be completed. Please try again.")
                                return@launch
                            }
                            else -> Unit // PENDING — keep waiting
                        }
                    }
                    is PaymentRepository.PaymentStatusResult.Unsupported -> {
                        _paymentPhase.value = PaymentPhase.Unconfirmed(
                            "STK prompt sent. Confirm on your phone, then check Payment History for the result."
                        )
                        return@launch
                    }
                    is PaymentRepository.PaymentStatusResult.Error -> Unit // transient — retry on next tick
                }
                delay(STATUS_POLL_INTERVAL_MS)
            }
            if (isActive && _paymentPhase.value is PaymentPhase.Processing) {
                _paymentPhase.value = PaymentPhase.Unconfirmed(
                    "We haven't received M-Pesa confirmation yet. If you entered your PIN, the payment may still complete — check Payment History shortly."
                )
            }
        }
    }

    fun dismissPhase() {
        statusPollJob?.cancel()
        statusPollJob = null
        _paymentPhase.value = null
    }

    fun loadManualInstructions(invoiceIds: List<String>) {
        if (invoiceIds.isEmpty() || _manualInstructions.value is Resource.Loading) return
        viewModelScope.launch {
            _manualInstructions.value = Resource.Loading
            _manualInstructions.value = paymentRepository.getManualPaymentInstructions(invoiceIds)
        }
    }

    fun reset() { _payState.value = null }

    private fun String.asMpesaDisplayNumber(): String? {
        val normalized = normalizeKenyanPhone() ?: return null
        return "0${normalized.removePrefix("254")}"
    }

    companion object {
        private const val STATUS_POLL_INTERVAL_MS = 3_000L
        private const val STATUS_TIMEOUT_MS = 2 * 60 * 1000L
    }
}
