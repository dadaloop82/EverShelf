package it.dadaloop.evershelf.standalone

import android.content.Intent
import android.net.Uri
import android.provider.Settings
import android.util.Log
import android.webkit.JavascriptInterface
import java.util.Locale

/**
 * The JS bridge of the standalone app (todo/STANDALONE-APP-PLAN.md P2-T4).
 *
 * The object is registered as `_standaloneBridge` and **never** as `_kioskBridge`: that
 * name alone flips the whole UI into the kiosk layout (`_isKioskDevice()` in
 * assets/js/app.js), and the phone app must look like the web app (D12).
 *
 * No `getApiToken()` any more (v2.7.0): the on-device server asks for no token at all
 * (`evershelfApiTokenRequired()` in api/lib/security.php answers false on a standalone
 * install), so the secret D11 used to mint is gone from `.env` and from this bridge.
 */
internal class StandaloneBridge(
    private val activity: StandaloneActivity,
    private val runtime: PhpRuntime,
    private val localAi: LocalAi,
) {

    // ── the on-device AI (v2.7.1) ──────────────────────────────────────────────

    /**
     * What this phone can do with a local model, as JSON:
     * `{supported, reason, abi, ramMb, freeMb, installed, downloading, progress, bytes,
     *   totalBytes, error, port, active, model, modelId, sizeMb}`.
     *
     * The page polls it while a download runs (progress) and reads `supported`/`reason` to
     * decide whether the consent dialog may even be offered.
     */
    @JavascriptInterface
    fun localAiStatus(): String = try {
        localAi.status().toString()
    } catch (e: Exception) {
        Log.w(TAG, "localAiStatus: ${e.message}")
        "{}"
    }

    /** Start the model download (background). [url] empty → the built-in sources. */
    @JavascriptInterface
    fun localAiDownload(url: String?, token: String?): Boolean = try {
        localAi.download(url ?: "", token ?: "")
    } catch (e: Exception) {
        Log.w(TAG, "localAiDownload: ${e.message}")
        false
    }

    @JavascriptInterface
    fun localAiCancel(): Boolean {
        try { localAi.cancel() } catch (e: Exception) { /* nothing to cancel */ }
        return true
    }

    @JavascriptInterface
    fun localAiRemove(): Boolean = try {
        localAi.remove()
    } catch (e: Exception) {
        false
    }

    /**
     * Use this phone's model instead of Gemini (`AI_PROVIDER=llama` + the loopback URL), or
     * go back to Gemini. Writes the phone's `.env`: the payload reads it on the next request.
     */
    @JavascriptInterface
    fun localAiActivate(on: Boolean): Boolean = try {
        localAi.activate(on)
    } catch (e: Exception) {
        Log.w(TAG, "localAiActivate: ${e.message}")
        false
    }

    /** The EverShelf version the payload carries (D19: same number as the APK). */
    @JavascriptInterface
    fun getAppVersion(): String = runtime.payloadVersion.ifEmpty {
        try {
            @Suppress("DEPRECATION")
            val info = activity.packageManager.getPackageInfo(activity.packageName, 0)
            info.versionName.orEmpty()
        } catch (e: Exception) {
            ""
        }
    }

    /**
     * One line from the page into logcat, the way `_kioskBridge.logEvent` feeds the kiosk
     * log. A log line is truncated: it must stay a line, not a dump.
     */
    @JavascriptInterface
    fun logEvent(tag: String?, message: String?) {
        val safe = (message ?: "").take(500)
        Log.i(TAG, "[js-${(tag ?: "app").take(24)}] $safe")
    }

    /**
     * Why the previous session of the app ended, as JSON `{kind, detail, agoS}` — `""` when
     * there is nothing to report (v2.7.5).
     *
     * The household's report («tapping SHELFY restarts the app») has three possible causes and
     * the shell cannot tell which from the outside: a renderer the system killed, a process the
     * system killed, or an exception that ended it. `RestartLedger` keeps the answer on the
     * phone and the page prints it as a strip, so nobody has to read logcat to say what
     * happened. `kind` is one of `renderer`, `crash`, `system`, `background`, `config`; an end the
     * shell understands (`closed`, `exit`, `update` — v2.8.1) is never reported at all.
     */
    @JavascriptInterface
    fun lastRestart(): String = try {
        activity.restartReport()
    } catch (e: Exception) {
        ""
    }

    /** Opens this app's system page (permissions, storage, notifications). */
    @JavascriptInterface
    fun openNativeSettings() {
        activity.runOnUiThread {
            val intent = Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                Uri.fromParts("package", activity.packageName, null))
            activity.startActivity(intent)
        }
    }

    /**
     * The household's language (v2.6.2): `APP_LANG` of the phone's `.env`, written by the
     * picker on first boot, or the device locale when the file says nothing.
     *
     * assets/js/app.js asks for it before its first string (`_shellAppLanguage()`): the
     * phone's `navigator.language` is whatever the system locale is, and a phone set to a
     * language EverShelf does not ship left the preloader and the whole app in English even
     * though the household had already chosen Italian (v2.6.1, first real-device run).
     */
    @JavascriptInterface
    fun getAppLanguage(): String {
        // The shell's own copy first (SharedPreferences: the picker on first boot and every
        // change made in Settings write it), then the phone's `.env`, then the device locale.
        // A missing/empty APP_LANG in `.env` — what a file recreated from .env.example looks
        // like — used to win over the language the household had chosen, and the whole app
        // came up in English (v2.6.2).
        val fromShell = activity.savedLanguage().lowercase(Locale.ROOT)
        if (fromShell in SUPPORTED_LANGUAGES) return fromShell
        val fromEnv = runtime.envValue("APP_LANG").lowercase(Locale.ROOT)
        return if (fromEnv in SUPPORTED_LANGUAGES) fromEnv else runtime.deviceLanguage()
    }

    /**
     * Mirror of `changeLanguage()` in assets/js/app.js: the language picked in Settings goes
     * into the `.env` (the server's texts read APP_LANG) and into the shell's own preference
     * (the boot surface is drawn from Android resources). One language, three readers.
     */
    @JavascriptInterface
    fun setAppLanguage(lang: String?) {
        val code = (lang ?: "").trim().lowercase(Locale.ROOT)
        if (code !in SUPPORTED_LANGUAGES) return
        runtime.setEnvValue("APP_LANG", code)
        activity.rememberLanguage(code)
    }

    /**
     * Open a URL in the phone's browser — the donation page, a project link. The WebView
     * never leaves the payload: a `target="_blank"` link inside it reloaded the whole app
     * from the boot surface (v2.6.1), which is what «ora riavvia l'app» was.
     *
     * Only http/https: a `javascript:` or `intent:` URL handed to the system by a page is a
     * door that must stay shut.
     */
    @JavascriptInterface
    fun openExternal(url: String?): Boolean {
        val uri = Uri.parse((url ?: "").trim())
        val scheme = uri.scheme?.lowercase(Locale.ROOT)
        if (scheme != "http" && scheme != "https") return false
        activity.runOnUiThread { activity.openExternally(uri) }
        return true
    }

    /**
     * P4: the in-app updater (D20). In the alpha the check is a no-op that answers an
     * empty string, so a page that probes it knows there is nothing to install yet.
     */
    @JavascriptInterface
    fun checkForUpdates(): String = ""

    @JavascriptInterface
    fun installUpdate(apkUrl: String?): Boolean = false

    // ── the phone's voice (v2.8.2) ─────────────────────────────────────────────

    /**
     * Native TTS, with the names the payload already uses for the kiosk (`_kioskBridge`):
     * `assets/js/app.js` finds the bridge through `_nativeTtsBridge()`, which accepts any
     * object exposing `speak()`. `stop()` is the name the JS doc comment promises, `stopSpeech()`
     * is the kiosk's: both answer, so neither side has to guess.
     */
    @JavascriptInterface
    fun speak(text: String?, rate: Float, pitch: Float) {
        activity.speakFromBridge(text ?: "", rate, pitch)
    }

    @JavascriptInterface
    fun stopSpeech() {
        activity.stopSpeechFromBridge()
    }

    @JavascriptInterface
    fun stop() {
        activity.stopSpeechFromBridge()
    }

    /** `"true"` / `"false"`, as `KioskActivity.isTtsReady()` answers. */
    @JavascriptInterface
    fun isTtsReady(): String = activity.isTtsReadyFromBridge()

    // ── the phone's notifications (v2.8.2) ─────────────────────────────────────

    /**
     * `{supported, enabled, permission, scheduled, expired, expiring, shopping, lastAt}` —
     * what the «Notifiche» card reads. The counts come from the same SQLite file the Home
     * banner reads, so the card previews exactly what the notification will say.
     */
    @JavascriptInterface
    fun notificationsStatus(): String = try {
        LocalNotifications(activity.applicationContext).status().toString()
    } catch (e: Exception) {
        Log.w(TAG, "notificationsStatus: ${e.message}")
        "{}"
    }

    /** The switch of the card. On by default; off cancels the alarm and the notification. */
    @JavascriptInterface
    fun setNotificationsEnabled(on: Boolean): Boolean = try {
        val local = LocalNotifications(activity.applicationContext)
        val ok = local.setEnabled(on)
        if (on) {
            if (local.permissionGranted()) local.notifyEnabled() else activity.requestNotificationPermissionFromBridge()
        }
        ok
    } catch (e: Exception) {
        Log.w(TAG, "setNotificationsEnabled: ${e.message}")
        false
    }

    /** The «Consenti» button: the Android 13+ permission dialog. */
    @JavascriptInterface
    fun requestNotificationPermission() {
        activity.requestNotificationPermissionFromBridge()
    }

    /** The «Prova» button of the card: the digest right now, whatever the dedupe says. */
    @JavascriptInterface
    fun testNotification(): Boolean = try {
        LocalNotifications(activity.applicationContext).notifyIfNeeded(force = true)
    } catch (e: Exception) {
        Log.w(TAG, "testNotification: ${e.message}")
        false
    }

    companion object {
        private const val TAG = "EverShelfStandalone"

        /** The seven locales the payload ships (translations/ and api/vocab/, one file each). */
        val SUPPORTED_LANGUAGES = listOf("it", "en", "de", "fr", "es", "zh", "pt")
    }
}
