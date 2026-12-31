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
import android.os.Bundle
import android.os.Environment
import android.os.Handler
import android.os.Looper
import android.text.InputType
import android.util.TypedValue
import android.view.Gravity
import android.view.ViewGroup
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
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.TextView
import java.io.ByteArrayInputStream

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
    private lateinit var status: TextView

    private var filePathCallback: ValueCallback<Array<Uri>>? = null
    private var pendingPermissionRequest: PermissionRequest? = null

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
        boot()
    }

    // ── UI ─────────────────────────────────────────────────────────────────────

    private fun buildUi() {
        val root = FrameLayout(this).apply {
            setBackgroundColor(Color.WHITE)
            layoutParams = ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        webView = WebView(this).apply {
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        status = TextView(this).apply {
            text = "EverShelf"
            gravity = Gravity.CENTER
            setTextColor(Color.parseColor("#1f2937"))
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 14f)
            setPadding(48, 48, 48, 48)
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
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
                return null
            }

            override fun onReceivedError(view: WebView, request: WebResourceRequest, error: android.webkit.WebResourceError) {
                if (request.isForMainFrame) showStatus("Cannot load " + request.url + "\n" + error.description)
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

            /** Barcode scanning needs the camera: the page asks, we ask Android (P3). */
            override fun onPermissionRequest(request: PermissionRequest?) {
                if (request == null) return
                val wantsVideo = request.resources.contains(PermissionRequest.RESOURCE_VIDEO_CAPTURE)
                if (!wantsVideo) {
                    request.deny()
                    return
                }
                if (checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) {
                    request.grant(arrayOf(PermissionRequest.RESOURCE_VIDEO_CAPTURE))
                } else {
                    pendingPermissionRequest = request
                    requestPermissions(arrayOf(Manifest.permission.CAMERA), CAMERA_REQUEST)
                }
            }
        }
        webView.setDownloadListener(DownloadListener { url, _, _, _, _ -> downloadToFiles(url) })
    }

    private fun blocked(): WebResourceResponse = WebResourceResponse(
        "text/plain", "utf-8", 403, "Blocked", emptyMap(), ByteArrayInputStream(ByteArray(0)))

    private fun isLoopback(uri: Uri): Boolean =
        uri.host.let { it == "127.0.0.1" || it == "localhost" }

    private fun openExternally(uri: Uri) {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        } catch (e: ActivityNotFoundException) {
            status.text = "No app can open $uri"
        }
    }

    private fun downloadToFiles(url: String) {
        try {
            val request = DownloadManager.Request(Uri.parse(url))
                .setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, Uri.parse(url).lastPathSegment ?: "download")
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
            (getSystemService(DOWNLOAD_SERVICE) as DownloadManager).enqueue(request)
        } catch (e: Exception) {
            status.text = "Download failed: ${e.message}"
        }
    }

    // ── runtime lifecycle ──────────────────────────────────────────────────────

    private fun boot() {
        showStatus("Starting EverShelf…")
        Thread {
            try {
                val url = runtime.start()
                runOnUiThread {
                    invalidateWebViewCacheIfPayloadChanged()
                    webView.loadUrl(url)
                }
            } catch (e: Exception) {
                runOnUiThread { showStatus("EverShelf could not start.\n\n" + (e.message ?: e.toString())) }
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

    private fun showStatus(message: String) {
        status.text = message
        status.visibility = android.view.View.VISIBLE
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

    @Deprecated("Activity#onBackPressed is the only API without androidx")
    override fun onBackPressed() {
        if (::webView.isInitialized && webView.canGoBack()) {
            webView.goBack()
        } else {
            super.onBackPressed()
        }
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
        if (requestCode == CAMERA_REQUEST) {
            val pending = pendingPermissionRequest
            pendingPermissionRequest = null
            val granted = grantResults.isNotEmpty() && grantResults[0] == PackageManager.PERMISSION_GRANTED
            if (pending != null) {
                if (granted) pending.grant(arrayOf(PermissionRequest.RESOURCE_VIDEO_CAPTURE)) else pending.deny()
            }
            return
        }
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
    }

    companion object {
        private const val FILE_CHOOSER_REQUEST = 4101
        private const val CAMERA_REQUEST = 4102
        private const val SERVER_STOP_DELAY_MS = 60_000L
    }
}
