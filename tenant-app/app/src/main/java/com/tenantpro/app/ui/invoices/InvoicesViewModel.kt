package com.tenantpro.app.ui.invoices

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.tenantpro.app.data.model.Invoice
import com.tenantpro.app.data.repository.AuthRepository
import com.tenantpro.app.data.repository.InvoiceRepository
import com.tenantpro.app.utils.NetworkConnectivityObserver
import com.tenantpro.app.utils.Resource
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class InvoicesViewModel @Inject constructor(
    private val invoiceRepository: InvoiceRepository,
    private val authRepository: AuthRepository,
    private val connectivity: NetworkConnectivityObserver
) : ViewModel() {

    private val _invoicesState = MutableStateFlow<Resource<List<Invoice>>>(Resource.Loading)
    val invoicesState: StateFlow<Resource<List<Invoice>>> = _invoicesState.asStateFlow()

    init {
        loadInvoices()

        viewModelScope.launch {
            connectivity.isConnected
                .drop(1)
                .filter { it }
                .collect { loadInvoices(forceRefresh = true, silent = true) }
        }
    }

    fun loadInvoices(forceRefresh: Boolean = false, silent: Boolean = false) {
        viewModelScope.launch {
            val hasVisibleContent = _invoicesState.value is Resource.Success
            if (!silent) _invoicesState.value = Resource.Loading
            when (val result = invoiceRepository.getInvoices(forceRefresh)) {
                is Resource.Success -> {
                    _invoicesState.value = result
                    if (result.fromCache && !forceRefresh) {
                        when (val fresh = invoiceRepository.getInvoices(forceRefresh = true)) {
                            is Resource.Success -> _invoicesState.value = fresh
                            is Resource.Error, Resource.Loading -> Unit
                        }
                    }
                }
                is Resource.Error -> if (!hasVisibleContent) _invoicesState.value = result
                Resource.Loading -> Unit
            }
        }
    }

    private var autoRefreshJob: Job? = null

    /** Keeps the list fresh while the screen is visible so payments and new bills appear quickly. */
    fun startAutoRefresh() {
        if (autoRefreshJob?.isActive == true) return
        autoRefreshJob = viewModelScope.launch {
            while (isActive) {
                delay(AUTO_REFRESH_INTERVAL_MS)
                loadInvoices(forceRefresh = true, silent = true)
            }
        }
    }

    fun stopAutoRefresh() {
        autoRefreshJob?.cancel()
        autoRefreshJob = null
    }

    fun logout(onDone: () -> Unit) {
        viewModelScope.launch {
            authRepository.logout()
            onDone()
        }
    }

    companion object {
        private const val AUTO_REFRESH_INTERVAL_MS = 30_000L
    }
}
