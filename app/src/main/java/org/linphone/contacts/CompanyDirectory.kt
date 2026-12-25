/*
 * This file is part of MyPhone, which is based on linphone-android
 * (see https://www.linphone.org).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */
package org.linphone.contacts

import androidx.annotation.WorkerThread
import java.io.File
import java.net.HttpURLConnection
import java.net.URL
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.launch
import org.json.JSONObject
import org.linphone.BuildConfig
import org.linphone.LinphoneApplication.Companion.coreContext
import org.linphone.core.Account
import org.linphone.core.Core
import org.linphone.core.CoreListenerStub
import org.linphone.core.Factory
import org.linphone.core.Friend
import org.linphone.core.FriendList
import org.linphone.core.GlobalState
import org.linphone.core.RegistrationState
import org.linphone.core.SubscribePolicy
import org.linphone.core.tools.Log

/**
 * Downloads the company directory from the PBX (see freepbx/module/myphone/web/directory.php) and stores it in a
 * dedicated friend list. That list is persisted by the SDK, so the last known directory is available offline.
 *
 * Company (Otel, Casino...) is stored in friend's organization & department in friend's job title.
 * Pictures are stored in app's private files.
 */
class CompanyDirectory {
    companion object {
        private const val TAG = "[Company Directory]"

        const val FRIEND_LIST_NAME = "Company directory"

        private const val REF_KEY_PREFIX = "company-directory-"
        private const val MIN_DELAY_BETWEEN_SYNCS_MS = 15 * 60 * 1000L
        private const val TIMEOUT_MS = 10000
        private const val MAX_PHOTO_SIZE = 2 * 1024 * 1024
        private const val EMAIL_PROPERTY = "X-MYPHONE-EMAIL"
        const val MOBILE_LABEL = "cell"

        @WorkerThread
        fun isFromDirectory(friend: Friend): Boolean {
            return friend.friendList?.displayName == FRIEND_LIST_NAME
        }

        @WorkerThread
        fun getEmail(friend: Friend): String {
            return friend.vcard?.getExtendedPropertiesValuesByName(EMAIL_PROPERTY)?.firstOrNull().orEmpty()
        }

        @WorkerThread
        fun findByExtension(core: Core, extension: String?): Friend? {
            if (extension.isNullOrEmpty()) return null
            return core.getFriendListByName(FRIEND_LIST_NAME)?.findFriendByRefKey("$REF_KEY_PREFIX$extension")
        }
    }

    private data class Entry(
        val extension: String,
        val name: String,
        val company: String,
        val department: String,
        val mobile: String,
        val email: String,
        val photo: String // Changes with the picture, empty if there isn't any
    )

    private val scope = CoroutineScope(Dispatchers.IO + SupervisorJob())

    private var lastSyncTimestamp = 0L

    private val coreListener = object : CoreListenerStub() {
        @WorkerThread
        override fun onAccountRegistrationStateChanged(
            core: Core,
            account: Account,
            state: RegistrationState?,
            message: String
        ) {
            if (state == RegistrationState.Ok && account == core.defaultAccount) {
                if (System.currentTimeMillis() - lastSyncTimestamp > MIN_DELAY_BETWEEN_SYNCS_MS) {
                    synchronize()
                }
            }
        }

        @WorkerThread
        override fun onDefaultAccountChanged(core: Core, account: Account?) {
            // Upon first login, account becomes the default one after it has been registered
            lastSyncTimestamp = 0L
            if (account?.state == RegistrationState.Ok) synchronize()
        }

        @WorkerThread
        override fun onAccountRemoved(core: Core, account: Account) {
            if (core.globalState == GlobalState.On && core.accountList.isEmpty()) {
                Log.i("$TAG Last account was removed, clearing directory")
                lastSyncTimestamp = 0L
                core.getFriendListByName(FRIEND_LIST_NAME)?.let { core.removeFriendList(it) }
                photosFolder().deleteRecursively()
                coreContext.contactsManager.notifyContactsListChanged()
            }
        }
    }

    @WorkerThread
    fun onCoreStarted(core: Core) {
        core.addListener(coreListener)
    }

    @WorkerThread
    fun onCoreStopped(core: Core) {
        core.removeListener(coreListener)
    }

    /** [onCompleted] is always called, on the Core thread. */
    @WorkerThread
    fun synchronize(onCompleted: (success: Boolean) -> Unit = {}) {
        val account = coreContext.core.defaultAccount
        val domain = account?.params?.domain
        val extension = account?.params?.identityAddress?.username
        val password = account?.findAuthInfo()?.password
        if (domain.isNullOrEmpty() || extension.isNullOrEmpty() || password.isNullOrEmpty()) {
            Log.w("$TAG No account with a password available, can't synchronize")
            onCompleted(false)
            return
        }

        lastSyncTimestamp = System.currentTimeMillis()
        val url = BuildConfig.DIRECTORY_URL.ifEmpty { "http://$domain/myphone/directory.php" }
        Log.i("$TAG Synchronizing from [$url]")
        scope.launch {
            val entries = try {
                download(url, extension, password)
            } catch (e: Exception) {
                Log.e("$TAG Failed to download directory: $e")
                null
            }

            coreContext.postOnCoreThread { core ->
                if (entries == null || !isStillUsing(core, extension, domain)) {
                    lastSyncTimestamp = 0L // Try again upon next registration refresh
                    onCompleted(false)
                } else {
                    val others = entries.filter { it.extension != extension }
                    store(core, others, domain)
                    scope.launch { downloadPhotos(url, extension, password, others, domain) }
                    entries.find { it.extension == extension }?.let { updateOwnName(core, it.name) }
                    onCompleted(true)
                }
            }
        }
    }

    @WorkerThread
    private fun isStillUsing(core: Core, extension: String, domain: String): Boolean {
        val params = core.defaultAccount?.params
        return core.globalState == GlobalState.On && params?.identityAddress?.username == extension && params.domain == domain
    }

    private fun photosFolder() = File(coreContext.context.filesDir, "directory-photos")

    /** Null when that person doesn't have a picture. */
    private fun photoFile(entry: Entry): File? {
        val valid = entry.photo.matches(Regex("[0-9a-f]{1,64}")) && entry.extension.matches(Regex("[0-9]{1,20}"))
        return if (valid) File(photosFolder(), "${entry.extension}-${entry.photo}.jpg") else null
    }

    /** Contacts are already displayed at that time, pictures are added once all of them are there. */
    private fun downloadPhotos(directoryUrl: String, extension: String, password: String, entries: List<Entry>, domain: String) {
        val wanted = entries.mapNotNull { entry -> photoFile(entry)?.let { entry.extension to it } }.toMap()
        val url = directoryUrl.replaceAfterLast('/', "photo.php")
        var downloaded = 0
        var failures = 0
        photosFolder().mkdirs()
        for ((number, file) in wanted) {
            if (file.exists()) continue
            try {
                val picture = request("$url?number=$number", extension, password) { "photo:$extension:$it:$number" }
                val temporary = File(file.path + ".tmp")
                temporary.writeBytes(picture)
                if (temporary.renameTo(file)) downloaded++
            } catch (e: Exception) {
                Log.w("$TAG Failed to download picture of [$number]: $e")
                if (++failures >= 3) break // PBX can't be reached any more, next synchronization will go on
            }
        }
        Log.i("$TAG [$downloaded] new pictures have been downloaded")
        if (downloaded > 0) {
            coreContext.postOnCoreThread { core ->
                if (isStillUsing(core, extension, domain)) {
                    store(core, entries, domain)
                    val used = wanted.values.map { it.name }.toSet()
                    photosFolder().listFiles()?.filter { it.name !in used }?.forEach { it.delete() }
                }
            }
        }
    }

    private fun download(url: String, extension: String, password: String): List<Entry> {
        val body = String(request(url, extension, password) { "$extension:$it" })
        val contacts = JSONObject(body).getJSONArray("contacts")
        return (0 until contacts.length()).map {
            val contact = contacts.getJSONObject(it)
            Entry(
                contact.getString("extension"),
                contact.getString("name"),
                contact.optString("company"),
                contact.optString("department"),
                contact.optString("mobile"),
                contact.optString("email"),
                contact.optString("photo")
            )
        }
    }

    /** [message] gives what has to be signed from the current time. */
    private fun request(url: String, extension: String, password: String, message: (String) -> String): ByteArray {
        val time = (System.currentTimeMillis() / 1000).toString()
        val mac = Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(password.toByteArray(), "HmacSHA256"))
        val signature = mac.doFinal(message(time).toByteArray())
            .joinToString("") { "%02x".format(java.util.Locale.ROOT, it) }

        val connection = URL(url).openConnection() as HttpURLConnection
        try {
            connection.connectTimeout = TIMEOUT_MS
            connection.readTimeout = TIMEOUT_MS
            connection.instanceFollowRedirects = false
            connection.setRequestProperty("X-MyPhone-Extension", extension)
            connection.setRequestProperty("X-MyPhone-Time", time)
            connection.setRequestProperty("X-MyPhone-Signature", signature)

            val status = connection.responseCode
            if (status != HttpURLConnection.HTTP_OK) {
                throw IllegalStateException("Server answered with HTTP status $status")
            }

            if (connection.contentType == "image/jpeg" && connection.contentLength > MAX_PHOTO_SIZE) {
                throw IllegalStateException("Picture is too large")
            }
            return connection.inputStream.use { it.readBytes() }
        } finally {
            connection.disconnect()
        }
    }

    /** Shows user's own name instead of the extension, unless a name was already set. */
    @WorkerThread
    private fun updateOwnName(core: Core, name: String) {
        val account = core.defaultAccount ?: return
        val identity = account.params.identityAddress ?: return
        if (name.isEmpty() || !identity.displayName.isNullOrEmpty()) return

        val params = account.params.clone()
        val newIdentity = identity.clone()
        newIdentity.displayName = name
        params.identityAddress = newIdentity
        account.params = params
        Log.i("$TAG Account's display name has been set from directory")
    }

    @WorkerThread
    private fun store(core: Core, entries: List<Entry>, domain: String) {
        val friends = entries.mapNotNull { entry ->
            val address = Factory.instance().createAddress("sip:${entry.extension}@$domain")
            if (address == null) {
                Log.w("$TAG Can't create SIP address for extension [${entry.extension}], skipping it")
                null
            } else {
                core.createFriend().apply {
                    refKey = "$REF_KEY_PREFIX${entry.extension}"
                    name = entry.name
                    organization = entry.company
                    jobTitle = entry.department
                    addAddress(address)
                    if (entry.mobile.isNotEmpty()) {
                        addPhoneNumberWithLabel(Factory.instance().createFriendPhoneNumber(entry.mobile, MOBILE_LABEL))
                    }
                    if (entry.email.isNotEmpty()) {
                        vcard?.addExtendedProperty(EMAIL_PROPERTY, entry.email)
                    }
                    photoFile(entry)?.takeIf { it.exists() }?.let { photo = "file:${it.path}" }
                    isSubscribesEnabled = false
                    incSubscribePolicy = SubscribePolicy.SPDeny
                }
            }
        }

        val existing = core.getFriendListByName(FRIEND_LIST_NAME)
        if (existing == null) {
            val friendList = core.createFriendList()
            friendList.isDatabaseStorageEnabled = true
            friendList.type = FriendList.Type.Default
            friendList.displayName = FRIEND_LIST_NAME
            core.addFriendList(friendList)
            friends.forEach { friendList.addLocalFriend(it) }
        } else {
            // Keep favourites, they only exist on this device
            val favourites = existing.friends.filter { it.starred }.mapNotNull { it.refKey }.toSet()
            friends.forEach { it.starred = it.refKey in favourites }
            existing.synchronizeFriendsWith(friends.toTypedArray())
        }

        Log.i("$TAG Directory contains [${friends.size}] contacts")
        // Also clears cached avatars, so names in calls history are updated
        coreContext.contactsManager.onCompanyDirectoryUpdated()
    }
}
