package it.dadaloop.evershelf.standalone

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInstaller
import android.os.Build
import android.util.Log
import android.widget.Toast

/**
 * The installer's verdict (2.6.0): «installation failed» is never a dead end — the status
 * goes to logcat, and a failure is also said out loud, because this receiver runs while the
 * splash is already gone.
 */
class InstallResultReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent?) {
        if (intent == null) return
        val status = intent.getIntExtra(PackageInstaller.EXTRA_STATUS, Int.MIN_VALUE)
        val message = intent.getStringExtra(PackageInstaller.EXTRA_STATUS_MESSAGE).orEmpty()
        when (status) {
            PackageInstaller.STATUS_PENDING_USER_ACTION -> {
                // Android's own «install this update?» confirmation.
                val confirm = if (Build.VERSION.SDK_INT >= 33) {
                    intent.getParcelableExtra(Intent.EXTRA_INTENT, Intent::class.java)
                } else {
                    @Suppress("DEPRECATION")
                    intent.getParcelableExtra(Intent.EXTRA_INTENT)
                }
                if (confirm != null) {
                    confirm.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                    runCatching { context.startActivity(confirm) }
                }
            }
            PackageInstaller.STATUS_SUCCESS -> Log.i(TAG, "update installed")
            else -> {
                Log.e(TAG, "install status=$status message=$message")
                runCatching {
                    Toast.makeText(context, context.getString(R.string.update_failed, "status $status"),
                        Toast.LENGTH_LONG).show()
                }
            }
        }
    }

    companion object {
        private const val TAG = "EverShelfStandalone"
        const val EXTRA_SESSION = "session_id"
    }
}
