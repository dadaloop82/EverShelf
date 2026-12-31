package it.dadaloop.evershelf.standalone

import android.content.Intent
import android.net.Uri
import android.provider.Settings
import android.util.Log
import android.webkit.JavascriptInterface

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
     * P4: the in-app updater (D20). In the alpha the check is a no-op that answers an
     * empty string, so a page that probes it knows there is nothing to install yet.
     */
    @JavascriptInterface
    fun checkForUpdates(): String = ""

    @JavascriptInterface
    fun installUpdate(apkUrl: String?): Boolean = false

    companion object {
        private const val TAG = "EverShelfStandalone"
    }
}
