package com.tenantpro.app.ui.payment

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.os.Bundle
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import androidx.fragment.app.Fragment
import androidx.fragment.app.viewModels
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import androidx.navigation.fragment.findNavController
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.tenantpro.app.R
import com.tenantpro.app.data.model.ManualPaymentInstructions
import com.tenantpro.app.databinding.DialogPaymentStatusBinding
import com.tenantpro.app.databinding.FragmentPaymentBinding
import com.tenantpro.app.utils.Resource
import com.tenantpro.app.utils.gone
import com.tenantpro.app.utils.normalizeKenyanPhone
import com.tenantpro.app.utils.showErrorSnackbar
import com.tenantpro.app.utils.showSuccessSnackbar
import com.tenantpro.app.utils.toKes
import com.tenantpro.app.utils.visible
import dagger.hilt.android.AndroidEntryPoint
import kotlinx.coroutines.launch
import java.util.Locale

@AndroidEntryPoint
class PaymentFragment : Fragment() {

    private var _binding: FragmentPaymentBinding? = null
    private val binding get() = _binding!!
    private val viewModel: PaymentViewModel by viewModels()
    private var stkPaymentConfigured = false

    override fun onCreateView(
        inflater: LayoutInflater, container: ViewGroup?, savedInstanceState: Bundle?
    ): View {
        _binding = FragmentPaymentBinding.inflate(inflater, container, false)
        return binding.root
    }

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)

        val invoiceIds = arguments?.getStringArrayList("invoiceIds")
            ?.filter { it.isNotBlank() }
            ?.distinct()
            ?.takeIf { it.isNotEmpty() }
            ?: listOfNotNull(arguments?.getString("invoiceId")?.takeIf { it.isNotBlank() })
        val invoiceLabel = arguments?.getString("invoiceLabel") ?: ""
        val invoiceBreakdown = arguments?.getString("invoiceBreakdown").orEmpty()
        val remainingAmount = arguments?.getFloat("remainingAmount") ?: 0f

        binding.tvInvoiceLabel.text = invoiceLabel
        binding.tvRemainingAmount.text = remainingAmount.toDouble().toKes()
        if (binding.etAmount.text.isNullOrBlank() && remainingAmount > 0f) {
            binding.etAmount.setText(
                String.format(Locale.US, "%.2f", remainingAmount)
                    .removeSuffix(".00")
            )
        }

        // Pre-fill phone from DataStore
        viewLifecycleOwner.lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                viewModel.savedPhone.collect { phone ->
                    if (!phone.isNullOrBlank() && binding.etPhone.text.isNullOrBlank()) {
                        binding.etPhone.setText(phone)
                    }
                }
            }
        }

        // Amount hint
        binding.tilAmount.helperText =
            getString(
                com.tenantpro.app.R.string.mpesa_full_balance_hint,
                remainingAmount.toDouble().toKes()
            )

        viewModel.loadManualInstructions(invoiceIds)

        viewLifecycleOwner.lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                viewModel.manualInstructions.collect { state ->
                    when (state) {
                        is Resource.Loading -> {
                            stkPaymentConfigured = false
                            binding.btnPay.isEnabled = false
                            binding.progressManualPayment.visible()
                            binding.tvManualStatus.gone()
                            binding.layoutManualDetails.gone()
                        }
                        is Resource.Success -> {
                            binding.progressManualPayment.gone()
                            val details = state.data
                            stkPaymentConfigured = details.stkAvailable
                            binding.btnPay.isEnabled = stkPaymentConfigured
                            if (!details.available) {
                                binding.layoutManualDetails.gone()
                                binding.tvManualStatus.text = details.message
                                    ?: "Manual payment details are not available. Contact your property manager in Chat."
                                binding.tvManualStatus.visible()
                            } else {
                                if (details.stkAvailable) {
                                    binding.tvManualStatus.gone()
                                } else {
                                    binding.tvManualStatus.text = details.stkMessage
                                        ?: "STK Push is unavailable. Use the manual payment details below."
                                    binding.tvManualStatus.visible()
                                }
                                showManualInstructions(details)
                            }
                        }
                        is Resource.Error -> {
                            stkPaymentConfigured = false
                            binding.btnPay.isEnabled = false
                            binding.progressManualPayment.gone()
                            binding.layoutManualDetails.gone()
                            binding.tvManualStatus.text =
                                "Could not verify the landlord's M-Pesa setup. Reconnect and reopen this page, or contact your property manager in Chat."
                            binding.tvManualStatus.visible()
                        }
                        null -> Unit
                    }
                }
            }
        }

        binding.btnPay.setOnClickListener {
            val phone = binding.etPhone.text?.toString()?.trim() ?: return@setOnClickListener
            val amountText = binding.etAmount.text?.toString()?.trim()
            val amount = amountText?.toDoubleOrNull()
            val normalizedPhone = phone.normalizeKenyanPhone()

            if (invoiceIds.isEmpty()) {
                showErrorSnackbar("The selected bill is unavailable. Return to Home and try again.")
                return@setOnClickListener
            }

            if (phone.isBlank()) {
                binding.tilPhone.error = getString(com.tenantpro.app.R.string.error_phone_required)
                return@setOnClickListener
            }
            if (normalizedPhone == null) {
                binding.tilPhone.error = "Enter a valid Kenyan M-Pesa number"
                return@setOnClickListener
            }
            if (remainingAmount <= 0f) {
                showErrorSnackbar("This invoice has no unpaid balance.")
                return@setOnClickListener
            }
            if (amount != null && (amount <= 0.0 || amount > remainingAmount.toDouble())) {
                binding.tilAmount.error = "Enter an amount up to ${remainingAmount.toDouble().toKes()}"
                return@setOnClickListener
            }
            binding.tilPhone.error = null
            binding.tilAmount.error = null

            val displayAmount = if (amount != null) amount.toKes() else remainingAmount.toDouble().toKes()
            MaterialAlertDialogBuilder(requireContext(), com.tenantpro.app.R.style.Theme_TenantPro_Dialog_Form)
                .setTitle("Confirm M-Pesa Payment")
                .setMessage(buildString {
                    append("Bills: $invoiceLabel\n")
                    if (invoiceBreakdown.isNotBlank()) append("$invoiceBreakdown\n")
                    append("\nSelected balance: ${remainingAmount.toDouble().toKes()}")
                    append("\nAmount to pay: $displayAmount")
                    append("\nM-Pesa number: $phone")
                    append("\n\nConfirm on your phone using your M-Pesa PIN.")
                })
                .setPositiveButton("Send prompt") { _, _ -> viewModel.pay(invoiceIds, normalizedPhone, amount) }
                .setNegativeButton("Cancel", null)
                .show()
        }

        viewLifecycleOwner.lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                viewModel.payState.collect { state ->
                    when (state) {
                        is Resource.Loading -> {
                            binding.progressBar.visible()
                            binding.btnPay.isEnabled = false
                        }
                        is Resource.Success -> {
                            binding.progressBar.gone()
                            binding.btnPay.isEnabled = stkPaymentConfigured
                            viewModel.reset()
                            // The status dialog (paymentPhase) now reports the real outcome.
                        }
                        is Resource.Error -> {
                            binding.progressBar.gone()
                            binding.btnPay.isEnabled = stkPaymentConfigured
                            showErrorSnackbar(state.message ?: "Payment failed", "Retry") {
                                binding.btnPay.performClick()
                            }
                            viewModel.reset()
                        }
                        null -> binding.progressBar.gone()
                    }
                }
            }
        }

        viewLifecycleOwner.lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                viewModel.paymentPhase.collect { phase -> renderPaymentPhase(phase) }
            }
        }
    }

    private var statusDialog: androidx.appcompat.app.AlertDialog? = null
    private var statusDialogBinding: DialogPaymentStatusBinding? = null

    private fun renderPaymentPhase(phase: PaymentViewModel.PaymentPhase?) {
        if (phase == null) {
            statusDialog?.dismiss()
            statusDialog = null
            statusDialogBinding = null
            return
        }

        val dialogBinding = statusDialogBinding
            ?: DialogPaymentStatusBinding.inflate(layoutInflater)
                .also { statusDialogBinding = it }

        if (statusDialog == null) {
            statusDialog = MaterialAlertDialogBuilder(requireContext(), R.style.Theme_TenantPro_Dialog_Form)
                .setView(dialogBinding.root)
                .setCancelable(true)
                .setOnCancelListener { viewModel.dismissPhase() }
                .create()
                .apply { setCanceledOnTouchOutside(false) }
            statusDialog?.show()
        }

        // The close (X) button is always available so a stuck, failed or cancelled
        // payment never traps the tenant in this dialog.
        dialogBinding.btnPaymentStatusClose.setOnClickListener {
            val wasProcessing = viewModel.paymentPhase.value is PaymentViewModel.PaymentPhase.Processing
            viewModel.dismissPhase()
            if (wasProcessing) showSuccessSnackbar(getString(R.string.mpesa_processing_close_hint))
        }

        fun showResult(iconRes: Int, tintRes: Int) {
            dialogBinding.progressPaymentStatus.gone()
            dialogBinding.ivPaymentStatusPhone.gone()
            dialogBinding.ivPaymentStatusIcon.setImageResource(iconRes)
            dialogBinding.ivPaymentStatusIcon.setColorFilter(requireContext().getColor(tintRes))
            dialogBinding.ivPaymentStatusIcon.visible()
        }

        fun primaryAction(label: String, popOnDismiss: Boolean) {
            dialogBinding.btnPaymentStatusPrimary.apply {
                text = label
                visible()
                setOnClickListener {
                    viewModel.dismissPhase()
                    if (popOnDismiss) findNavController().popBackStack()
                }
            }
        }

        dialogBinding.btnPaymentStatusSecondary.gone()
        dialogBinding.tvPaymentStatusReceipt.gone()

        when (phase) {
            is PaymentViewModel.PaymentPhase.Processing -> {
                dialogBinding.progressPaymentStatus.visible()
                dialogBinding.ivPaymentStatusPhone.visible()
                dialogBinding.ivPaymentStatusIcon.gone()
                dialogBinding.tvPaymentStatusTitle.text = getString(R.string.mpesa_processing_title)
                dialogBinding.tvPaymentStatusMessage.text = getString(R.string.mpesa_processing_message)
                dialogBinding.btnPaymentStatusPrimary.gone()
                dialogBinding.btnPaymentStatusSecondary.apply {
                    text = getString(R.string.mpesa_close_dialog)
                    visible()
                    setOnClickListener { dialogBinding.btnPaymentStatusClose.performClick() }
                }
            }
            is PaymentViewModel.PaymentPhase.Succeeded -> {
                showResult(R.drawable.ic_check_circle, R.color.mpesa_green)
                dialogBinding.tvPaymentStatusTitle.text = getString(R.string.mpesa_success_title)
                dialogBinding.tvPaymentStatusMessage.text =
                    "${phase.amount.toKes()} received. Your invoice balance has been updated."
                if (!phase.receipt.isNullOrBlank()) {
                    dialogBinding.tvPaymentStatusReceipt.text = "Receipt: ${phase.receipt}"
                    dialogBinding.tvPaymentStatusReceipt.visible()
                }
                primaryAction("Done", true)
            }
            is PaymentViewModel.PaymentPhase.Failed -> {
                showResult(R.drawable.ic_error_outline, R.color.error)
                dialogBinding.tvPaymentStatusTitle.text = getString(R.string.mpesa_failed_title)
                dialogBinding.tvPaymentStatusMessage.text = phase.message
                dialogBinding.btnPaymentStatusPrimary.apply {
                    text = getString(R.string.mpesa_try_again)
                    visible()
                    setOnClickListener {
                        viewModel.dismissPhase()
                        binding.btnPay.performClick()
                    }
                }
                dialogBinding.btnPaymentStatusSecondary.apply {
                    text = getString(R.string.mpesa_close_dialog)
                    visible()
                    setOnClickListener { viewModel.dismissPhase() }
                }
            }
            is PaymentViewModel.PaymentPhase.Unconfirmed -> {
                showResult(R.drawable.ic_check_circle, R.color.primary)
                dialogBinding.tvPaymentStatusTitle.text = getString(R.string.mpesa_unconfirmed_title)
                dialogBinding.tvPaymentStatusMessage.text = phase.message
                primaryAction("OK", true)
            }
        }
    }
    private fun showManualInstructions(details: ManualPaymentInstructions) {
        val isTill = details.paymentType.equals("TILL", ignoreCase = true)
        binding.tvManualBusinessName.text = details.businessName.orEmpty()
        if (details.businessName.isNullOrBlank()) binding.tvManualBusinessName.gone()
        else binding.tvManualBusinessName.visible()

        binding.tvManualNumber.text = if (isTill) {
            "Till number: ${details.businessNumber}"
        } else {
            "Paybill number: ${details.businessNumber}"
        }
        if (isTill) {
            binding.tvManualReference.gone()
        } else {
            binding.tvManualReference.text = "Account number: ${details.accountReference.orEmpty()}"
            binding.tvManualReference.visible()
        }

        binding.tvManualSteps.text = manualInstructionsText(details)
        binding.btnCopyManualInstructions.setOnClickListener {
            val amount = binding.etAmount.text?.toString()?.trim().orEmpty()
            val copiedText = buildString {
                append(manualInstructionsText(details))
                if (amount.isNotBlank()) append("\nAmount: KES $amount")
            }
            val clipboard = requireContext().getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager
            clipboard.setPrimaryClip(ClipData.newPlainText("M-Pesa payment instructions", copiedText))
            showSuccessSnackbar("Payment instructions copied")
        }
        binding.layoutManualDetails.visible()
    }

    private fun manualInstructionsText(details: ManualPaymentInstructions): String {
        val isTill = details.paymentType.equals("TILL", ignoreCase = true)
        return buildString {
            append("1. Open M-PESA and choose Lipa na M-PESA.\n")
            if (isTill) {
                append("2. Choose Buy Goods and Services.\n")
                append("3. Enter Till number ${details.businessNumber}.\n")
                append("4. Enter the amount shown above and your M-PESA PIN.\n")
                append("5. Confirm the business name before sending.")
            } else {
                append("2. Choose Pay Bill.\n")
                append("3. Enter Business number ${details.businessNumber}.\n")
                append("4. Enter Account number ${details.accountReference.orEmpty()}.\n")
                append("5. Enter the amount shown above and your M-PESA PIN.\n")
                append("6. Confirm the details before sending.")
            }
            details.note?.takeIf { it.isNotBlank() }?.let { append("\n\nNote: $it") }
        }
    }

    override fun onDestroyView() {
        super.onDestroyView()
        statusDialog?.dismiss()
        statusDialog = null
        statusDialogBinding = null
        _binding = null
    }
}
