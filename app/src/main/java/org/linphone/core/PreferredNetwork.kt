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
package org.linphone.core

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.net.NetworkRequest
import android.os.ParcelFileDescriptor
import android.system.ErrnoException
import android.system.Os
import androidx.annotation.WorkerThread
import java.io.File
import java.io.IOException
import java.net.InetSocketAddress
import org.linphone.LinphoneApplication.Companion.coreContext
import org.linphone.LinphoneApplication.Companion.corePreferences
import org.linphone.core.tools.AndroidPlatformHelper
import org.linphone.core.tools.Log

/**
 * Makes the app use Wi-Fi or mobile data first, whatever the network Android prefers is.
 * The other one is used as long as the preferred one isn't available.
 *
 * All methods & callbacks are executed on the Core thread.
 */
class PreferredNetwork(context: Context) {
    companion object {
        private const val TAG = "[Preferred Network]"

        const val AUTOMATIC = 0
        const val WIFI_FIRST = 1
        const val MOBILE_FIRST = 2
    }

    private val connectivityManager =
        context.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager

    private var preferredCallback: ConnectivityManager.NetworkCallback? = null

    private var availableNetwork: Network? = null
    private var usedNetwork: Network? = null

    private val vpnCallback = object : ConnectivityManager.NetworkCallback() {
        override fun onAvailable(network: Network) = update()

        override fun onLost(network: Network) = update()
    }

    private val coreListener = object : CoreListenerStub() {
        @WorkerThread
        override fun onLastCallEnded(core: Core) {
            applyNetwork()
        }
    }

    @WorkerThread
    fun onCoreStarted(core: Core) {
        core.addListener(coreListener)
        val vpnRequest = NetworkRequest.Builder()
            .addTransportType(NetworkCapabilities.TRANSPORT_VPN)
            .removeCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
            .build()
        connectivityManager.registerNetworkCallback(vpnRequest, vpnCallback)
        applyPreference()
    }

    @WorkerThread
    fun onCoreStopped(core: Core) {
        core.removeListener(coreListener)
        connectivityManager.unregisterNetworkCallback(vpnCallback)
        stopMonitoring()
        connectivityManager.bindProcessToNetwork(null)
        usedNetwork = null
    }

    /** To be called when user changes the setting. */
    @WorkerThread
    fun applyPreference() {
        stopMonitoring()

        val preference = corePreferences.preferredNetwork
        Log.i("$TAG Preference is [$preference]")
        val transport = when (preference) {
            WIFI_FIRST -> NetworkCapabilities.TRANSPORT_WIFI
            MOBILE_FIRST -> NetworkCapabilities.TRANSPORT_CELLULAR
            else -> {
                applyNetwork()
                return
            }
        }

        val callback = object : ConnectivityManager.NetworkCallback() {
            override fun onAvailable(network: Network) {
                coreContext.postOnCoreThread {
                    if (preferredCallback === this) {
                        Log.i("$TAG Preferred network [$network] is available")
                        availableNetwork = network
                        applyNetwork()
                    }
                }
            }

            override fun onLost(network: Network) {
                coreContext.postOnCoreThread {
                    if (preferredCallback === this && availableNetwork == network) {
                        Log.w("$TAG Preferred network [$network] has been lost")
                        availableNetwork = null
                        applyNetwork()
                    }
                }
            }
        }
        preferredCallback = callback
        val request = NetworkRequest.Builder()
            .addTransportType(transport)
            .addCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
            .build()
        // Unlike registerNetworkCallback(), this keeps mobile data up while Wi-Fi is connected
        connectivityManager.requestNetwork(request, callback)
        applyNetwork()
    }

    private fun update() {
        coreContext.postOnCoreThread {
            applyNetwork()
        }
    }

    @WorkerThread
    private fun stopMonitoring() {
        preferredCallback?.let { connectivityManager.unregisterNetworkCallback(it) }
        preferredCallback = null
        availableNetwork = null
    }

    @WorkerThread
    private fun applyNetwork() {
        // Binding to a network would bypass the VPN, through which PBX may be the only reachable way
        val wanted = if (isVpnConnected()) null else availableNetwork
        if (wanted == usedNetwork) return

        val core = coreContext.core
        val usedNetworkIsAlive = usedNetwork?.let { connectivityManager.getNetworkCapabilities(it) != null } ?: true
        if (core.callsNb > 0 && usedNetworkIsAlive) {
            Log.i("$TAG Call in progress, network will be changed when it ends")
            return
        }

        if (!connectivityManager.bindProcessToNetwork(wanted)) {
            Log.e("$TAG Failed to use network [$wanted], keeping the current one")
            return
        }
        usedNetwork = wanted
        Log.i("$TAG Now using ${if (wanted != null) "preferred network [$wanted]" else "Android's default network"}")
        if (core.callsNb > 0) moveMediaSockets(wanted ?: connectivityManager.activeNetwork)
        reconnect()
    }

    /**
     * Network was lost during a call: sockets used for audio still belong to it and SDK doesn't create new ones,
     * so attach them to the new network. PBX will see audio coming from another address & will answer to it.
     */
    @WorkerThread
    private fun moveMediaSockets(network: Network?) {
        if (network == null) return
        var count = 0
        for (name in File("/proc/self/fd").list().orEmpty()) {
            try {
                if (!Os.readlink("/proc/self/fd/$name").startsWith("socket:")) continue
                ParcelFileDescriptor.fromFd(name.toInt()).use { // Duplicates the descriptor, socket itself is shared
                    val descriptor = it.fileDescriptor
                    if (Os.getsockname(descriptor) is InetSocketAddress) {
                        network.bindSocket(descriptor)
                        count += 1
                    }
                }
            } catch (e: ErrnoException) {
                // Descriptor was closed in the meantime
            } catch (e: IOException) {
                // Connected sockets (TCP) can't be moved, their owner has to open new ones
            }
        }
        Log.i("$TAG [$count] sockets have been moved to network [$network]")
    }

    @WorkerThread
    private fun isVpnConnected(): Boolean {
        val active = connectivityManager.activeNetwork ?: return false
        val capabilities = connectivityManager.getNetworkCapabilities(active)
        return capabilities?.hasTransport(NetworkCapabilities.TRANSPORT_VPN) == true
    }

    /** Already opened sockets keep using previous network, so SDK has to open new ones. */
    @WorkerThread
    private fun reconnect() {
        if (!AndroidPlatformHelper.isReady()) return
        val helper = AndroidPlatformHelper.instance()
        try {
            // Core.setNetworkReachable() can't be used as it permanently disables SDK's own network monitoring
            val helperClass = AndroidPlatformHelper::class.java
            val nativePointer = helperClass.getDeclaredField("mNativePtr").apply { isAccessible = true }.getLong(helper)
            if (nativePointer == 0L) return
            helperClass.getDeclaredMethod(
                "setNetworkReachable",
                Long::class.javaPrimitiveType,
                Boolean::class.javaPrimitiveType
            ).apply { isAccessible = true }.invoke(helper, nativePointer, false)
        } catch (e: ReflectiveOperationException) {
            Log.e("$TAG Can't close current connections: $e")
        }
        reopenListeningSockets()
        helper.updateNetworkReachability()
    }

    /**
     * A socket belongs to the network that was used when it was created, and SDK never closes the UDP one by itself.
     * It's only re-created when ports settings are changed, so change them & restore them right away.
     */
    @WorkerThread
    private fun reopenListeningSockets() {
        val core = coreContext.core
        val transports = core.transports
        val udpPort = transports.udpPort
        if (udpPort == 0) return // UDP is disabled

        transports.udpPort = 0
        core.transports = transports
        transports.udpPort = udpPort
        core.transports = transports
    }
}
