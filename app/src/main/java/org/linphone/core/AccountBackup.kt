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

import android.app.backup.BackupAgentHelper
import android.app.backup.BackupManager
import android.app.backup.FileBackupHelper
import android.content.Context
import android.os.Process
import androidx.annotation.WorkerThread
import java.io.File
import kotlin.concurrent.thread
import org.linphone.LinphoneApplication.Companion.coreContext
import org.linphone.core.tools.Log

/**
 * Saves the configuration file (account & its password included, on purpose) in user's Android backup,
 * so MyPhone is already configured when it is installed on a new phone.
 *
 * Key/value backup is used instead of the automatic one, as the latter skips apps that have
 * a foreground service running, and kills the process of the ones it backs up.
 */
class AccountBackupAgent : BackupAgentHelper() {
    override fun onCreate() {
        // Path is relative to files directory
        addHelper("config", FileBackupHelper(this, CorePreferences.CONFIG_FILE_NAME))
    }

    override fun onRestoreFinished() {
        // Core is already running with an empty configuration & may overwrite the restored one at any time,
        // so keep a copy aside that will be used upon next start
        val directory = filesDir
        val restored = File(directory, CorePreferences.CONFIG_FILE_NAME)
        if (!restored.exists()) return
        val temporary = File(directory, "$RESTORED_CONFIG_FILE_NAME.tmp")
        restored.copyTo(temporary, overwrite = true)
        temporary.renameTo(File(directory, RESTORED_CONFIG_FILE_NAME))

        // Wait for Android to be told that everything went well, otherwise it would erase what was restored
        thread {
            Thread.sleep(RESTART_DELAY_MS)
            Process.killProcess(Process.myPid())
        }
    }

    companion object {
        private const val RESTORED_CONFIG_FILE_NAME = ".linphonerc.restored"
        private const val RESTART_DELAY_MS = 3000L

        /** Must be called before configuration is loaded. */
        fun useRestoredConfigurationIfAny(context: Context) {
            val restored = File(context.filesDir, RESTORED_CONFIG_FILE_NAME)
            if (restored.exists()) restored.renameTo(File(context.filesDir, CorePreferences.CONFIG_FILE_NAME))
        }
    }
}

/** Asks for a new backup when an account is configured or removed. */
class AccountBackupScheduler {
    companion object {
        private const val TAG = "[Account Backup Scheduler]"
    }

    private var requestedSinceStart = false

    private val coreListener = object : CoreListenerStub() {
        @WorkerThread
        override fun onAccountRegistrationStateChanged(
            core: Core,
            account: Account,
            state: RegistrationState?,
            message: String
        ) {
            // Only working accounts are worth saving
            if (state == RegistrationState.Ok && !requestedSinceStart) requestBackup(core)
        }

        @WorkerThread
        override fun onDefaultAccountChanged(core: Core, account: Account?) {
            if (core.globalState == GlobalState.On) requestBackup(core)
        }

        @WorkerThread
        override fun onAccountRemoved(core: Core, account: Account) {
            if (core.globalState == GlobalState.On) requestBackup(core)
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

    @WorkerThread
    private fun requestBackup(core: Core) {
        requestedSinceStart = true
        Log.i("$TAG Requesting a backup of the configuration")
        core.config.sync()
        BackupManager(coreContext.context).dataChanged()
    }
}
