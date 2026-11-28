package it.dadaloop.evershelf.health

import android.app.Service
import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch

/**
 * Optional keep-alive with an ongoing notification.
 *
 * Started ONLY from a visible screen ([MainActivity]): Android 15 refuses a `dataSync`
 * foreground service launched from BOOT_COMPLETED, and that refusal was one of the ways the
 * old app died "by itself".
 *
 * **It also cannot live for ever — and pretending otherwise is what stopped the automatic
 * sync.** Android 15 gives a `dataSync` service a **six-hour budget per 24 h**: when it is
 * spent the platform throws `ForegroundServiceDidNotStopInTimeException` into the app and
 * kills the process, taking the WorkManager pass that was running with it. On the field
 * install the automatic uploads ran every 30 minutes until 05:21 and then stopped for eleven
 * hours — `crash: android.app.RemoteServiceException$ForegroundServiceDidNotStopInTimeException
 * … KeepAliveService` in the health log — until somebody pressed «Sincronizza» by hand. So:
 *
 *  - the service stops itself after [MAX_RUN_MS], well inside the platform budget, and the
 *    next scheduled pass runs normally (WorkManager does not need this service at all);
 *  - [onTimeout] (the platform's own warning, API 35) stops it cleanly too, so the exception
 *    can never be thrown into the process;
 *  - it returns `START_NOT_STICKY`: a system kill must not be followed by an automatic
 *    restart that would spend an exhausted budget again.
 */
class KeepAliveService : Service() {
    private val scope = CoroutineScope(Dispatchers.Main + SupervisorJob())
    private val handler = Handler(Looper.getMainLooper())
    private val deadline = Runnable { stopGracefully("lifetime") }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onCreate() {
        super.onCreate()
        try {
            BridgeNotifier.ensureChannel(this)
            startForeground(BridgeNotifier.NOTIF_ID, BridgeNotifier.build(this, getString(R.string.notif_body, BridgeNotifier.lastSyncText(this))))
        } catch (e: Throwable) {
            Logs.warn(this, "keepalive", "startForeground refused: ${e.javaClass.simpleName}: ${e.message}")
            stopSelf()
        }
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_STOP -> {
                stopGracefully("asked")
                return START_NOT_STICKY
            }
            ACTION_SYNC -> scope.launch {
                BridgeNotifier.updateSyncing(this@KeepAliveService)
                SyncEngine.syncNow(this@KeepAliveService, "notification")
            }
        }
        // The periodic pass is WorkManager's and runs whether or not this service lives: the
        // keep-alive is a courtesy to the process, never the owner of the schedule.
        SyncEngine.schedulePeriodic(this)
        handler.removeCallbacks(deadline)
        handler.postDelayed(deadline, MAX_RUN_MS)
        Logs.info(this, "keepalive", "started (stops itself in ${MAX_RUN_MS / 60000} min or on timeout)")
        return START_NOT_STICKY
    }

    /**
     * Android 15's warning shot for a `dataSync` service that reached its budget: stop now, or
     * the next thing the platform does is kill the process — and the sync with it.
     */
    override fun onTimeout(startId: Int, fgsType: Int) {
        Logs.warn(this, "keepalive", "foreground timeout (type=$fgsType) — stopping before Android kills the process")
        stopGracefully("platform_timeout")
    }

    private fun stopGracefully(reason: String) {
        handler.removeCallbacks(deadline)
        Logs.info(this, "keepalive", "stopping ($reason)")
        runCatching { stopForeground(STOP_FOREGROUND_REMOVE) }
        stopSelf()
    }

    override fun onDestroy() {
        handler.removeCallbacks(deadline)
        scope.cancel()
        super.onDestroy()
    }

    companion object {
        const val ACTION_SYNC = "it.dadaloop.evershelf.health.SYNC"
        const val ACTION_STOP = "it.dadaloop.evershelf.health.STOP"

        /** Android 15 allows six hours of `dataSync` per 24 h: stay well inside it. */
        private const val MAX_RUN_MS = 3 * 60 * 60 * 1000L

        /** Only called with a visible Activity (or from a notification action). */
        fun start(ctx: Context) {
            if (!Prefs.isConfigured(ctx) || !Prefs.keepAlive(ctx)) return
            val intent = Intent(ctx, KeepAliveService::class.java)
            try {
                ContextCompat.startForegroundService(ctx, intent)
            } catch (e: Throwable) {
                // ForegroundServiceStartNotAllowedException on Android 12+/15: the bridge is
                // still fine, WorkManager carries the sync.
                Logs.warn(ctx, "keepalive", "could not start: ${e.javaClass.simpleName}: ${e.message}")
            }
        }

        fun stop(ctx: Context) {
            val intent = Intent(ctx, KeepAliveService::class.java).setAction(ACTION_STOP)
            runCatching { ctx.startService(intent) }
        }
    }
}

