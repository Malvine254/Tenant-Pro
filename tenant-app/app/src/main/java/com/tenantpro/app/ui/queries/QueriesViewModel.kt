package com.tenantpro.app.ui.queries

import android.content.Context
import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.tenantpro.app.data.repository.AuthRepository
import com.tenantpro.app.data.local.CacheKeys
import com.tenantpro.app.data.local.CachePolicy
import com.tenantpro.app.data.local.SafeResponseCache
import com.tenantpro.app.data.model.SupportMessageDto
import com.tenantpro.app.data.repository.TenantFeatureRepository
import com.tenantpro.app.utils.DataStoreManager
import com.tenantpro.app.utils.NetworkConnectivityObserver
import com.tenantpro.app.utils.Resource
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.firstOrNull
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import javax.inject.Inject

@HiltViewModel
class QueriesViewModel @Inject constructor(
    private val dataStoreManager: DataStoreManager,
    private val repository: TenantFeatureRepository,
    private val authRepository: AuthRepository,
    private val connectivity: NetworkConnectivityObserver,
    private val cache: SafeResponseCache,
    @ApplicationContext private val context: Context
) : ViewModel() {

    private val _managerOnline = MutableStateFlow(false)
    val managerOnline: StateFlow<Boolean> = _managerOnline.asStateFlow()
    private val _managerTyping = MutableStateFlow(false)
    val managerTyping: StateFlow<Boolean> = _managerTyping.asStateFlow()
    private val _aiTyping = MutableStateFlow(false)
    val aiTyping: StateFlow<Boolean> = _aiTyping.asStateFlow()
    fun heartbeat() { viewModelScope.launch {
        repository.supportHeartbeat()?.let {
            _managerOnline.value = it["adminOnline"] == true
            _managerTyping.value = it["adminTyping"] == true
            _aiTyping.value = it["aiTyping"] == true
        }
    } }
    fun setTyping(typing: Boolean) { viewModelScope.launch { repository.setSupportTyping(typing) } }

    private val _messages = MutableStateFlow<List<QueryChatMessage>>(emptyList())
    val messages: StateFlow<List<QueryChatMessage>> = _messages.asStateFlow()

    data class ChatThread(val id: String, val label: String, val topic: String)

    private val _threads = MutableStateFlow<List<ChatThread>>(emptyList())
    val threads: StateFlow<List<ChatThread>> = _threads.asStateFlow()

    private val _activeThreadId = MutableStateFlow<String?>(null)
    val activeThreadId: StateFlow<String?> = _activeThreadId.asStateFlow()

    private val _selectedTopic = MutableStateFlow("General")
    val selectedTopic: StateFlow<String> = _selectedTopic.asStateFlow()

    private val _propertyOptions = MutableStateFlow<List<ChatPropertyOption>>(emptyList())
    val propertyOptions: StateFlow<List<ChatPropertyOption>> = _propertyOptions.asStateFlow()

    private val _selectedPropertyId = MutableStateFlow<String?>(null)
    val selectedPropertyId: StateFlow<String?> = _selectedPropertyId.asStateFlow()

    val selectedProperty: StateFlow<ChatPropertyOption?> = combine(_propertyOptions, _selectedPropertyId) { options, propertyId ->
        options.firstOrNull { it.propertyId == propertyId }
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), null)

    val visibleMessages: StateFlow<List<QueryChatMessage>> = combine(_messages, _selectedPropertyId, _activeThreadId) { messages, propertyId, threadId ->
        when {
            propertyId.isNullOrBlank() -> emptyList()
            threadId.isNullOrBlank() -> messages.filter { it.propertyId == propertyId }
            else -> messages.filter { it.propertyId == propertyId && it.conversationId == threadId }
        }
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), emptyList())

    private val _sending = MutableStateFlow(false)
    val sending: StateFlow<Boolean> = _sending.asStateFlow()

    private val _events = MutableSharedFlow<String>()
    val events = _events.asSharedFlow()

    private var pollingJob: Job? = null
    private var pendingConversationId: String? = null

    val topics = listOf("General", "Billing", "Maintenance", "Lease", "Security", "Utilities")

    val userInitials: StateFlow<String> = dataStoreManager.userName
        .map { toInitials(it) }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), "U")

    val userProfileImage: StateFlow<String?> = dataStoreManager.profileImageUri
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), null)

    private fun toInitials(name: String?): String {
        if (name.isNullOrBlank()) return "U"
        val parts = name.trim().split(" ").filter { it.isNotBlank() }
        return if (parts.size >= 2)
            "${parts[0].first().uppercaseChar()}${parts[1].first().uppercaseChar()}"
        else
            parts[0].take(2).uppercase()
    }

    init {
        viewModelScope.launch {
            loadAvailableProperties()
        }

        viewModelScope.launch {
            loadMessages(showCached = true, emitErrors = true)
        }

        viewModelScope.launch {
            _selectedPropertyId.collect { propertyId ->
                loadThreads(propertyId)
            }
        }

        viewModelScope.launch {
            connectivity.isConnected.collect { connected ->
                if (connected) {
                    flushPendingQueue()
                }
            }
        }
    }

    fun selectTopic(topic: String) {
        _selectedTopic.value = topic.ifBlank { "General" }
    }

    fun selectProperty(propertyId: String?) {
        if (_selectedPropertyId.value != propertyId) {
            _activeThreadId.value = null
        }
        _selectedPropertyId.value = propertyId
    }

    fun selectThread(threadId: String?) {
        _activeThreadId.value = threadId
    }

    fun startNewConversation(topic: String, subject: String?) {
        val property = selectedProperty.value ?: run {
            viewModelScope.launch { _events.emit("Select one of your active properties first") }
            return
        }
        viewModelScope.launch {
            when (val result = repository.createSupportConversation(property.propertyId, topic, subject)) {
                is Resource.Success -> {
                    val thread = ChatThread(
                        id = result.data.id,
                        label = result.data.subject?.takeIf { it.isNotBlank() } ?: topic,
                        topic = result.data.topic.ifBlank { topic }
                    )
                    _threads.value = listOf(thread) + _threads.value.filter { it.id != thread.id }
                    _activeThreadId.value = thread.id
                    _events.emit("New conversation started. Send your first message.")
                }
                is Resource.Error -> _events.emit(result.message)
                Resource.Loading -> Unit
            }
        }
    }

    private suspend fun loadThreads(propertyId: String?) {
        if (propertyId.isNullOrBlank()) {
            _threads.value = emptyList()
            return
        }
        when (val result = repository.getSupportConversations(propertyId)) {
            is Resource.Success -> {
                val fetched = result.data
                    .filter { it.id.isNotBlank() }
                    .map { dto ->
                        ChatThread(
                            id = dto.id,
                            label = dto.subject?.takeIf { it.isNotBlank() } ?: dto.topic,
                            topic = dto.topic
                        )
                    }
                // Keep locally created threads the server page may not include yet.
                val local = _threads.value.filter { existing -> fetched.none { it.id == existing.id } }
                _threads.value = fetched + local
            }
            else -> Unit
        }
    }

    fun focusConversation(conversationId: String) {
        pendingConversationId = conversationId.takeIf { it.isNotBlank() }
        resolvePendingConversation()
    }

    fun startPolling() {
        if (pollingJob?.isActive == true) return

        pollingJob = viewModelScope.launch {
            while (isActive) {
                loadMessages(showCached = false, emitErrors = false)
                delay(POLLING_INTERVAL_MS)
            }
        }
    }

    fun stopPolling() {
        pollingJob?.cancel()
        pollingJob = null
    }

    private suspend fun loadMessages(showCached: Boolean, emitErrors: Boolean) {
        val cached = parseMessages(
            cache.read(CacheKeys.CHAT_HISTORY, CachePolicy.OFFLINE_MAX_AGE_MS)
                ?: dataStoreManager.queryChatHistoryJson.firstOrNull()
        )
        if (showCached && cached.isNotEmpty() && _messages.value != cached) {
            _messages.value = cached
            resolvePendingConversation()
        }

        when (val result = repository.getSupportMessages(forceRefresh = !showCached)) {
            is Resource.Success -> {
                val mapped = result.data.toChatMessages()
                val reconciled = reconcileServerMessages(mapped)
                if (_messages.value != reconciled) {
                    _messages.value = reconciled
                    persist(reconciled)
                }
                resolvePendingConversation()
            }
            is Resource.Error -> {
                if (emitErrors && cached.isEmpty()) _events.emit(result.message)
            }
            Resource.Loading -> Unit
        }
    }

    fun sendMessage(topic: String, text: String, attachmentUri: Uri? = null, attachmentName: String? = null) {
        val message = text.trim()
        val property = selectedProperty.value
        if (message.isBlank() && attachmentUri == null) {
            viewModelScope.launch { _events.emit("Message cannot be empty") }
            return
        }
        if (property == null) {
            viewModelScope.launch { _events.emit("Select one of your active properties before sending a message") }
            return
        }

        viewModelScope.launch {
            _sending.value = true
            val threadId = _activeThreadId.value
            val effectiveTopic = _threads.value.firstOrNull { it.id == threadId }?.topic ?: topic
            val clientMessageId = java.util.UUID.randomUUID().toString()
            val outbound = QueryChatMessage(
                id = clientMessageId,
                conversationId = threadId,
                propertyId = property.propertyId,
                propertyName = property.propertyName,
                topic = effectiveTopic,
                message = message.ifBlank { "Attachment shared" },
                isFromTenant = true,
                timestamp = System.currentTimeMillis(),
                status = if (attachmentUri == null) "Sending" else "Uploading",
                clientMessageId = clientMessageId,
                attachmentName = attachmentName,
                localAttachmentUri = attachmentUri?.toString()
            )
            appendOptimistic(outbound)

            // Upload file first to get a server-side path
            var serverUri: String? = null
            var serverName: String? = attachmentName
            if (attachmentUri != null) {
                when (val upload = repository.uploadSupportFile(attachmentUri, context)) {
                    is Resource.Success -> {
                        serverUri = upload.data.attachmentUri
                        serverName = upload.data.attachmentName
                    }
                    is Resource.Error -> {
                        val queued = outbound.copy(status = "Queued")
                        val durablyQueued = repository.queueSupportAttachment(
                            uri = attachmentUri,
                            context = context,
                            propertyId = property.propertyId,
                            topic = effectiveTopic,
                            text = message,
                            attachmentName = attachmentName,
                            clientMessageId = clientMessageId,
                            conversationId = threadId
                        )
                        // Only fall back to the screen-bound queue when the file couldn't be stored.
                        if (!durablyQueued) queueOfflineMessage(queued)
                        replaceOptimistic(queued)
                        _events.emit("Offline: queued message with attachment. Will resend automatically.")
                        _sending.value = false
                        return@launch
                    }
                    Resource.Loading -> Unit
                }
            }
            val readyToSend = outbound.copy(
                status = "Sending",
                attachmentUri = serverUri,
                attachmentName = serverName
            )
            replaceOptimistic(readyToSend)

            when (val result = repository.sendSupportMessage(property.propertyId, effectiveTopic, message, serverUri, serverName, clientMessageId, threadId)) {
                is Resource.Success -> {
                    val mapped = result.data.toChatMessages()
                    val reconciled = reconcileServerMessages(mapped)
                    _messages.value = reconciled
                    persist(reconciled)
                    removeQueuedMessage(clientMessageId)
                }
                is Resource.Error -> {
                    val queued = readyToSend.copy(status = "Queued")
                    queueOfflineMessage(queued)
                    replaceOptimistic(queued)
                    _events.emit("Offline: message queued. Will resend when internet returns.")
                }
                Resource.Loading -> Unit
            }

            _sending.value = false
        }
    }

    private suspend fun appendOptimistic(message: QueryChatMessage) {
        val updated = (_messages.value + message).sortedBy { it.timestamp }.takeLast(300)
        _messages.value = updated
        persist(updated)
    }

    private suspend fun replaceOptimistic(message: QueryChatMessage) {
        val updated = _messages.value.map {
            if (it.clientMessageId == message.clientMessageId) message else it
        }.takeLast(300)
        _messages.value = updated
        persist(updated)
    }

    private fun reconcileServerMessages(serverMessages: List<QueryChatMessage>): List<QueryChatMessage> {
        val serverClientIds = serverMessages.mapNotNull { it.clientMessageId }.toSet()
        val pending = _messages.value.filter {
            it.clientMessageId != null &&
                it.clientMessageId !in serverClientIds &&
                it.status.uppercase() in setOf("UPLOADING", "SENDING", "QUEUED")
        }
        return (serverMessages + pending)
            .distinctBy { it.clientMessageId ?: it.id }
            .sortedBy { it.timestamp }
            .takeLast(300)
    }

    private suspend fun persist(list: List<QueryChatMessage>) {
        cache.write(CacheKeys.CHAT_HISTORY, toJson(list))
    }

    private fun resolvePendingConversation() {
        val conversationId = pendingConversationId ?: return
        val propertyId = _messages.value
            .firstOrNull { it.conversationId == conversationId }
            ?.propertyId
            ?: return

        _selectedPropertyId.value = propertyId
        _activeThreadId.value = conversationId
        pendingConversationId = null
    }

    private suspend fun flushPendingQueue() {
        val queue = readPendingQueue().toMutableList()
        if (queue.isEmpty()) return

        var changed = false
        val iterator = queue.iterator()
        while (iterator.hasNext()) {
            val queued = iterator.next()
            var serverUri = queued.attachmentUri
            var serverName = queued.attachmentName

            if (serverUri.isNullOrBlank() && !queued.localAttachmentUri.isNullOrBlank()) {
                val localUri = Uri.parse(queued.localAttachmentUri)
                when (val upload = repository.uploadSupportFile(localUri, context)) {
                    is Resource.Success -> {
                        serverUri = upload.data.attachmentUri
                        serverName = upload.data.attachmentName
                    }
                    is Resource.Error -> continue
                    Resource.Loading -> continue
                }
            }

            when (repository.sendSupportMessage(
                propertyId = queued.propertyId,
                topic = queued.topic,
                text = queued.message,
                attachmentUri = serverUri,
                attachmentName = serverName,
                clientMessageId = queued.clientMessageId,
                conversationId = queued.conversationId
            )) {
                is Resource.Success -> {
                    iterator.remove()
                    changed = true
                }
                is Resource.Error, Resource.Loading -> continue
            }
        }

        if (changed) {
            cache.write(CacheKeys.PENDING_SUPPORT_QUEUE, toJson(queue))
            loadMessages(showCached = false, emitErrors = false)
        }
    }

    private suspend fun queueOfflineMessage(message: QueryChatMessage) {
        val existingQueue = readPendingQueue().toMutableList()
        existingQueue.removeAll { it.clientMessageId != null && it.clientMessageId == message.clientMessageId }
        existingQueue.add(message)
        cache.write(CacheKeys.PENDING_SUPPORT_QUEUE, toJson(existingQueue.takeLast(100)))
    }

    private suspend fun removeQueuedMessage(clientMessageId: String?) {
        if (clientMessageId.isNullOrBlank()) return
        val existingQueue = readPendingQueue().toMutableList()
        if (existingQueue.removeAll { it.clientMessageId == clientMessageId }) {
            cache.write(CacheKeys.PENDING_SUPPORT_QUEUE, toJson(existingQueue))
        }
    }

    private suspend fun readPendingQueue(): List<QueryChatMessage> = parseMessages(
        cache.read(CacheKeys.PENDING_SUPPORT_QUEUE, CachePolicy.OFFLINE_MAX_AGE_MS)
            ?: dataStoreManager.pendingSupportQueueJson.firstOrNull()
    )

    private fun parseMessages(json: String?): List<QueryChatMessage> {
        if (json.isNullOrBlank()) return emptyList()
        return try {
            val arr = JSONArray(json)
            buildList {
                for (index in 0 until arr.length()) {
                    val obj = arr.getJSONObject(index)
                    add(
                        QueryChatMessage(
                            id = obj.optString("id"),
                            conversationId = obj.optString("conversationId", "").ifBlank { null },
                            propertyId = obj.optString("propertyId", "").ifBlank { null },
                            propertyName = obj.optString("propertyName", "").ifBlank { null },
                            topic = obj.optString("topic", "General"),
                            message = obj.optString("message"),
                            isFromTenant = obj.optBoolean("isFromTenant", true),
                            timestamp = obj.optLong("timestamp", 0L),
                            status = obj.optString("status", "Sent"),
                            clientMessageId = obj.optString("clientMessageId", "").ifBlank { null },
                            attachmentUri = obj.optString("attachmentUri", "").ifBlank { null },
                            attachmentName = obj.optString("attachmentName", "").ifBlank { null },
                            localAttachmentUri = obj.optString("localAttachmentUri", "").ifBlank { null }
                        )
                    )
                }
            }
        } catch (_: Exception) {
            emptyList()
        }
    }

    private fun toJson(list: List<QueryChatMessage>): String {
        val arr = JSONArray()
        list.forEach { item ->
            arr.put(
                JSONObject().apply {
                    put("id", item.id)
                    item.conversationId?.let { put("conversationId", it) }
                    item.propertyId?.let { put("propertyId", it) }
                    item.propertyName?.let { put("propertyName", it) }
                    put("topic", item.topic)
                    put("message", item.message)
                    put("isFromTenant", item.isFromTenant)
                    put("timestamp", item.timestamp)
                    put("status", item.status)
                    item.clientMessageId?.let { put("clientMessageId", it) }
                    item.attachmentUri?.let { put("attachmentUri", it) }
                    item.attachmentName?.let { put("attachmentName", it) }
                    item.localAttachmentUri?.let { put("localAttachmentUri", it) }
                }
            )
        }
        return arr.toString()
    }

    private fun List<SupportMessageDto>.toChatMessages(): List<QueryChatMessage> = map {
        QueryChatMessage(
            id = it.clientMessageId ?: it.id,
            conversationId = it.conversationId,
            propertyId = it.propertyId,
            propertyName = it.propertyName,
            topic = it.topic,
            message = it.message,
            isFromTenant = it.isFromTenant,
            timestamp = it.timestamp,
            status = it.status,
            clientMessageId = it.clientMessageId,
            attachmentUri = it.attachmentUri,
            attachmentName = it.attachmentName,
            isAi = it.isAi
        )
    }

    private suspend fun loadAvailableProperties(forceRefresh: Boolean = false) {
        when (val profileResult = authRepository.getMyProfile(forceRefresh)) {
            is Resource.Success -> {
                val options = profileResult.data.tenantProfiles
                    .ifEmpty { listOfNotNull(profileResult.data.tenantProfile) }
                    .filter { it.isActive }
                    .mapNotNull { tenancy ->
                        val property = tenancy.unit?.property ?: return@mapNotNull null
                        ChatPropertyOption(
                            propertyId = property.id,
                            propertyName = property.name.ifBlank { "Property" },
                            unitLabel = tenancy.unit?.unitName?.ifBlank { "Unit" } ?: "Unit",
                            landlordName = property.landlord?.fullName?.ifBlank { "Landlord" } ?: "Landlord"
                        )
                    }
                    .distinctBy { it.propertyId }

                _propertyOptions.value = options
                if (_selectedPropertyId.value.isNullOrBlank()) {
                    _selectedPropertyId.value = options.firstOrNull()?.propertyId
                }
                if (profileResult.fromCache && !forceRefresh) {
                    loadAvailableProperties(forceRefresh = true)
                }
            }
            is Resource.Error -> if (_propertyOptions.value.isEmpty()) {
                _events.emit(profileResult.message)
            }
            Resource.Loading -> Unit
        }
    }

    override fun onCleared() {
        stopPolling()
        super.onCleared()
    }

    companion object {
        private const val POLLING_INTERVAL_MS = 3_000L
    }
}

data class ChatPropertyOption(
    val propertyId: String,
    val propertyName: String,
    val unitLabel: String,
    val landlordName: String
) {
    val displayLabel: String
        get() = "$landlordName · $propertyName - $unitLabel"
}
