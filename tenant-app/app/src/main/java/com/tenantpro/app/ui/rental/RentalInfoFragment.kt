package com.tenantpro.app.ui.rental

import android.os.Bundle
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.EditText
import androidx.fragment.app.Fragment
import androidx.fragment.app.viewModels
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import androidx.navigation.fragment.findNavController
import com.bumptech.glide.Glide
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.button.MaterialButton
import com.google.android.material.textview.MaterialTextView
import com.tenantpro.app.R
import com.tenantpro.app.databinding.FragmentRentalInfoBinding
import com.tenantpro.app.utils.PdfDownloadHelper
import com.tenantpro.app.utils.showErrorSnackbar
import com.tenantpro.app.utils.showSuccessSnackbar
import com.tenantpro.app.utils.toAbsoluteAssetUrl
import com.tenantpro.app.utils.toDisplayDate
import com.tenantpro.app.utils.showPrivatePhotos
import com.tenantpro.app.utils.Resource
import com.tenantpro.app.data.model.InspectionItem
import com.tenantpro.app.data.repository.TenantFeatureRepository
import dagger.hilt.android.AndroidEntryPoint
import javax.inject.Inject
import kotlinx.coroutines.launch

@AndroidEntryPoint
class RentalInfoFragment : Fragment() {

    companion object {
        private const val FALLBACK_APARTMENT_IMAGE =
            "https://images.unsplash.com/photo-1522708323590-d24dbb6b0267?auto=format&fit=crop&w=1200&q=80"
    }

    private var _binding: FragmentRentalInfoBinding? = null
    private val binding get() = _binding!!
    private val viewModel: RentalInfoViewModel by viewModels()

    @Inject
    lateinit var pdfDownloadHelper: PdfDownloadHelper
    @Inject lateinit var tenantFeatures: TenantFeatureRepository

    override fun onCreateView(
        inflater: LayoutInflater,
        container: ViewGroup?,
        savedInstanceState: Bundle?
    ): View {
        _binding = FragmentRentalInfoBinding.inflate(inflater, container, false)
        return binding.root
    }

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)

        val invitationCode = arguments?.getString("invitationCode")?.trim().orEmpty()
        if (invitationCode.isNotBlank() && savedInstanceState == null) {
            viewModel.acceptInvitation(invitationCode)
        }
        binding.cardRentalHelp.setOnClickListener {
            findNavController().navigate(R.id.queriesFragment)
        }
        binding.btnInspections.setOnClickListener { loadInspections() }

        viewLifecycleOwner.lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                launch {
                    viewModel.uiState.collect { state ->
                        val firstLoad = state.loading && state.units.isEmpty()
                        binding.progressRental.visibility = if (firstLoad) View.VISIBLE else View.GONE
                        if (firstLoad) {
                            binding.llRentalEmpty.visibility = View.GONE
                        } else {
                            bindUnits(state.units)
                        }
                    }
                }
                launch {
                    viewModel.events.collect { msg ->
                        if (msg.contains("success", ignoreCase = true) ||
                            msg.contains("accepted", ignoreCase = true)
                        ) {
                            showSuccessSnackbar(msg)
                        } else {
                            showErrorSnackbar(msg)
                        }
                    }
                }
            }
        }
    }

    private fun loadInspections() {
        binding.btnInspections.isEnabled = false
        viewLifecycleOwner.lifecycleScope.launch {
            when (val result = tenantFeatures.getInspections()) {
                is Resource.Success -> {
                    if (result.data.isEmpty()) {
                        MaterialAlertDialogBuilder(requireContext()).setTitle("Inspection records")
                            .setMessage("No inspection records have been shared with you.")
                            .setPositiveButton("Close", null).show()
                    } else {
                        val labels = result.data.map {
                            "${it.typeLabel} · ${it.propertyName.orEmpty()} · Unit ${it.unitNumber.orEmpty()} · ${it.date.toDisplayDate()}"
                        }.toTypedArray()
                        MaterialAlertDialogBuilder(requireContext()).setTitle("Inspection records")
                            .setItems(labels) { _, index -> showInspection(result.data[index]) }
                            .setNegativeButton("Close", null).show()
                    }
                }
                is Resource.Error -> showErrorSnackbar(result.message, "Retry") { loadInspections() }
                Resource.Loading -> Unit
            }
            binding.btnInspections.isEnabled = true
        }
    }

    private fun showInspection(item: InspectionItem) {
        val details = buildString {
            appendLine("${item.propertyName.orEmpty()} · Unit ${item.unitNumber.orEmpty()}")
            appendLine("Date: ${item.date.toDisplayDate()}")
            appendLine("Inspector: ${item.inspectorName ?: "Not recorded"}")
            appendLine("Water: ${item.water ?: "Not recorded"}")
            appendLine("Electricity: ${item.electricity ?: "Not recorded"}")
            appendLine()
            item.checklist.orEmpty().forEach { entry ->
                appendLine("${entry.category.orEmpty()} · ${entry.itemName.orEmpty()}: ${entry.condition.orEmpty()}")
                if (!entry.notes.isNullOrBlank()) appendLine(entry.notes)
            }
            if (!item.notes.isNullOrBlank()) appendLine("\nNotes: ${item.notes}")
            appendLine("\nYour response: ${item.response ?: "Awaiting response"}")
            if (!item.responseNote.isNullOrBlank()) appendLine(item.responseNote)
        }
        val dialog = MaterialAlertDialogBuilder(requireContext()).setTitle(item.typeLabel).setMessage(details)
        if (item.response == null) {
            dialog.setPositiveButton("Accept") { _, _ ->
                MaterialAlertDialogBuilder(requireContext())
                    .setTitle("Accept inspection?")
                    .setMessage("Confirm that you agree with this condition record. Your response cannot be changed here.")
                    .setPositiveButton("Accept") { _, _ -> respondToInspection(item.id, "ACCEPTED", null) }
                    .setNegativeButton("Cancel", null).show()
            }
            dialog.setNeutralButton("Dispute") { _, _ -> showDispute(item) }
        } else {
            dialog.setPositiveButton("Close", null)
        }
        if (item.photos.isNotEmpty()) {
            dialog.setNegativeButton("View photos") { _, _ ->
                showPrivatePhotos(tenantFeatures, item.id, item.photos, inspection = true)
            }
        } else {
            dialog.setNegativeButton("Close", null)
        }
        dialog.show()
    }

    private fun showDispute(item: InspectionItem) {
        val note = EditText(requireContext()).apply {
            hint = "Describe what you disagree with"
            minLines = 3
            maxLines = 6
        }
        val dialog = MaterialAlertDialogBuilder(requireContext())
            .setTitle("Dispute inspection").setView(note)
            .setPositiveButton("Submit dispute", null).setNegativeButton("Cancel", null).create()
        dialog.setOnShowListener {
            dialog.getButton(androidx.appcompat.app.AlertDialog.BUTTON_POSITIVE).setOnClickListener {
                val value = note.text.toString().trim()
                if (value.isBlank()) {
                    note.error = "Please explain the dispute"
                } else {
                    dialog.dismiss()
                    respondToInspection(item.id, "DISPUTED", value)
                }
            }
        }
        dialog.show()
    }

    private fun respondToInspection(id: String, response: String, note: String?) {
        viewLifecycleOwner.lifecycleScope.launch {
            when (val result = tenantFeatures.respondToInspection(id, response, note)) {
                is Resource.Success -> {
                    showSuccessSnackbar("Inspection response recorded")
                    showInspection(result.data)
                }
                is Resource.Error -> showErrorSnackbar(result.message)
                Resource.Loading -> Unit
            }
        }
    }

    private fun bindUnits(units: List<RentalUnitItem>) {
        binding.llRentalUnits.removeAllViews()

        if (units.isEmpty()) {
            binding.llRentalEmpty.visibility = View.VISIBLE
            return
        }

        binding.llRentalEmpty.visibility = View.GONE
        units.groupBy { it.propertyName }.forEach { (propertyName, propertyUnits) ->
            val group = layoutInflater.inflate(
                R.layout.item_rental_property_group,
                binding.llRentalUnits,
                false
            )
            group.findViewById<MaterialTextView>(R.id.tvRentalPropertyName).text = propertyName
            group.findViewById<MaterialTextView>(R.id.tvRentalPropertyMeta).text =
                propertyUnits.firstOrNull()?.address?.takeIf { value ->
                    value.isNotBlank() && value.any { it.isLetterOrDigit() }
                } ?: "Address not set"
            group.findViewById<MaterialTextView>(R.id.tvRentalPropertyCount).text =
                "${propertyUnits.size} unit${if (propertyUnits.size == 1) "" else "s"}"

            val apartmentImageView = group.findViewById<ImageView>(R.id.ivRentalPropertyImage)
            val apartmentImage = propertyUnits
                .firstOrNull { !it.apartmentImageUrl.isNullOrBlank() }
                ?.apartmentImageUrl
                ?.toAbsoluteAssetUrl()
                ?: FALLBACK_APARTMENT_IMAGE
            Glide.with(this)
                .load(apartmentImage)
                .centerCrop()
                .into(apartmentImageView)

            val unitContainer = group.findViewById<LinearLayout>(R.id.llRentalPropertyUnits)
            propertyUnits.forEach { item ->
                val card = layoutInflater.inflate(
                    R.layout.item_rental_unit,
                    unitContainer,
                    false
                )
                bindUnitCard(card, item)
                unitContainer.addView(card)
            }

            group.findViewById<View>(R.id.btnPropertyLeaseAgreement)?.setOnClickListener {
                val safePropertyName = propertyName.replace(Regex("[^A-Za-z0-9]"), "_")
                viewLifecycleOwner.lifecycleScope.launch {
                    pdfDownloadHelper.downloadAndOpenPdf(
                        activity = requireActivity(),
                        endpointPath = "users/me/lease-pdf",
                        fileName = "Lease-Agreement-${safePropertyName}.pdf"
                    )
                }
            }

            binding.llRentalUnits.addView(group)
        }
    }

    private fun bindUnitCard(card: View, item: RentalUnitItem) {
        val unitImage = item.apartmentImageUrl?.toAbsoluteAssetUrl() ?: FALLBACK_APARTMENT_IMAGE
        Glide.with(this)
            .load(unitImage)
            .centerCrop()
            .into(card.findViewById(R.id.ivUnitPhoto))

        card.findViewById<MaterialTextView>(R.id.tvUnitPropertyName).text = item.propertyName
        card.findViewById<MaterialTextView>(R.id.tvUnitNumber).text = "Unit ${item.unitNumber}"
        card.findViewById<MaterialTextView>(R.id.tvUnitBedrooms).text = when (item.bedrooms) {
            null -> "Bedrooms not specified"
            0 -> "Studio"
            1 -> "1 bedroom"
            else -> "${item.bedrooms} bedrooms"
        }
        card.findViewById<MaterialTextView>(R.id.tvUnitFloor).text = item.floor ?: "-"
        card.findViewById<MaterialTextView>(R.id.tvUnitRent).text = item.rentAmountText ?: "-"
        card.findViewById<MaterialTextView>(R.id.tvUnitMoveIn).text = item.moveInDate
        card.findViewById<MaterialTextView>(R.id.tvUnitAddress).text = item.address

        val roomsButton = card.findViewById<MaterialButton>(R.id.btnUnitRooms)
        val galleryEmpty = card.findViewById<TextView>(R.id.tvUnitGalleryEmpty)
        val hasInteriorPhotos = item.interiorGallery.isNotEmpty()
        roomsButton.text = if (hasInteriorPhotos) {
            "View rooms & spaces (${item.interiorGallery.size})"
        } else {
            "Rooms & spaces"
        }
        roomsButton.visibility = if (hasInteriorPhotos) View.VISIBLE else View.GONE
        galleryEmpty.visibility = if (hasInteriorPhotos) View.GONE else View.VISIBLE
        roomsButton.setOnClickListener { showUnitGallery(item) }
    }

    private fun showUnitGallery(item: RentalUnitItem) {
        val content = layoutInflater.inflate(R.layout.dialog_rental_unit_gallery, null)
        content.findViewById<TextView>(R.id.tvUnitGalleryDialogTitle).text =
            "Unit ${item.unitNumber} rooms & spaces"
        val galleryContainer = content.findViewById<LinearLayout>(R.id.llUnitGalleryDialogPhotos)
        val areaTotals = item.interiorGallery.groupingBy { it.area }.eachCount()
        val areaPositions = mutableMapOf<String, Int>()
        item.interiorGallery.forEach { photo ->
            val position = (areaPositions[photo.area] ?: 0) + 1
            areaPositions[photo.area] = position
            val displayLabel = if ((areaTotals[photo.area] ?: 0) > 1 && photo.area != "unit") {
                "${photo.label} $position"
            } else {
                photo.label
            }
            val photoView = layoutInflater.inflate(
                R.layout.item_rental_interior_photo,
                galleryContainer,
                false
            )
            val imageView = photoView.findViewById<ImageView>(R.id.ivInteriorPhoto)
            imageView.contentDescription = "$displayLabel in Unit ${item.unitNumber}"
            photoView.findViewById<TextView>(R.id.tvInteriorLabel).text = displayLabel
            Glide.with(this)
                .load(photo.url.toAbsoluteAssetUrl())
                .centerCrop()
                .into(imageView)
            photoView.setOnClickListener { showInteriorPhoto(item, displayLabel, photo.url) }
            galleryContainer.addView(photoView)
        }

        MaterialAlertDialogBuilder(requireContext())
            .setView(content)
            .setNegativeButton("Close", null)
            .show()
    }

    private fun showInteriorPhoto(item: RentalUnitItem, label: String, url: String) {
        val content = layoutInflater.inflate(R.layout.dialog_rental_interior_photo, null)
        val imageView = content.findViewById<ImageView>(R.id.ivInteriorPreview)
        imageView.contentDescription = "$label in Unit ${item.unitNumber}"
        content.findViewById<TextView>(R.id.tvInteriorPreviewLabel).text =
            "$label · Unit ${item.unitNumber}"
        Glide.with(this)
            .load(url.toAbsoluteAssetUrl())
            .fitCenter()
            .into(imageView)

        MaterialAlertDialogBuilder(requireContext())
            .setView(content)
            .setPositiveButton("Close", null)
            .show()
    }

    override fun onResume() {
        super.onResume()
        viewModel.refreshRentalInfo()
    }

    override fun onDestroyView() {
        super.onDestroyView()
        _binding = null
    }
}
