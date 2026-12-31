package it.dadaloop.evershelf.standalone

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.content.pm.PackageManager
import android.graphics.Color
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.os.Handler
import android.os.Looper
import android.text.InputType
import android.util.Log
import android.util.TypedValue
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.WindowInsets
import android.view.WindowInsetsController
import android.webkit.DownloadListener
import android.webkit.JsPromptResult
import android.webkit.JsResult
import android.webkit.PermissionRequest
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.TextView
import android.widget.Toast
import java.io.ByteArrayInputStream
import java.io.File

/**
 * The one screen of the standalone app (todo/STANDALONE-APP-PLAN.md P2-T3).
 *
 * A hardened WebView over the PHP runtime on 127.0.0.1. No appcompat, no material, no
 * layout XML: the UI is the payload, the activity only gives it a window and the D12
 * bridge.
 */
class StandaloneActivity : Activity() {

    private lateinit var runtime: PhpRuntime
    private lateinit var webView: WebView
    private lateinit var root: FrameLayout
    /** The boot/error surface. It covers the WebView, so it MUST be hidden on page load. */
    private lateinit var status: LinearLayout
    private lateinit var statusProgress: ProgressBar
    private lateinit var statusMessage: TextView
    private lateinit var statusButtons: LinearLayout

    private var filePathCallback: ValueCallback<Array<Uri>>? = null
    private var pendingPermissionRequest: PermissionRequest? = null
    /** Last boot failure (message + log tail), shown again by the «Details» button. */
    private var lastErrorDetails: String = ""
    /** A failed main-frame load must keep the error surface instead of hiding it. */
    private var mainFrameFailed = false
    /**
     * The page the WebView is showing is the on-device server. Written on the UI thread
     * (`onPageStarted`), read by the bridge from the JavaBridge thread: it is the gate that
     * keeps `getApiToken()` from answering anything that is not our own payload.
     */
    @Volatile
    internal var currentPageIsLoopback: Boolean = false

    /** D15: the server stops 60 s after the app goes to the background. */
    private val main = Handler(Looper.getMainLooper())
    private val stopRunnable = Runnable { stopRuntime() }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // D13: no remote debugging on a release build.
        val debuggable = (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE) != 0
        WebView.setWebContentsDebuggingEnabled(debuggable)

        runtime = PhpRuntime(applicationContext)
        buildUi()
        // Only now: `window.insetsController` dereferences the DecorView, which PhoneWindow
        // creates inside installDecor() — i.e. when setContentView() runs. Asking for it
        // before that threw a NullPointerException in onCreate and killed the app on every
        // Android 11…15 (v2.5.2, found on the emulator). buildUi() has just installed the
        // content view, so the decor and its controller are there.
        goEdgeToEdge()
        boot()
    }

    /**
     * targetSdk 35 makes every window edge-to-edge on Android 15: without this the payload's
     * own header sat under the clock and its tab bar under the gesture bar (found on the
     * first real-device run). API 30+ only — on 28/29 the window still fits the system bars
     * and the padding below would be applied twice.
     */
    private fun goEdgeToEdge() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return
        window.setDecorFitsSystemWindows(false)
        // The DecorView's own controller, never `window.insetsController`: that one goes
        // through PhoneWindow.mDecor and throws a NullPointerException (not a null result)
        // when the decor has not been installed yet.
        val controller = window.decorView.windowInsetsController ?: return
        // White payload on a light theme: dark clock/battery icons, or they disappear.
        controller.setSystemBarsAppearance(
            WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS or
                WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS,
            WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS or
                WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS)
    }

    // ── UI ─────────────────────────────────────────────────────────────────────

    private fun buildUi() {
        root = FrameLayout(this).apply {
            setBackgroundColor(Color.WHITE)
            layoutParams = ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        applySystemBarInsets(root)
        webView = WebView(this).apply {
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        status = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            setPadding(64, 64, 64, 64)
            visibility = View.GONE
            // Swallow taps while it is up: a boot or error surface must not let a touch
            // reach the WebView behind it.
            setOnClickListener { /* the surface is the only thing on screen */ }
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        statusProgress = ProgressBar(this).apply {
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT)
        }
        statusMessage = TextView(this).apply {
            gravity = Gravity.CENTER
            setTextColor(Color.parseColor("#1f2937"))
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 15f)
            setPadding(0, 48, 0, 48)
        }
        statusButtons = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER
            visibility = View.GONE
            addView(Button(this@StandaloneActivity).apply {
                text = getString(R.string.action_retry)
                setOnClickListener { boot() }
            })
            addView(Button(this@StandaloneActivity).apply {
                text = getString(R.string.action_details)
                setOnClickListener { showErrorDetailsDialog() }
            })
        }
        status.addView(statusProgress)
        status.addView(statusMessage)
        status.addView(statusButtons)
        root.addView(webView)
        root.addView(status)
        setContentView(root)
        hardenWebView()
    }

    /** D13: the WebView rules, in one place. */
    private fun hardenWebView() {
        webView.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            // The SAF picker hands the page a content:// Uri (import/export, photos).
            allowFileAccess = false
            allowContentAccess = true
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            javaScriptCanOpenWindowsAutomatically = false
            setSupportMultipleWindows(false)
            mediaPlaybackRequiresUserGesture = false
        }
        webView.addJavascriptInterface(StandaloneBridge(this, runtime), "_standaloneBridge")
        webView.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
                val uri = request.url
                if (isLoopback(uri)) return false
                // External links never navigate the WebView: they leave the app.
                openExternally(uri)
                return true
            }

            override fun shouldInterceptRequest(view: WebView, request: WebResourceRequest): WebResourceResponse? {
                // D13: no second cache layer next to the versioned payload.
                if (request.url.path.orEmpty().endsWith("/sw.js")) return blocked()
                // The bridge hands out the API token, so nothing that can *read* it may come
                // from outside the loopback origin. Remote images (product photos served by
                // OFF / Mealie) keep working: an image cannot call the bridge. `Sec-Fetch-Dest`
                // is set by Chromium; an older WebView that omits it keeps the old behaviour
                // instead of losing the photos.
                if (!isLoopback(request.url)) {
                    val destination = request.requestHeaders?.get("Sec-Fetch-Dest")?.lowercase().orEmpty()
                    if (destination in BLOCKED_REMOTE_DESTINATIONS) return blocked()
                }
                return null
            }

            override fun onPageStarted(view: WebView, url: String?, favicon: android.graphics.Bitmap?) {
                currentPageIsLoopback = url != null && isLoopback(Uri.parse(url))
            }

            override fun onPageFinished(view: WebView, url: String?) {
                // The status surface covers the WebView: when nothing hid it, «Starting
                // EverShelf…» stayed on screen above the loaded app forever (first real
                // device run). A main-frame failure keeps it — the error is the message.
                if (!mainFrameFailed) hideStatus()
            }

            override fun onReceivedError(view: WebView, request: WebResourceRequest, error: android.webkit.WebResourceError) {
                if (!request.isForMainFrame) return
                mainFrameFailed = true
                showError(getString(R.string.error_load,
                    request.url.toString(), error.description?.toString().orEmpty()), "")
            }
        }
        webView.webChromeClient = object : WebChromeClient() {
            override fun onJsAlert(view: WebView, url: String?, message: String?, result: JsResult?): Boolean {
                AlertDialog.Builder(this@StandaloneActivity)
                    .setMessage(message)
                    .setPositiveButton(android.R.string.ok) { _, _ -> result?.confirm() }
                    .setOnCancelListener { result?.cancel() }
                    .show()
                return true
            }

            override fun onJsConfirm(view: WebView, url: String?, message: String?, result: JsResult?): Boolean {
                AlertDialog.Builder(this@StandaloneActivity)
                    .setMessage(message)
                    .setPositiveButton(android.R.string.ok) { _, _ -> result?.confirm() }
                    .setNegativeButton(android.R.string.cancel) { _, _ -> result?.cancel() }
                    .setOnCancelListener { result?.cancel() }
                    .show()
                return true
            }

            override fun onJsPrompt(view: WebView, url: String?, message: String?, defaultValue: String?, result: JsPromptResult?): Boolean {
                val input = EditText(this@StandaloneActivity).apply {
                    setText(defaultValue ?: "")
                    inputType = InputType.TYPE_CLASS_TEXT
                }
                AlertDialog.Builder(this@StandaloneActivity)
                    .setMessage(message)
                    .setView(input)
                    .setPositiveButton(android.R.string.ok) { _, _ -> result?.confirm(input.text.toString()) }
                    .setNegativeButton(android.R.string.cancel) { _, _ -> result?.cancel() }
                    .setOnCancelListener { result?.cancel() }
                    .show()
                return true
            }

            override fun onShowFileChooser(view: WebView, callback: ValueCallback<Array<Uri>>?, params: FileChooserParams?): Boolean {
                filePathCallback?.onReceiveValue(null)
                filePathCallback = callback
                return try {
                    startActivityForResult(params?.createIntent() ?: Intent(Intent.ACTION_GET_CONTENT), FILE_CHOOSER_REQUEST)
                    true
                } catch (e: ActivityNotFoundException) {
                    filePathCallback = null
                    false
                }
            }

            /**
             * Barcode scanning needs the camera, SHELFY's voice input needs the microphone:
             * the page asks, we ask Android. Everything else (protected media, MIDI…) is
             * refused — the payload has no use for it.
             */
            override fun onPermissionRequest(request: PermissionRequest?) {
                if (request == null) return
                val wantsVideo = request.resources.contains(PermissionRequest.RESOURCE_VIDEO_CAPTURE)
                val wantsAudio = request.resources.contains(PermissionRequest.RESOURCE_AUDIO_CAPTURE)
                if (!wantsVideo && !wantsAudio) {
                    request.deny()
                    return
                }
                val needed = ArrayList<String>(2)
                if (wantsVideo) needed.add(Manifest.permission.CAMERA)
                if (wantsAudio) needed.add(Manifest.permission.RECORD_AUDIO)
                val missing = needed.filter {
                    checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED
                }
                if (missing.isEmpty()) {
                    request.grant(grantedResources(request))
                } else {
                    pendingPermissionRequest = request
                    requestPermissions(missing.toTypedArray(), MEDIA_PERMISSION_REQUEST)
                }
            }
        }
        webView.setDownloadListener(DownloadListener { url, _, _, _, _ -> downloadToFiles(url) })
    }

    private fun blocked(): WebResourceResponse = WebResourceResponse(
        "text/plain", "utf-8", 403, "Blocked", emptyMap(), ByteArrayInputStream(ByteArray(0)))

    private fun isLoopback(uri: Uri): Boolean =
        uri.host.let { it == "127.0.0.1" || it == "localhost" }

    /** The resources of a pending page request whose Android permission is already granted. */
    private fun grantedResources(request: PermissionRequest): Array<String> {
        val granted = ArrayList<String>(2)
        if (request.resources.contains(PermissionRequest.RESOURCE_VIDEO_CAPTURE)) {
            granted.add(PermissionRequest.RESOURCE_VIDEO_CAPTURE)
        }
        if (request.resources.contains(PermissionRequest.RESOURCE_AUDIO_CAPTURE)) {
            granted.add(PermissionRequest.RESOURCE_AUDIO_CAPTURE)
        }
        return granted.toTypedArray()
    }

    private fun openExternally(uri: Uri) {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        } catch (e: ActivityNotFoundException) {
            Toast.makeText(this, "No app can open $uri", Toast.LENGTH_SHORT).show()
        }
    }

    private fun downloadToFiles(url: String) {
        try {
            val request = DownloadManager.Request(Uri.parse(url))
                .setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, Uri.parse(url).lastPathSegment ?: "download")
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
            (getSystemService(DOWNLOAD_SERVICE) as DownloadManager).enqueue(request)
        } catch (e: Exception) {
            Toast.makeText(this, "Download failed: ${e.message}", Toast.LENGTH_LONG).show()
        }
    }

    // ── runtime lifecycle ──────────────────────────────────────────────────────

    private fun boot() {
        mainFrameFailed = false
        showBootStatus(getString(R.string.status_starting))
        Thread {
            try {
                val url = runtime.start()
                runOnUiThread {
                    invalidateWebViewCacheIfPayloadChanged()
                    webView.loadUrl(url)
                }
            } catch (e: Exception) {
                // The first alpha showed the raw exception (a path and `ENOENT`) with
                // nothing in logcat: one real phone report later this is a human message,
                // a Details dialog and a Retry button, and the cause is in the log too.
                Log.e(TAG, "PHP runtime failed to start", e)
                val details = buildString {
                    appendLine(e.javaClass.simpleName + ": " + (e.message ?: ""))
                    appendLine("ABIs: " + Build.SUPPORTED_ABIS.joinToString(", "))
                    appendLine("nativeLibraryDir: " + applicationInfo.nativeLibraryDir)
                    appendLine("filesDir: " + filesDir.absolutePath)
                    val tail = runtime.logTail(1_500)
                    if (tail.isNotBlank()) {
                        appendLine("--- php ---")
                        append(tail)
                    }
                }
                val reason = when {
                    // No libphp.so in nativeLibraryDir: a 32-bit phone, an x86 emulator
                    // without the ARM translation, or a broken install.
                    !File(applicationInfo.nativeLibraryDir, "libphp.so").isFile ->
                        getString(R.string.error_unsupported_abi,
                            Build.SUPPORTED_ABIS.joinToString(", "))
                    else -> getString(R.string.error_start, e.message ?: e.toString())
                }
                runOnUiThread { showError(reason, details) }
            }
        }.start()
    }

    /** D23: a new payload ships new `?v=` URLs, but the WebView cache is cleared anyway. */
    private fun invalidateWebViewCacheIfPayloadChanged() {
        val prefs = getSharedPreferences("standalone", MODE_PRIVATE)
        val seen = prefs.getString("payload_version", "")
        if (seen != runtime.payloadVersion) {
            webView.clearCache(true)
            prefs.edit().putString("payload_version", runtime.payloadVersion).apply()
        }
    }

    private fun stopRuntime() {
        Thread {
            try {
                runtime.stop()
            } catch (e: Exception) {
                // stopping a dead process is not an error
            }
        }.start()
    }

    /** The boot surface: spinner + one line. Hidden the moment the page has loaded. */
    private fun showBootStatus(message: String) {
        statusMessage.text = message
        statusProgress.visibility = View.VISIBLE
        statusButtons.visibility = View.GONE
        status.visibility = View.VISIBLE
    }

    private fun hideStatus() {
        status.visibility = View.GONE
    }

    /** A failure the user can act on: message, Retry, Details (message + log tail). */
    private fun showError(message: String, details: String) {
        lastErrorDetails = details
        statusMessage.text = message
        statusProgress.visibility = View.GONE
        statusButtons.visibility = View.VISIBLE
        status.visibility = View.VISIBLE
    }

    private fun showErrorDetailsDialog() {
        AlertDialog.Builder(this)
            .setTitle(R.string.action_details)
            .setMessage(lastErrorDetails.ifBlank { getString(R.string.error_no_details) })
            .setPositiveButton(android.R.string.ok, null)
            .show()
    }

    /**
     * Pad the content by the system bars (and the keyboard) on the edge-to-edge window of
     * API 35: the payload's header sat under the status bar and its tab bar under the
     * gesture bar, so the bottom row was a hair away from the back gesture.
     */
    private fun applySystemBarInsets(view: View) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return
        view.setOnApplyWindowInsetsListener { v, insets ->
            val bars = insets.getInsets(
                WindowInsets.Type.systemBars() or WindowInsets.Type.ime() or
                    WindowInsets.Type.displayCutout())
            v.setPadding(bars.left, bars.top, bars.right, bars.bottom)
            WindowInsets.CONSUMED
        }
    }

    // ── lifecycle ──────────────────────────────────────────────────────────────

    override fun onStart() {
        super.onStart()
        main.removeCallbacks(stopRunnable)
    }

    override fun onStop() {
        super.onStop()
        // D15: 60 s of grace — a phone call or a quick app switch keeps the server up.
        main.postDelayed(stopRunnable, SERVER_STOP_DELAY_MS)
    }

    override fun onRestart() {
        super.onRestart()
        if (runtime.port != 0 && runtime.apiToken.isNotEmpty()) {
            // The server is usually still alive; a dead one is restarted by boot().
            if (!isServerAlive()) boot()
        }
    }

    private fun isServerAlive(): Boolean = try {
        val connection = java.net.URL("${runtime.baseUrl}/api/ping").openConnection() as java.net.HttpURLConnection
        connection.connectTimeout = 1_000
        connection.readTimeout = 2_000
        try {
            connection.responseCode == 200
        } finally {
            connection.disconnect()
        }
    } catch (e: Exception) {
        false
    }

    override fun onDestroy() {
        main.removeCallbacks(stopRunnable)
        stopRuntime()
        webView.destroy()
        super.onDestroy()
    }

    /**
     * Back: the page decides first, the app leaves last.
     *
     * The WebView has no history of its own (the SPA moves between screens without
     * pushState), so the old `webView.canGoBack()` test never fired and a back press did
     * nothing at all — «non c'è modo per uscire dall'app». The payload answers through
     * `window.__evershelfStandaloneBack()` (`_dismissTopSurface()` in app.js): `true` when it
     * closed a dialog, a sheet or a sub-page, `false` when there was nothing to close.
     */
    @Deprecated("Activity#onBackPressed is the only API without androidx")
    override fun onBackPressed() {
        if (!::webView.isInitialized) {
            super.onBackPressed()
            return
        }
        webView.evaluateJavascript(
            "(typeof window.__evershelfStandaloneBack === 'function')" +
                " ? String(window.__evershelfStandaloneBack()) : 'false'"
        ) { result ->
            if (result?.trim('"') != "true") exitApp()
        }
    }

    /** Finish the task: the server child dies with the activity (D15). */
    private fun exitApp() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) finishAndRemoveTask() else finish()
    }

    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        if (requestCode == FILE_CHOOSER_REQUEST) {
            val callback = filePathCallback
            filePathCallback = null
            val uris: Array<Uri>? = when {
                resultCode != RESULT_OK || data == null -> null
                data.data != null -> arrayOf(data.data!!)
                data.clipData != null -> Array(data.clipData!!.itemCount) { data.clipData!!.getItemAt(it).uri }
                else -> null
            }
            callback?.onReceiveValue(uris)
            return
        }
        super.onActivityResult(requestCode, resultCode, data)
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        if (requestCode == MEDIA_PERMISSION_REQUEST) {
            val pending = pendingPermissionRequest
            pendingPermissionRequest = null
            if (pending == null) return
            // Grant only what the platform really approved: a camera denial must not hand
            // the page the microphone, and vice versa.
            val approved = permissions.filterIndexed { index, _ ->
                grantResults.getOrNull(index) == PackageManager.PERMISSION_GRANTED
            }
            val resources = grantedResources(pending).filter { resource ->
                when (resource) {
                    PermissionRequest.RESOURCE_VIDEO_CAPTURE -> Manifest.permission.CAMERA in approved
                    PermissionRequest.RESOURCE_AUDIO_CAPTURE -> Manifest.permission.RECORD_AUDIO in approved
                    else -> false
                }
            }
            if (resources.isEmpty()) pending.deny() else pending.grant(resources.toTypedArray())
            return
        }
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
    }

    companion object {
        private const val TAG = "EverShelfStandalone"
        private const val FILE_CHOOSER_REQUEST = 4101
        private const val MEDIA_PERMISSION_REQUEST = 4102
        private const val SERVER_STOP_DELAY_MS = 60_000L
        /**
         * Requests from outside the loopback origin that would be able to read the API token
         * through the bridge (a document or a script). Images, stylesheets and fonts stay
         * allowed: product photos come from OFF / Mealie.
         */
        private val BLOCKED_REMOTE_DESTINATIONS = setOf(
            "document", "iframe", "frame", "script", "worker", "sharedworker",
            "serviceworker", "embed", "object", "manifest",
        )
    }
}
