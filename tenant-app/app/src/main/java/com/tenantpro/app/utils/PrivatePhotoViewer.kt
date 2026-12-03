package com.tenantpro.app.utils

import android.graphics.BitmapFactory
import android.widget.ImageView
import androidx.fragment.app.Fragment
import androidx.lifecycle.lifecycleScope
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.tenantpro.app.data.model.PrivatePhoto
import com.tenantpro.app.data.repository.TenantFeatureRepository
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

fun Fragment.showPrivatePhotos(
    repository: TenantFeatureRepository,
    itemId: String,
    photos: List<PrivatePhoto>,
    inspection: Boolean
) {
    if (photos.isEmpty()) {
        showErrorSnackbar("No photos have been added.")
        return
    }
    val labels = photos.indices.map { "Photo ${it + 1}" }.toTypedArray()
    MaterialAlertDialogBuilder(requireContext())
        .setTitle("Photos")
        .setItems(labels) { _, index ->
            viewLifecycleOwner.lifecycleScope.launch {
                when (val result = repository.getPrivatePhoto(itemId, photos[index].id, inspection)) {
                    is Resource.Success -> {
                        val bitmap = withContext(Dispatchers.Default) {
                            val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
                            BitmapFactory.decodeByteArray(result.data, 0, result.data.size, bounds)
                            val options = BitmapFactory.Options()
                            while (bounds.outWidth / options.inSampleSize > 1600 ||
                                bounds.outHeight / options.inSampleSize > 1600
                            ) options.inSampleSize *= 2
                            BitmapFactory.decodeByteArray(result.data, 0, result.data.size, options)
                        }
                        if (bitmap == null) {
                            showErrorSnackbar("Could not display this photo.")
                        } else {
                            val image = ImageView(requireContext()).apply {
                                adjustViewBounds = true
                                setImageBitmap(bitmap)
                            }
                            MaterialAlertDialogBuilder(requireContext())
                                .setTitle(labels[index]).setView(image).setPositiveButton("Close", null).show()
                        }
                    }
                    is Resource.Error -> showErrorSnackbar(result.message)
                    Resource.Loading -> Unit
                }
            }
        }
        .setNegativeButton("Close", null)
        .show()
}
