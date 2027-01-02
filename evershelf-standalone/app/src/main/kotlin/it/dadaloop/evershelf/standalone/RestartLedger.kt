package it.dadaloop.evershelf.standalone

import android.content.Context
import android.os.Process
import org.json.JSONObject

/**
 * Why the LAST session of the app ended, kept on the phone (v2.7.5).
 *
 * «Tapping SHELFY restarts the app» has three possible causes and they need three different
 * fixes: a WebView renderer the system killed (memory), the whole process killed by the
 * system (low memory, or a permission change), or an exception inside the shell. None of them
 * left anything behind: `onDestroy()` is not reached when the process dies, and logcat is not
 * something a household can be asked for — the phone has to say it itself.
 *
 * `SharedPreferences` is the one store that survives a process death, so the end of a session
 * is written here and read back by [boot] in the next `onCreate()`; the payload shows it
 * through `StandaloneBridge.lastRestart()` (the strip in assets/js/app.js).
 *
 * The kinds the page knows how to name:
 *   - `renderer`   — the WebView renderer died (crashed or killed for memory);
 *   - `crash`      — a Java exception in the shell took the process down ([installCrashRecorder]);
 *   - `system`     — no goodbye at all while the app was in the foreground: the OS killed it;
 *   - `background` — killed after `onPause()` and reopened right away (a system dialog took it);
 *   - `config`     — Android rebuilt the Activity for a configuration change;
 *   - `update`     — the household installed a new APK: PackageInstaller replaced the app and
 *                    killed this process without any callback (v2.8.1).
 * `closed` (the household left with Back) and `update` are ends we understand and are NOT
 * reported: an app that starts after being closed has not "restarted", and the update strip is
 * the false alarm the household reported after the 2.8.0 upgrade («il sistema ha chiuso l'app
 * (memoria)» on a phone that had simply updated itself).
 */
internal object RestartLedger {

    private const val PREFS = "standalone"
    private const val KEY_SEEN = "ledger_seen_at"
    private const val KEY_BG = "ledger_bg_at"
    private const val KEY_END_AT = "ledger_end_at"
    private const val KEY_END_KIND = "ledger_end_kind"
    private const val KEY_END_DETAIL = "ledger_end_detail"
    private const val KEY_CRASH = "ledger_crash"

    /** Older than this is history, not «it just restarted». */
    private const val WINDOW_MS = 10 * 60 * 1000L
    /** Killed while paused but reopened within this: a dialog took the process with it. */
    private const val BG_WINDOW_MS = 2 * 60 * 1000L
    /** A stack of preferences is not a log: 400 characters are plenty to name a cause. */
    private const val MAX_DETAIL = 400

    private fun prefs(ctx: Context) = ctx.applicationContext
        .getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    /** The app is on screen: a heartbeat the next boot can find if this one never ends. */
    fun foreground(ctx: Context) {
        prefs(ctx).edit()
            .putLong(KEY_SEEN, System.currentTimeMillis())
            .remove(KEY_BG)
            .apply()
    }

    /** The Activity was paused (a system dialog, the launcher, another app). */
    fun background(ctx: Context) {
        prefs(ctx).edit().putLong(KEY_BG, System.currentTimeMillis()).apply()
    }

    /** An end we understand: `renderer`, `config`, `closed`, `exit`, `update`. */
    fun end(ctx: Context, kind: String, detail: String, durable: Boolean = false) {
        val ed = prefs(ctx).edit()
            .putLong(KEY_END_AT, System.currentTimeMillis())
            .putString(KEY_END_KIND, kind)
            .putString(KEY_END_DETAIL, detail.take(MAX_DETAIL))
        // `durable` is for the ends that kill this process (an update): `apply()` writes on a
        // background thread that may never run (v2.8.1).
        if (durable) ed.commit() else ed.apply()
    }

    /**
     * An exception is taking the process down: `commit()` and not `apply()`, because the
     * process is about to die and the write has to be on disk before the handler returns.
     */
    fun crash(ctx: Context, error: Throwable) {
        val text = error.javaClass.simpleName + ": " + (error.message ?: "").take(MAX_DETAIL)
        prefs(ctx).edit()
            .putString(KEY_CRASH, text)
            .putLong(KEY_END_AT, System.currentTimeMillis())
            .commit()
    }

    /**
     * Read — and spend — what the previous session left behind.
     *
     * `""` when there is nothing to say: a first install, or a session that ended the way it
     * should (the household closed the app). Otherwise a JSON object `{kind, detail, agoS}`,
     * which is what `StandaloneBridge.lastRestart()` hands the page.
     */
    fun boot(ctx: Context): String {
        val p = prefs(ctx)
        val now = System.currentTimeMillis()
        val seen = p.getLong(KEY_SEEN, 0L)
        val bg = p.getLong(KEY_BG, 0L)
        val endAt = p.getLong(KEY_END_AT, 0L)
        val endKind = p.getString(KEY_END_KIND, "").orEmpty()
        val endDetail = p.getString(KEY_END_DETAIL, "").orEmpty()
        val crash = p.getString(KEY_CRASH, "").orEmpty()
        // Spend the record: a strip that came back at every boot would be noise.
        p.edit()
            .remove(KEY_END_AT).remove(KEY_END_KIND).remove(KEY_END_DETAIL).remove(KEY_CRASH)
            .remove(KEY_BG)
            .putLong(KEY_SEEN, now)
            .apply()

        // An APK install — ours (`RestartLedger.end(ctx, "update", …)`) or one the household did by
        // hand — replaces the app and kills this process without any callback. Android records
        // WHEN, so silence right after an install is not a death: the app was replaced (v2.8.1,
        // the false alarm reported after the 2.8.0 upgrade). It silences the two SILENT kinds
        // only — a crash after an update is still a crash and must be told.
        val updatedAt = try {
            ctx.applicationContext.packageManager
                .getPackageInfo(ctx.applicationContext.packageName, 0).lastUpdateTime
        } catch (e: Exception) {
            0L
        }
        val justUpdated = updatedAt > 0L && now - updatedAt in 0L..WINDOW_MS

        var at = 0L
        var kind = ""
        var detail = ""
        when {
            crash.isNotEmpty() -> {
                kind = "crash"
                detail = crash
                at = if (endAt > 0L) endAt else seen
            }
            endKind.isNotEmpty() && endAt > 0L -> {
                kind = endKind
                detail = endDetail
                at = endAt
            }
            justUpdated -> return ""
            bg > 0L && bg >= seen && now - bg <= BG_WINDOW_MS -> {
                kind = "background"
                at = bg
            }
            seen > 0L -> {
                kind = "system"
                at = seen
            }
        }
        if (kind.isEmpty() || at <= 0L) return ""
        // The household closing the app is not a restart, and a configuration change is a
        // repaint rather than a restart (the manifest declares them all, see StandaloneActivity).
        // An update is the restart the household ASKED for (v2.8.1): PackageInstaller kills the
        // process and the next boot is the new version, not a session that started over.
        if (kind == "closed" || kind == "exit" || kind == "update") return ""
        val ago = now - at
        if (ago < 0L || ago > WINDOW_MS) return ""
        return try {
            JSONObject()
                .put("kind", kind)
                .put("detail", detail)
                .put("agoS", (ago / 1000L).toInt())
                .toString()
        } catch (e: Exception) {
            ""
        }
    }

    /**
     * Record the exception that kills the process, before the default handler kills it.
     *
     * A Java crash is invisible from the outside: the app disappears and the launcher starts
     * it again — which is exactly what the household reported. One line in the ledger turns
     * that into `crash: IllegalStateException: …` on the next boot. Installed once per process.
     */
    fun installCrashRecorder(ctx: Context) {
        val previous = Thread.getDefaultUncaughtExceptionHandler()
        if (previous is CrashRecorder) return
        Thread.setDefaultUncaughtExceptionHandler(CrashRecorder(ctx.applicationContext, previous))
    }

    private class CrashRecorder(
        private val ctx: Context,
        private val previous: Thread.UncaughtExceptionHandler?,
    ) : Thread.UncaughtExceptionHandler {
        override fun uncaughtException(thread: Thread, error: Throwable) {
            // Qualified: a nested class has no implicit receiver for the object it lives in.
            runCatching { RestartLedger.crash(ctx, error) }
            if (previous != null) {
                previous.uncaughtException(thread, error)
                return
            }
            // No handler below us: do what the runtime would have done.
            Process.killProcess(Process.myPid())
            kotlin.system.exitProcess(10)
        }
    }
}
