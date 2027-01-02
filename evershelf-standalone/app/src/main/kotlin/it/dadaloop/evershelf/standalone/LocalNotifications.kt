package it.dadaloop.evershelf.standalone

import android.app.AlarmManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.res.Configuration
import android.database.sqlite.SQLiteDatabase
import android.os.Build
import android.util.Log
import java.io.File
import java.util.Locale
import org.json.JSONObject

/**
 * Local notifications for the standalone app (plan D17 / P3-T2), versions 2.8.2.
 *
 * There is no Web Push here: `sw.js` is blocked in the WebView and a push service would have
 * to reach a phone that is its own server. The alerts come from the phone itself: an
 * [AlarmManager] repeat wakes [DigestReceiver], which counts the same rows the Home banner
 * counts, straight out of `filesDir/data/evershelf.db` — the PHP runtime does NOT have to be
 * running (it stops 60 s after the app goes to the background).
 *
 * Two rules the household asked for:
 *  - **on by default**: the switch is `true` on a fresh install, so a phone that grants the
 *    Android 13+ permission starts receiving the digest without visiting Settings;
 *  - **configurable**: `setEnabled(false)` cancels the alarm and the posted notification.
 *
 * The exact-alarm permission (`SCHEDULE_EXACT_ALARM`) is deliberately NOT requested: a pantry
 * digest that arrives within the hour is still the right news (plan P3-T2).
 */
internal class LocalNotifications(
    private val ctx: Context,
    private val dbFile: File = File(ctx.filesDir, "data/evershelf.db"),
) {

    private val prefs = ctx.getSharedPreferences(StandaloneActivity.PREFS, Context.MODE_PRIVATE)

    /** The counts the digest is made of. */
    data class Counts(val expired: Int, val expiring: Int, val shopping: Int)

    /** On by default (v2.8.2): the household can switch it off in Settings → Aspetto. */
    fun isEnabled(): Boolean = prefs.getBoolean(KEY_ENABLED, true)

    fun permissionGranted(): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return true
        return ctx.checkSelfPermission(android.Manifest.permission.POST_NOTIFICATIONS) ==
            PackageManager.PERMISSION_GRANTED
    }

    /** The channel the whole app posts through: one list in the system settings, one name. */
    fun ensureChannel() {
        val manager = ctx.getSystemService(NotificationManager::class.java) ?: return
        if (manager.getNotificationChannel(CHANNEL_ID) != null) return
        val text = localized()
        val channel = NotificationChannel(
            CHANNEL_ID,
            text.getString(R.string.notif_channel_name),
            NotificationManager.IMPORTANCE_DEFAULT,
        ).apply {
            description = text.getString(R.string.notif_channel_desc)
        }
        manager.createNotificationChannel(channel)
    }

    /**
     * Switch the alerts on or off. Turning it on schedules the next check and posts the
     * confirmation (`notifyEnabled()`), it never fires the digest on the spot.
     */
    fun setEnabled(on: Boolean): Boolean {
        prefs.edit().putBoolean(KEY_ENABLED, on).apply()
        if (on) {
            ensureChannel()
            schedule()
        } else {
            cancelSchedule()
            ctx.getSystemService(NotificationManager::class.java)?.cancel(NOTIF_ID)
        }
        return true
    }

    /**
     * The digest check: expired goods, goods expiring within three days, a non-empty shopping
     * list. Posts at most one notification per digest change (or per ~20 h), so a 12 h alarm
     * never turns into noise.
     *
     * @param force post even when this exact digest was already announced (Settings test).
     */
    fun notifyIfNeeded(force: Boolean = false): Boolean {
        if (!isEnabled() || !permissionGranted()) return false
        val counts = counts()
        if (counts.expired == 0 && counts.expiring == 0 && counts.shopping == 0) return false
        val signature = "${counts.expired}-${counts.expiring}-${counts.shopping}"
        val lastSignature = prefs.getString(KEY_LAST_SIG, "").orEmpty()
        val lastAt = prefs.getLong(KEY_LAST_AT, 0L)
        val ageHours = (System.currentTimeMillis() - lastAt) / 3_600_000L
        if (!force && signature == lastSignature && ageHours < 20) return false
        post(counts)
        prefs.edit()
            .putString(KEY_LAST_SIG, signature)
            .putLong(KEY_LAST_AT, System.currentTimeMillis())
            .apply()
        return true
    }

    /** «Le notifiche sono attive»: the answer to the switch, when there is no digest to post. */
    fun notifyEnabled() {
        if (!permissionGranted()) return
        val text = localized()
        postRaw(
            title = text.getString(R.string.app_name),
            body = text.getString(R.string.notif_enabled_body),
        )
    }

    /** The alarm: an inexact 12 h repeat, armed at boot and whenever Settings switches on. */
    fun schedule() {
        val manager = ctx.getSystemService(AlarmManager::class.java) ?: return
        try {
            // alarmIntent() is nullable on purpose (cancelSchedule asks with FLAG_NO_CREATE),
            // and setInexactRepeating() wants a real PendingIntent: no intent, no alarm.
            val pending = alarmIntent(PendingIntent.FLAG_UPDATE_CURRENT) ?: return
            manager.setInexactRepeating(
                AlarmManager.RTC_WAKEUP,
                System.currentTimeMillis() + FIRST_DELAY_MS,
                AlarmManager.INTERVAL_HALF_DAY,
                pending,
            )
        } catch (e: Exception) {
            Log.w(TAG, "schedule: ${e.message}")
        }
    }

    fun cancelSchedule() {
        val manager = ctx.getSystemService(AlarmManager::class.java) ?: return
        try {
            val pending = alarmIntent(PendingIntent.FLAG_NO_CREATE) ?: return
            manager.cancel(pending)
            pending.cancel()
        } catch (e: Exception) {
            Log.w(TAG, "cancelSchedule: ${e.message}")
        }
    }

    fun isScheduled(): Boolean = try {
        alarmIntent(PendingIntent.FLAG_NO_CREATE) != null
    } catch (e: Exception) {
        false
    }

    /** What the Settings card reads (`_standaloneBridge.notificationsStatus()`). */
    fun status(): JSONObject {
        val counts = counts()
        return JSONObject().apply {
            put("supported", true)
            put("enabled", isEnabled())
            put("permission", permissionGranted())
            put("scheduled", isScheduled())
            put("expired", counts.expired)
            put("expiring", counts.expiring)
            put("shopping", counts.shopping)
            put("lastAt", prefs.getLong(KEY_LAST_AT, 0L))
        }
    }


    /**
     * The digest, read straight from the SQLite file.
     *
     * Opened read-write on purpose: the database runs in WAL mode (`api/database.php`), and a
     * read-only connection cannot create the `-shm` index when the PHP server is down — which
     * is exactly when this runs. Nothing is ever written here. Any failure means «nothing to
     * report» instead of a crash inside a broadcast receiver.
     */
    fun counts(): Counts {
        if (!dbFile.isFile) return Counts(0, 0, 0)
        var db: SQLiteDatabase? = null
        try {
            db = SQLiteDatabase.openDatabase(dbFile.path, null, SQLiteDatabase.OPEN_READWRITE)
            var expired = 0
            var expiring = 0
            var shopping = 0
            db.rawQuery(
                """
                SELECT
                    SUM(CASE WHEN i.expiry_date IS NOT NULL AND i.expiry_date < date('now')
                              AND i.quantity > 0 THEN 1 ELSE 0 END),
                    SUM(CASE WHEN i.expiry_date IS NOT NULL AND i.expiry_date >= date('now')
                              AND i.expiry_date <= date('now', '+3 days') AND i.quantity > 0
                             THEN 1 ELSE 0 END)
                FROM inventory i
                """.trimIndent(),
                null,
            ).use { cursor ->
                if (cursor.moveToFirst()) {
                    expired = if (cursor.isNull(0)) 0 else cursor.getInt(0)
                    expiring = if (cursor.isNull(1)) 0 else cursor.getInt(1)
                }
            }
            db.rawQuery("SELECT COUNT(*) FROM shopping_list", null).use { cursor ->
                if (cursor.moveToFirst() && !cursor.isNull(0)) shopping = cursor.getInt(0)
            }
            return Counts(expired, expiring, shopping)
        } catch (e: Exception) {
            Log.w(TAG, "counts: ${e.message}")
            return Counts(0, 0, 0)
        } finally {
            try { db?.close() } catch (e: Exception) { /* already closed */ }
        }
    }

    // ── the notification itself ────────────────────────────────────────────────────────────

    private fun post(counts: Counts) {
        val text = localized()
        val parts = mutableListOf<String>()
        // Same counters the Home banner shows, so the phone and the page never disagree about
        // how much is going bad.
        if (counts.expired > 0) parts += text.getString(R.string.notif_body_expired, counts.expired)
        if (counts.expiring > 0) parts += text.getString(R.string.notif_body_expiring, counts.expiring)
        if (counts.shopping > 0) parts += text.getString(R.string.notif_body_shopping, counts.shopping)
        postRaw(title = text.getString(R.string.app_name), body = parts.joinToString(" · "))
    }

    private fun postRaw(title: String, body: String) {
        ensureChannel()
        val manager = ctx.getSystemService(NotificationManager::class.java) ?: return
        val open = Intent(ctx, StandaloneActivity::class.java).apply {
            action = Intent.ACTION_MAIN
            addCategory(Intent.CATEGORY_LAUNCHER)
            // singleTask: a tap lands on the app that is already open, it never stacks a copy.
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP
        }
        val content = PendingIntent.getActivity(
            ctx,
            0,
            open,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
        val notification = Notification.Builder(ctx, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification)
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(Notification.BigTextStyle().bigText(body))
            .setContentIntent(content)
            .setAutoCancel(true)
            .setOnlyAlertOnce(true)
            .build()
        try {
            manager.notify(NOTIF_ID, notification)
        } catch (e: Exception) {
            Log.w(TAG, "notify: ${e.message}")
        }
    }


    /**
     * The household's language, not the system's: the picker of the first boot writes
     * `app_lang` (same SharedPreferences key as the activity) and the payload keeps `APP_LANG`
     * in `.env`. A phone set to a language EverShelf does not ship must not get an English
     * notification while the app speaks Italian.
     */
    private fun localized(): Context {
        val fromShell = prefs.getString(StandaloneActivity.KEY_LANG, "").orEmpty()
        val lang = if (fromShell.isNotEmpty()) fromShell else readEnvLanguage()
        if (lang.isEmpty()) return ctx
        val config = Configuration(ctx.resources.configuration)
        config.setLocale(Locale.forLanguageTag(lang))
        return ctx.createConfigurationContext(config)
    }

    private fun readEnvLanguage(): String = try {
        val env = File(ctx.filesDir, "data/.env")
        if (!env.isFile) ""
        else env.readLines().firstOrNull { it.startsWith("APP_LANG=") }
            ?.substringAfter("=")?.trim()?.lowercase(Locale.ROOT).orEmpty()
    } catch (e: Exception) {
        ""
    }

    private fun alarmIntent(flags: Int): PendingIntent? {
        val intent = Intent(ctx, DigestReceiver::class.java).setAction(ACTION_DIGEST)
        return PendingIntent.getBroadcast(ctx, REQ_ALARM, intent, flags or PendingIntent.FLAG_IMMUTABLE)
    }

    companion object {
        private const val TAG = "EverShelfNotify"
        private const val CHANNEL_ID = "evershelf_local"
        private const val NOTIF_ID = 4201
        private const val REQ_ALARM = 4202
        private const val KEY_ENABLED = "notif_enabled"
        private const val KEY_LAST_SIG = "notif_last_sig"
        private const val KEY_LAST_AT = "notif_last_at"
        const val ACTION_DIGEST = "it.dadaloop.evershelf.standalone.DIGEST"
        /** First check ten minutes after the alarm is armed (never in the first second). */
        private const val FIRST_DELAY_MS = 10 * 60 * 1000L
    }
}

/**
 * The alarm target: counts the pantry and posts the digest. Registered in the manifest with
 * `exported="false"` — only our own alarm and our own app can reach it.
 */
class DigestReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent?) {
        try {
            LocalNotifications(context.applicationContext).notifyIfNeeded()
        } catch (e: Exception) {
            Log.w("EverShelfNotify", "DigestReceiver: ${e.message}")
        }
    }
}

