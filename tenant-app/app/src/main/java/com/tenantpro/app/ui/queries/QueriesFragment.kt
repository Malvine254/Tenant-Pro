package com.tenantpro.app.ui.queries

import android.database.Cursor
import android.content.Intent
import android.net.Uri
import android.os.Bundle
import android.provider.OpenableColumns
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.view.inputmethod.EditorInfo
import android.widget.ArrayAdapter
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.widget.doAfterTextChanged
import androidx.fragment.app.Fragment
import androidx.fragment.app.viewModels
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import androidx.recyclerview.widget.LinearLayoutManager
import com.google.android.material.chip.Chip
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.textfield.MaterialAutoCompleteTextView
import com.tenantpro.app.databinding.DialogNewConversationBinding
import com.tenantpro.app.databinding.FragmentQueriesBinding
import com.tenantpro.app.R
import com.tenantpro.app.utils.gone
import com.tenantpro.app.utils.toast
import com.tenantpro.app.utils.visible
import dagger.hilt.android.AndroidEntryPoint
import kotlinx.coroutines.launch
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay

@AndroidEntryPoint
class QueriesFragment : Fragment() {

    private var _binding: FragmentQueriesBinding? = null
    private val binding get() = _binding!!
    private val viewModel: QueriesViewModel by viewModels()

    private val chatAdapter by lazy { QueryChatAdapter() }

    // Pending attachment selected by the user
    private var pendingAttachmentUri: Uri? = null
    private var pendingAttachmentName: String? = null
    private var typingJob: Job? = null
    private var heartbeatJob: Job? = null

    // File-picker launcher — must be registered before onStart
    private val pickFileLauncher =
        registerForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
            if (uri != null) onFilePicked(uri)
        }

    override fun onCreateView(
        inflater: LayoutInflater,
        container: ViewGroup?,
        savedInstanceState: Bundle?
    ): View {
        _binding = FragmentQueriesBinding.inflate(inflater, container, false)
        return binding.root
    }

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)

        setupChatList()
        setupLandlordDropdown()
        bindUi()
        arguments?.getString("conversationId")
            ?.takeIf { it.isNotBlank() }
            ?.let(viewModel::focusConversation)

        binding.btnAttachment.setOnClickListener {
            pickFileLauncher.launch(arrayOf("*/*"))
        }

        binding.btnImageAttachment.setOnClickListener {
            pickFileLauncher.launch(arrayOf("image/*"))
        }

        binding.btnClearAttachment.setOnClickListener {
            clearAttachment()
        }

        binding.btnSendMessage.setOnClickListener { submitMessage() }

        binding.btnNewChat.setOnClickListener { showNewChatDialog() }

        // TextInputLayout hints overlap typed text in this compact composer.
        // Keep the hint on the EditText and react to real text changes instead.
        binding.btnSendMessage.isEnabled = false
        binding.etQueryMessage.doAfterTextChanged { editable ->
            updateComposerActions()
            if (!editable.isNullOrBlank()) binding.tilQueryMessage.error = null
            typingJob?.cancel()
            typingJob = viewLifecycleOwner.lifecycleScope.launch {
                viewModel.setTyping(!editable.isNullOrBlank())
                if (!editable.isNullOrBlank()) { delay(2500); viewModel.setTyping(false) }
            }
        }

        binding.actQueryLandlord.setOnItemClickListener { _, _, position, _ ->
            val selected = viewModel.propertyOptions.value.getOrNull(position)
            viewModel.selectProperty(selected?.propertyId)
            binding.tilQueryLandlord.error = null
            updateComposerActions()
        }

        binding.etQueryMessage.setOnEditorActionListener { _, actionId, _ ->
            if (actionId == EditorInfo.IME_ACTION_SEND) {
                submitMessage()
                true
            } else false
        }
    }

    fun openConversation(conversationId: String) {
        if (conversationId.isNotBlank()) viewModel.focusConversation(conversationId)
    }

    private fun onFilePicked(uri: Uri) {
        runCatching {
            requireContext().contentResolver.takePersistableUriPermission(
                uri,
                Intent.FLAG_GRANT_READ_URI_PERMISSION
            )
        }
        pendingAttachmentUri = uri
        pendingAttachmentName = getFileName(uri)
        binding.tvAttachmentPreview.text = pendingAttachmentName
        binding.layoutAttachmentPreview.visible()
        updateComposerActions()
    }

    private fun getFileName(uri: Uri): String {
        var name = "attachment"
        val cursor: Cursor? = requireContext().contentResolver.query(uri, null, null, null, null)
        cursor?.use {
            val idx = it.getColumnIndex(OpenableColumns.DISPLAY_NAME)
            if (idx >= 0 && it.moveToFirst()) name = it.getString(idx)
        }
        return name
    }

    private fun clearAttachment() {
        pendingAttachmentUri = null
        pendingAttachmentName = null
        binding.layoutAttachmentPreview.gone()
        updateComposerActions()
    }

    private fun showNewChatDialog() {
        if (viewModel.selectedProperty.value == null) {
            toast(getString(R.string.query_property_required))
            return
        }
        val dialogBinding = DialogNewConversationBinding.inflate(layoutInflater)
        val topics = viewModel.topics
        dialogBinding.actNewChatTopic.setAdapter(
            ArrayAdapter(requireContext(), R.layout.item_topic_dropdown, topics)
        )
        dialogBinding.actNewChatTopic.setText(topics.first(), false)

        MaterialAlertDialogBuilder(requireContext())
            .setTitle(R.string.query_new_chat_title)
            .setView(dialogBinding.root)
            .setNegativeButton(android.R.string.cancel, null)
            .setPositiveButton(R.string.query_new_chat_start) { _, _ ->
                val topic = dialogBinding.actNewChatTopic.text?.toString()?.trim()
                    .orEmpty().ifBlank { "General" }
                val subject = dialogBinding.etNewChatSubject.text?.toString()?.trim()
                    .orEmpty().ifBlank { topic }
                viewModel.startNewConversation(topic, subject)
            }
            .show()
    }

    private fun renderThreads(threads: List<QueriesViewModel.ChatThread>, activeId: String?) {
        val group = binding.chipGroupThreads
        group.removeAllViews()
        group.addView(makeThreadChip(getString(R.string.query_thread_all), null, activeId == null))
        threads.forEach { thread ->
            group.addView(makeThreadChip(thread.label, thread.id, thread.id == activeId))
        }
    }

    private fun makeThreadChip(label: String, threadId: String?, checked: Boolean): Chip =
        Chip(requireContext()).apply {
            text = label
            isCheckable = true
            isChecked = checked
            isCheckedIconVisible = false
            chipBackgroundColor = requireContext().getColorStateList(R.color.chip_bg_selector)
            setTextColor(requireContext().getColorStateList(R.color.chip_text_selector))
            chipStrokeColor = requireContext().getColorStateList(R.color.chip_stroke_selector)
            chipStrokeWidth = resources.displayMetrics.density
            setOnClickListener { viewModel.selectThread(threadId) }
        }

    private fun submitMessage() {
        val message = binding.etQueryMessage.text?.toString()?.trim().orEmpty()

        if (viewModel.selectedProperty.value == null) {
            binding.tilQueryLandlord.error = "Select the landlord you want to contact"
            return
        }

        if (message.isBlank() && pendingAttachmentUri == null) {
            binding.tilQueryMessage.error = getString(com.tenantpro.app.R.string.query_message_required)
            return
        }
        binding.tilQueryMessage.error = null

        viewModel.sendMessage(
            topic = "General",
            text = message,
            attachmentUri = pendingAttachmentUri,
            attachmentName = pendingAttachmentName
        )
        binding.etQueryMessage.text?.clear()
        viewModel.setTyping(false)
        clearAttachment()
    }

    private fun setupChatList() {
        val manager = LinearLayoutManager(requireContext()).apply {
            stackFromEnd = true
        }
        binding.rvChats.layoutManager = manager
        binding.rvChats.adapter = chatAdapter
    }

    private fun setupLandlordDropdown() {
        val propertyAdapter = ArrayAdapter(
            requireContext(),
            R.layout.item_topic_dropdown,
            emptyList<String>()
        )
        binding.actQueryLandlord.setAdapter(propertyAdapter)
    }

    private fun updateComposerActions() {
        val hasContent = !binding.etQueryMessage.text.isNullOrBlank() || pendingAttachmentUri != null
        binding.btnSendMessage.isEnabled = hasContent && viewModel.sending.value.not() && viewModel.selectedProperty.value != null
    }

    // The AI assistant and a human property manager use separate signals so the tenant is never
    // told they are talking to a person when it is actually the assistant composing a reply.
    private fun updateTypingIndicator() {
        val aiTyping = viewModel.aiTyping.value
        val humanTyping = viewModel.managerTyping.value
        binding.tvManagerTypingIndicator.text = when {
            aiTyping -> "AI Assistant is typing…"
            humanTyping -> "Property Manager is typing…"
            else -> binding.tvManagerTypingIndicator.text
        }
        if (aiTyping || humanTyping) binding.tvManagerTypingIndicator.visible()
        else binding.tvManagerTypingIndicator.gone()
    }

    private fun bindUi() {
        viewLifecycleOwner.lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                launch {
                    viewModel.userInitials.collect { initials ->
                        chatAdapter.outgoingInitials = initials
                        chatAdapter.notifyItemRangeChanged(0, chatAdapter.itemCount)
                    }
                }
                launch {
                    viewModel.userProfileImage.collect { imageUrl ->
                        chatAdapter.outgoingProfileImage = imageUrl
                        chatAdapter.notifyItemRangeChanged(0, chatAdapter.itemCount)
                    }
                }
                launch {
                    viewModel.propertyOptions.collect { properties ->
                        val labels = properties.map { it.displayLabel }
                        val propertyAdapter = ArrayAdapter(
                            requireContext(),
                            R.layout.item_topic_dropdown,
                            labels
                        )
                        binding.actQueryLandlord.setAdapter(propertyAdapter)

                        if (properties.isEmpty()) {
                            binding.actQueryLandlord.setText("", false)
                            binding.tvChatTitle.text = getString(R.string.query_property_title_default)
                            binding.tvChatSubtitle.text = getString(R.string.query_property_access_hint)
                            binding.tvEmptyChats.text = getString(R.string.query_no_property_available)
                        }

                        updateComposerActions()
                    }
                }
                launch {
                    viewModel.selectedProperty.collect { property ->
                        binding.actQueryLandlord.setText(property?.displayLabel.orEmpty(), false)
                        binding.tvChatTitle.text = property?.landlordName ?: "Landlord chat"
                        binding.tvChatSubtitle.text = if (property == null) {
                            getString(R.string.query_property_access_hint)
                        } else {
                            "${property.propertyName} · ${property.unitLabel}"
                        }
                        binding.tvEmptyChats.text = if (property == null) {
                            getString(R.string.query_no_property_available)
                        } else {
                            getString(R.string.query_empty_for_property, property.propertyName)
                        }
                        if (property == null) binding.scrollThreads.gone() else binding.scrollThreads.visible()
                        updateComposerActions()
                    }
                }
                launch {
                    viewModel.threads.collect { threads ->
                        renderThreads(threads, viewModel.activeThreadId.value)
                    }
                }
                launch {
                    viewModel.activeThreadId.collect { activeId ->
                        renderThreads(viewModel.threads.value, activeId)
                        val property = viewModel.selectedProperty.value
                        binding.tvEmptyChats.text = when {
                            property == null -> getString(R.string.query_no_property_available)
                            activeId != null -> getString(R.string.query_thread_empty)
                            else -> getString(R.string.query_empty_for_property, property.propertyName)
                        }
                    }
                }
                launch {
                    viewModel.managerOnline.collect { online ->
                        binding.tvManagerPresence.text = if (online) "Online" else "Offline"
                        binding.tvManagerPresence.setTextColor(requireContext().getColor(if (online) R.color.success else R.color.on_surface_variant))
                        binding.viewManagerPresence.alpha = if (online) 1f else .35f
                    }
                }
                launch {
                    viewModel.managerTyping.collect { typing ->
                        updateTypingIndicator()
                        if (typing) {
                            binding.tvManagerPresence.text = if (viewModel.managerOnline.value) "Online" else "Offline"
                        } else {
                            val online = viewModel.managerOnline.value
                            binding.tvManagerPresence.text = if (online) "Online" else "Offline"
                            binding.tvManagerPresence.setTextColor(requireContext().getColor(if (online) R.color.success else R.color.on_surface_variant))
                        }
                    }
                }
                launch {
                    viewModel.aiTyping.collect { updateTypingIndicator() }
                }
                launch {
                    viewModel.visibleMessages.collect { messages ->
                        chatAdapter.submitList(messages)
                        if (messages.isEmpty()) {
                            if (viewModel.activeThreadId.value != null) {
                                binding.tvEmptyChats.text = getString(R.string.query_thread_empty)
                            }
                            binding.tvEmptyChats.visible()
                            binding.rvChats.gone()
                        } else {
                            binding.tvEmptyChats.gone()
                            binding.rvChats.visible()
                            binding.rvChats.post {
                                binding.rvChats.scrollToPosition(messages.lastIndex)
                            }
                        }
                    }
                }
                launch {
                    viewModel.sending.collect { sending ->
                        updateComposerActions()
                        binding.btnAttachment.isEnabled = !sending
                        binding.btnImageAttachment.isEnabled = !sending
                    }
                }
                launch {
                    viewModel.events.collect { msg ->
                        toast(msg)
                    }
                }
            }
        }
    }

    override fun onStart() {
        super.onStart()
        viewModel.startPolling()
        heartbeatJob = viewLifecycleOwner.lifecycleScope.launch {
            // Presence and typing share this lightweight state request. Two
            // seconds is fast enough to observe the four-second typing lease.
            while (true) { viewModel.heartbeat(); delay(1_000) }
        }
    }

    override fun onStop() {
        viewModel.stopPolling()
        heartbeatJob?.cancel()
        viewModel.setTyping(false)
        super.onStop()
    }

    override fun onDestroyView() {
        super.onDestroyView()
        _binding = null
    }
}
