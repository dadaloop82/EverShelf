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
 * The only caller today is `ensureApiToken()` in assets/js/core/auth.js: it asks for the
 * token D11 minted on first boot instead of showing the pairing overlay.
 */
internal class StandaloneBridge(
    private val activity: StandaloneActivity,
    private val runtime: PhpRuntime,
) {

    /**
     * D11/D13: the token of the on-device server. It never leaves the app process, and only
     * the loopback page can read it: the WebView never navigates elsewhere, so a request from
     * any other document means something got in that should not have (an injected iframe, a
     * remote script) — the answer is the empty string, not the secret.
     */
    @JavascriptInterface
    fun getApiToken(): String =
        if (activity.currentPageIsLoopback) runtime.apiToken else ""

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
     * log. The token is stripped first: a log line must never be able to carry it (R8).
     */
    @JavascriptInterface
    fun logEvent(tag: String?, message: String?) {
        val safe = (message ?: "").replace(runtime.apiToken, "***").take(500)
        Log.i(TAG, "[js-${(tag ?: "app").take(24)}] $safe")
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

    companion object {
        private const val TAG = "EverShelfStandalone"

        /** The seven locales the payload ships (translations/ and api/vocab/, one file each). */
        val SUPPORTED_LANGUAGES = listOf("it", "en", "de", "fr", "es", "zh", "pt")
    }
}
