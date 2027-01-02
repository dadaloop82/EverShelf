package it.dadaloop.evershelf.standalone

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.content.pm.PackageManager
import android.content.res.ColorStateList
import android.content.res.Configuration
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.media.AudioManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import android.speech.tts.Voice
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
import android.webkit.RenderProcessGoneDetail
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import java.io.ByteArrayInputStream
import java.io.File
import java.util.Locale
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicReference
import org.json.JSONObject

/**
 * The one screen of the standalone app (todo/STANDALONE-APP-PLAN.md P2-T3).
 *
 * A hardened WebView over the PHP runtime on 127.0.0.1. No appcompat, no material, no
 * layout XML: the UI is the payload, the activity only gives it a window and the D12
 * bridge.
 *
 * Before the first frame of that payload there is the boot surface (2.6.0): a branded
 * emerald screen that names what the app is doing — requirements of this device, app
 * update, EverShelf update, the phone's own AI, PHP engine, interface — with the version,
 * the build date and the project link. It covers the WebView, so it MUST be hidden when the
 * page is in.
 */
class StandaloneActivity : Activity() {

    private lateinit var runtime: PhpRuntime
    private lateinit var localAi: LocalAi
    /**
     * v2.8.2: the phone SPEAKS. Until now this shell had no TTS at all, so on a standalone
     * phone `_nativeTtsBridge()` found nothing and SHELFY, the cooking steps and the spoken
     * short replies fell through to `window.speechSynthesis` — which the hardened WebView
     * does not have. Same contract as the kiosk: `speak(text, rate, pitch)`, `stopSpeech()`,
     * `isTtsReady()` plus the two JS globals the Settings test listens on.
     */
    private var tts: TextToSpeech? = null
    private var ttsReady = false
    /** v2.8.2: local notifications (plan D17 / P3-T2). On by default, switchable in Settings. */
    private val notifications by lazy { LocalNotifications(applicationContext) }
    /** The Android 13+ notification permission was already asked in this session. */
    private var notificationPermissionAsked = false
    private lateinit var webView: WebView
    private lateinit var root: FrameLayout
    /** The boot/error surface. It covers the WebView, so it MUST be hidden on page load. */
    private lateinit var splash: ScrollView
    /** The six rows of the boot checklist (hidden while a failure is on screen). */
    private lateinit var stepsBox: LinearLayout
    private lateinit var errorBox: LinearLayout
    private lateinit var errorMessage: TextView
    private lateinit var errorButtons: LinearLayout

    private lateinit var stepRequirements: SplashStep
    private lateinit var stepAppUpdate: SplashStep
    private lateinit var stepEvershelf: SplashStep
    private lateinit var stepLocalAi: SplashStep
    private lateinit var stepRuntime: SplashStep
    private lateinit var stepUi: SplashStep

    /** When the splash appeared: the payload's own preloader needs a beat, not a flash. */
    private var splashShownAt = 0L
    /** The boot dialog on screen, if any (dismissed in onDestroy so it cannot leak). */
    private var bootDialog: AlertDialog? = null
    /** An APK that is verified and only waits for the «install unknown apps» grant. */
    private var pendingInstall: File? = null
    private var pendingInstallVersion: String = ""

    private var filePathCallback: ValueCallback<Array<Uri>>? = null
    private var pendingPermissionRequest: PermissionRequest? = null
    /** Last boot failure (message + log tail), shown again by the «Details» button. */
    private var lastErrorDetails: String = ""
    /** A failed main-frame load must keep the error surface instead of hiding it. */
    private var mainFrameFailed = false
    /** Wall-clock of the renderer restarts, for the backoff below (a restart loop is worse). */
    private val rendererRestarts = mutableListOf<Long>()
    /** D15: the server stops 60 s after the app goes to the background. */
    private val main = Handler(Looper.getMainLooper())
    private val stopRunnable = Runnable { stopRuntime() }

    /** v2.7.5: why the previous session ended, as JSON — `""` when there is nothing to say. */
    private var lastRestartReport = ""
    /** The page URL the WebView is on: a rebuilt WebView reloads it (v2.7.5). */
    private var lastPageUrl = ""
    /** v2.7.5: the configuration change that asked for a rebuild, when one did. */
    private var lastConfigChange = ""
    /** Why THIS instance is going away (`renderer`, `exit`), set before the end is written. */
    private var endKind = ""
    private var endDetail = ""
    /** v2.7.5: a heartbeat for the ledger — a kill leaves no `onDestroy()` behind. */
    private val heartbeat = object : Runnable {
        override fun run() {
            RestartLedger.foreground(applicationContext)
            main.postDelayed(this, HEARTBEAT_MS)
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // v2.7.4: a recreation is indistinguishable from a restart for the household, and
        // until now nothing recorded WHICH one it was. One line per creation says whether the
        // activity came back from a saved state, and the configuration change that caused it
        // is logged by `onConfigurationChanged()` — the manifest declares every change, so
        // this line appearing after a key press means the list is missing one.
        Log.i(TAG, "create saved=${savedInstanceState != null}" +
            " renderer-restarts=${rendererRestarts.size}")
        // v2.7.5: the phone answers «why did it restart» by itself. The ledger survives a
        // process death (SharedPreferences) and the payload paints the answer as a strip
        // (`StandaloneBridge.lastRestart()`), because logcat is not a household tool.
        RestartLedger.installCrashRecorder(applicationContext)
        lastRestartReport = RestartLedger.boot(applicationContext)
        if (lastRestartReport.isNotEmpty()) Log.i(TAG, "previous session ended: $lastRestartReport")
        // D13: no remote debugging on a release build.
        val debuggable = (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE) != 0
        WebView.setWebContentsDebuggingEnabled(debuggable)

        runtime = PhpRuntime(applicationContext)
        localAi = LocalAi(applicationContext, runtime)
        // v2.7.2: the shell may have asked about the model on a previous boot — the payload
        // reads the answer as `status().asked` and does not ask the same thing again.
        localAi.bootAsked = localAiAsked()
        // v2.8.2: the voice and the notification channel exist before the payload does — the
        // WebView asks for TTS as soon as it paints (SHELFY greets, the timer speaks).
        initTts()
        notifications.ensureChannel()
        buildUi()
        // Only now: `window.insetsController` dereferences the DecorView, which PhoneWindow
        // creates inside installDecor() — i.e. when setContentView() runs. Asking for it
        // before that threw a NullPointerException in onCreate and killed the app on every
        // Android 11…15 (v2.5.2, found on the emulator). buildUi() has just installed the
        // content view, so the decor and its controller are there.
        goEdgeToEdge()
        // v2.6.2: the first question of this install is the language — before the boot
        // surface, before the payload. A phone whose system locale EverShelf does not
        // speak used to start in English and stay there. Asked while the shell has no
        // remembered choice: once on a fresh install, and once on the upgrade that
        // introduced the question (2.6.0/2.6.1 never stored one).
        if (savedLanguage().isEmpty()) showLanguagePicker() else boot()
    }

    /**
     * The household's language, applied to the native surfaces (the boot surface, the picker,
     * the error screen) through `attachBaseContext()`: without it the phone answered in the
     * system locale while the payload answered in APP_LANG, and the app spoke two languages
     * on the way in. Nothing saved yet — the very first boot — keeps the system locale, which
     * is the right guess before anybody has been asked.
     */
    override fun attachBaseContext(newBase: Context) {
        val saved = newBase.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
            .getString(KEY_LANG, null)
        if (saved.isNullOrEmpty()) {
            super.attachBaseContext(newBase)
            return
        }
        val config = Configuration(newBase.resources.configuration)
        config.setLocale(Locale.forLanguageTag(saved))
        super.attachBaseContext(newBase.createConfigurationContext(config))
    }

    /** The shell's copy of the household's language (the payload keeps its own, in `.env`). */
    internal fun rememberLanguage(code: String) {
        getSharedPreferences(PREFS, MODE_PRIVATE).edit().putString(KEY_LANG, code).apply()
    }

    /** internal: StandaloneBridge.getAppLanguage() reads it too (v2.6.3). */
    internal fun savedLanguage(): String =
        getSharedPreferences(PREFS, MODE_PRIVATE).getString(KEY_LANG, "").orEmpty()

    /**
     * targetSdk 35 makes every window edge-to-edge on Android 15: without this the payload's
     * own header sat under the clock and its tab bar under the gesture bar (found on the
     * first real-device run). API 30+ only — on 28/29 the window still fits the system bars
     * and the padding below would be applied twice.
     */
    private fun goEdgeToEdge() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            window.setDecorFitsSystemWindows(false)
        }
        // The splash is emerald with white text: light icons until the page is in.
        applySystemBarAppearance(lightPage = false)
    }

    /**
     * White icons while the emerald splash is up, dark ones once the payload (a light page)
     * is on screen — from 2.6.0 the two surfaces live in the same window.
     */
    @Suppress("DEPRECATION")
    private fun applySystemBarAppearance(lightPage: Boolean) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            // The DecorView's own controller, never `window.insetsController`: that one goes
            // through PhoneWindow.mDecor and throws a NullPointerException (not a null
            // result) when the decor has not been installed yet (v2.5.3).
            val controller = window.decorView.windowInsetsController ?: return
            val mask = WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS or
                WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS
            controller.setSystemBarsAppearance(if (lightPage) mask else 0, mask)
            return
        }
        // API 28/29: the window still fits the system bars, so their colour is ours to set
        // (API 35 ignores them: the window draws behind the bars there).
        window.statusBarColor = getColor(if (lightPage) R.color.page_background else R.color.splash_mid)
        window.navigationBarColor = getColor(if (lightPage) R.color.page_background else R.color.splash_bottom)
        window.decorView.systemUiVisibility =
            if (lightPage) View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR else 0
    }

    // ── UI ─────────────────────────────────────────────────────────────────────

    private fun buildUi() {
        root = FrameLayout(this).apply {
            setBackgroundColor(getColor(R.color.page_background))
            layoutParams = ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        applySystemBarInsets(root)
        webView = WebView(this).apply {
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        }
        splash = buildSplash()
        root.addView(webView)
        root.addView(splash)
        setContentView(root)
        hardenWebView()
    }

    // ── the language picker (first boot only, v2.6.2) ──────────────────────────

    /**
     * The first question of a new install: which language EverShelf speaks.
     *
     * Why it exists: the shell filled `__APP_LANG__` from the device locale and the payload
     * read `navigator.language` — on a phone whose locale is not one of the seven the two
     * both fell back to English, and the only way to Italian was buried in Settings. The
     * names are written in their own language: a picker that can only be read by somebody
     * who already speaks it is not a picker.
     *
     * It runs once per install: the shell remembers the answer (`app_lang`) and never asks
     * again, so an upgrade from 2.6.0/2.6.1 — which stored no choice — is asked exactly
     * once, with the language it was already using pre-selected. The choice is stored
     * twice: `app_lang` in the shell's preferences (the native surfaces read it in
     * `attachBaseContext`) and `APP_LANG` in the phone's `.env` — where the server reads it
     * (evershelfEffectiveLang) and where `StandaloneBridge.getAppLanguage()` hands it back
     * to the page.
     */
    private fun showLanguagePicker() {
        root.addView(buildLanguagePicker())
        applySystemBarAppearance(lightPage = false)
    }

    private fun buildLanguagePicker(): ScrollView {
        val content = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(28), dp(40), dp(28), dp(28))
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
        }

        val badge = FrameLayout(this).apply {
            background = rounded(Color.WHITE, 30)
            elevation = dp(6).toFloat()
            layoutParams = LinearLayout.LayoutParams(dp(100), dp(100))
        }
        badge.addView(ImageView(this).apply {
            setImageResource(R.drawable.splash_logo)
            scaleType = ImageView.ScaleType.FIT_CENTER
            layoutParams = FrameLayout.LayoutParams(dp(84), dp(84), Gravity.CENTER)
        })
        content.addView(badge)
        content.addView(label(getString(R.string.app_name), 30f, getColor(R.color.splash_text), Typeface.BOLD)
            .apply {
                letterSpacing = 0.03f
                setPadding(0, dp(14), 0, 0)
            })
        content.addView(label(getString(R.string.language_title), 15f, getColor(R.color.splash_text)).apply {
            gravity = Gravity.CENTER
            setPadding(0, dp(18), 0, 0)
        })
        content.addView(label(getString(R.string.language_hint), 12f,
            getColor(R.color.splash_text_soft)).apply {
            gravity = Gravity.CENTER
            setPadding(0, dp(6), 0, 0)
        })

        // The language this install is already using is pre-selected — APP_LANG of the
        // phone's `.env` (an upgrade) or, on a fresh install, the device locale.
        val fromEnv = runtime.envValue("APP_LANG").lowercase(Locale.ROOT)
        val current = if (fromEnv in StandaloneBridge.SUPPORTED_LANGUAGES) fromEnv else runtime.deviceLanguage()
        for ((index, entry) in LANGUAGE_NAMES.withIndex()) {
            val code = entry.first
            val name = entry.second
            val chosen = code == current
            content.addView(pill(if (chosen) "$name  ✓" else name, primary = chosen) {
                runtime.preferredLanguage = code
                // An upgraded install already has its `.env`: write the line in place. A
                // fresh one has none yet and gets it from ensureEnv(preferredLanguage).
                runtime.setEnvValue("APP_LANG", code)
                rememberLanguage(code)
                // attachBaseContext() re-reads the preference: the boot surface that follows
                // is drawn in the language just picked, not in the previous one.
                recreate()
            }.apply {
                gravity = Gravity.CENTER
                layoutParams = LinearLayout.LayoutParams(
                    ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                    .apply { topMargin = dp(if (index == 0) 24 else 8) }
            })
        }

        return ScrollView(this).apply {
            isFillViewport = true
            // Swallow taps: the picker is the only thing on screen until it is answered.
            setOnClickListener { /* nothing behind it is reachable */ }
            isVerticalScrollBarEnabled = false
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, intArrayOf(
                getColor(R.color.splash_top), getColor(R.color.splash_mid), getColor(R.color.splash_bottom)))
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            addView(content)
        }
    }

    // ── the boot surface ───────────────────────────────────────────────────────

    /**
     * The emerald screen of 2.6.0: brand, version and build date, the six steps the app
     * goes through, the project link — and, when something fails, the error with its two
     * buttons in the same place (no second screen, no white flash).
     *
     * A ScrollView because a phone in landscape is shorter than this content, and because
     * an error message is a paragraph.
     */
    private fun buildSplash(): ScrollView {
        val content = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(28), dp(30), dp(28), dp(22))
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
        }

        // The badge: the launcher icon in a white rounded square — the same green-on-white
        // pair the phone shows on its home screen.
        val badge = FrameLayout(this).apply {
            background = rounded(Color.WHITE, 30)
            elevation = dp(6).toFloat()
            layoutParams = LinearLayout.LayoutParams(dp(100), dp(100))
        }
        badge.addView(ImageView(this).apply {
            setImageResource(R.drawable.splash_logo)
            scaleType = ImageView.ScaleType.FIT_CENTER
            layoutParams = FrameLayout.LayoutParams(dp(84), dp(84), Gravity.CENTER)
        })
        content.addView(badge)

        content.addView(label(getString(R.string.app_name), 30f, getColor(R.color.splash_text), Typeface.BOLD).apply {
            letterSpacing = 0.03f
            setPadding(0, dp(14), 0, 0)
        })
        content.addView(label(getString(R.string.splash_tagline), 13f, getColor(R.color.splash_text_soft)).apply {
            setPadding(0, dp(2), 0, 0)
        })

        // Version + build date: the two things a bug report always needs and nobody finds
        // on a phone.
        val payload = AppInfo.payload(this)
        content.addView(TextView(this).apply {
            text = getString(R.string.splash_version_chip,
                AppInfo.versionName(this@StandaloneActivity), AppInfo.versionCode(this@StandaloneActivity))
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 12.5f)
            setTextColor(getColor(R.color.splash_text))
            setTypeface(typeface, Typeface.BOLD)
            setPadding(dp(14), dp(5), dp(14), dp(5))
            background = rounded(getColor(R.color.splash_pill), 999)
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { topMargin = dp(16) }
        })
        val buildDate = AppInfo.formatBuildDate(payload?.builtAt)
        content.addView(label(
            if (buildDate != null) getString(R.string.splash_build_date, buildDate)
            else getString(R.string.splash_build_date_unknown),
            11.5f, getColor(R.color.splash_text_faint)).apply { setPadding(0, dp(7), 0, 0) })
        if (!payload?.commit.isNullOrEmpty()) {
            // Inside the check Kotlin knows the payload is there: the ?. would be noise.
            content.addView(label(
                getString(R.string.splash_build_commit, payload.commit.orEmpty().take(8)),
                11f, getColor(R.color.splash_text_faint)).apply { setPadding(0, dp(2), 0, 0) })
        }

        // The checklist: six rows that fill in as the boot goes on.
        stepsBox = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { topMargin = dp(24) }
        }
        stepRequirements = SplashStep(R.string.splash_step_requirements)
        stepAppUpdate = SplashStep(R.string.splash_step_app_update)
        stepEvershelf = SplashStep(R.string.splash_step_evershelf_update)
        stepLocalAi = SplashStep(R.string.splash_step_local_ai)
        stepRuntime = SplashStep(R.string.splash_step_runtime)
        stepUi = SplashStep(R.string.splash_step_ui)
        listOf(stepRequirements, stepAppUpdate, stepEvershelf, stepLocalAi, stepRuntime, stepUi)
            .forEach { stepsBox.addView(it.row) }
        content.addView(stepsBox)

        // The failure surface lives in the same place as the checklist: it replaces it.
        errorBox = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            visibility = View.GONE
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { topMargin = dp(28) }
        }
        errorMessage = label("", 14f, getColor(R.color.splash_text)).apply {
            gravity = Gravity.CENTER
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
        }
        errorButtons = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER
            setPadding(0, dp(18), 0, 0)
        }
        errorButtons.addView(pill(getString(R.string.action_retry), primary = true) { boot() })
        errorButtons.addView(pill(getString(R.string.action_details), primary = false) { showErrorDetailsDialog() }
            .apply {
                // A View's layoutParams is null until it is attached: set them here, not after.
                layoutParams = LinearLayout.LayoutParams(
                    ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                    .apply { leftMargin = dp(10) }
            })
        errorBox.addView(errorMessage)
        errorBox.addView(errorButtons)
        content.addView(errorBox)

        // The footer: where the project lives, who writes it, what it costs.
        val footer = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { topMargin = dp(24) }
        }
        footer.addView(label(getString(R.string.splash_repo_link), 12.5f, getColor(R.color.splash_text)).apply {
            paintFlags = paintFlags or android.graphics.Paint.UNDERLINE_TEXT_FLAG
            setOnClickListener { openExternally(Uri.parse(AppInfo.REPO_URL)) }
        })
        footer.addView(label(getString(R.string.splash_author, AppInfo.AUTHOR), 11.5f,
            getColor(R.color.splash_text_soft)).apply { setPadding(0, dp(4), 0, 0) })
        footer.addView(label(getString(R.string.splash_free), 11f,
            getColor(R.color.splash_text_faint)).apply { setPadding(0, dp(2), 0, 0) })
        footer.addView(label(getString(R.string.splash_powered), 11f,
            getColor(R.color.splash_text_faint)).apply { setPadding(0, dp(2), 0, 0) })
        content.addView(footer)

        return ScrollView(this).apply {
            isFillViewport = true
            // Swallow taps while it is up: the boot surface must not let a touch through to
            // the WebView behind it.
            setOnClickListener { /* the surface is the only thing on screen */ }
            isVerticalScrollBarEnabled = false
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, intArrayOf(
                getColor(R.color.splash_top), getColor(R.color.splash_mid), getColor(R.color.splash_bottom)))
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            addView(content)
        }
    }

    // ── small view helpers (this app has no layout XML) ────────────────────────

    /** dp → px. */
    private fun dp(value: Int): Int = (value * resources.displayMetrics.density).toInt()

    /** A rounded rectangle: the version pill, the badge, the buttons. */
    private fun rounded(fill: Int, radiusDp: Int, strokeColor: Int? = null, strokeDp: Int = 1): GradientDrawable =
        GradientDrawable().apply {
            shape = GradientDrawable.RECTANGLE
            setColor(fill)
            cornerRadius = dp(radiusDp).toFloat()
            if (strokeColor != null) setStroke(dp(strokeDp), strokeColor)
        }

    /** A one-line text view on the splash. */
    private fun label(text: String, sizeSp: Float, color: Int, style: Int = Typeface.NORMAL): TextView =
        TextView(this).apply {
            this.text = text
            setTextSize(TypedValue.COMPLEX_UNIT_SP, sizeSp)
            setTextColor(color)
            setTypeface(typeface, style)
        }

    /** Retry / Details: a white pill and an outlined one, the only two buttons of the splash. */
    private fun pill(caption: String, primary: Boolean, onClick: () -> Unit): TextView =
        TextView(this).apply {
            text = caption
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 13.5f)
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(if (primary) getColor(R.color.splash_cta_text) else Color.WHITE)
            setPadding(dp(20), dp(11), dp(20), dp(11))
            background = if (primary) rounded(Color.WHITE, 999)
            else rounded(Color.TRANSPARENT, 999, strokeColor = Color.WHITE, strokeDp = 2)
            isClickable = true
            setOnClickListener { onClick() }
        }

    /**
     * One row of the boot checklist: a mark in a fixed 22dp slot, the label, and the outcome
     * on the right. The height never changes — the slot swaps the dot for a spinner in
     * place, so the list does not jump while it fills in.
     *
     * Every state function posts itself to the main thread: the boot runs on a worker and
     * the call sites stay readable.
     */
    private inner class SplashStep(labelRes: Int) {
        val row: LinearLayout = LinearLayout(this@StandaloneActivity).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            setPadding(0, dp(7), 0, dp(7))
        }
        private val mark: TextView
        private val spinner: ProgressBar
        private val detail: TextView

        init {
            val slot = FrameLayout(this@StandaloneActivity).apply {
                layoutParams = LinearLayout.LayoutParams(dp(22), dp(22))
            }
            mark = TextView(this@StandaloneActivity).apply {
                gravity = Gravity.CENTER
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 14f)
                text = "•"
                setTextColor(getColor(R.color.splash_text_faint))
                layoutParams = FrameLayout.LayoutParams(
                    ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            }
            spinner = ProgressBar(this@StandaloneActivity, null, android.R.attr.progressBarStyleSmall).apply {
                visibility = View.GONE
                indeterminateTintList = ColorStateList.valueOf(Color.WHITE)
                layoutParams = FrameLayout.LayoutParams(dp(16), dp(16), Gravity.CENTER)
            }
            slot.addView(mark)
            slot.addView(spinner)
            detail = label("", 12f, getColor(R.color.splash_text_soft)).apply {
                gravity = Gravity.END
                setPadding(dp(8), 0, 0, 0)
            }
            row.addView(slot)
            row.addView(label(getString(labelRes), 14f, getColor(R.color.splash_text)).apply {
                layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                    .apply { leftMargin = dp(10) }
            })
            row.addView(detail)
        }

        /** Not reached yet: a dim dot. */
        fun pending(text: String = "") = state("•", getColor(R.color.splash_text_faint),
            spinning = false, text, getColor(R.color.splash_text_soft), null)

        /** Running: the spinner in the slot — this is where the boot is waiting. */
        fun active(text: String = "") = state(null, 0,
            spinning = true, text, getColor(R.color.splash_text), null)

        /** Done: the tick and, on the right, what came of it. */
        fun done(text: String = "") = state("✓", getColor(R.color.splash_ok),
            spinning = false, text, getColor(R.color.splash_text_soft), null)

        /** A fact, not a pass — «up to date», «no connection». [onClick] opens the changelog. */
        fun note(text: String, onClick: (() -> Unit)? = null) = state("•", getColor(R.color.splash_text),
            spinning = false, text, getColor(R.color.splash_text), onClick)

        /** A step that could not complete: red cross and the reason. */
        fun failed(text: String) = state("✕", getColor(R.color.splash_fail),
            spinning = false, text, getColor(R.color.splash_fail), null)

        private fun state(
            markText: String?,
            markColor: Int,
            spinning: Boolean,
            detailText: String,
            detailColor: Int,
            onClick: (() -> Unit)?,
        ) = runOnUiThread {
            if (markText != null) {
                mark.text = markText
                mark.setTextColor(markColor)
                mark.visibility = View.VISIBLE
            } else {
                mark.visibility = View.GONE
            }
            spinner.visibility = if (spinning) View.VISIBLE else View.GONE
            detail.text = detailText
            detail.setTextColor(detailColor)
            row.isClickable = onClick != null
            // The parameter is a plain () -> Unit: setOnClickListener wants a View.
            row.setOnClickListener(View.OnClickListener { onClick?.invoke() })
        }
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
        webView.addJavascriptInterface(StandaloneBridge(this, runtime, localAi), "_standaloneBridge")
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
                // The app is the loopback origin and nothing else: a page from the internet
                // must not load inside the WebView (it could call the bridge, or read the
                // household's pantry off the local API). Remote images (product photos served
                // by OFF / Mealie) keep working: an image cannot run script. `Sec-Fetch-Dest`
                // is set by Chromium; an older WebView that omits it keeps the old behaviour
                // instead of losing the photos.
                if (!isLoopback(request.url)) {
                    val destination = request.requestHeaders?.get("Sec-Fetch-Dest")?.lowercase().orEmpty()
                    if (destination in BLOCKED_REMOTE_DESTINATIONS) return blocked()
                }
                return null
            }

            override fun onPageFinished(view: WebView, url: String?) {
                // The boot surface covers the WebView: when nothing hid it, «Starting
                // EverShelf…» stayed on screen above the loaded app forever (first real
                // device run). A main-frame failure keeps it — the error is the message.
                if (!mainFrameFailed) hideSplash()
                // v2.8.2: the page is up — arm the notifications (and ask the permission once).
                if (!mainFrameFailed) ensureNotificationsBoot()
            }

            override fun onReceivedError(view: WebView, request: WebResourceRequest, error: android.webkit.WebResourceError) {
                if (!request.isForMainFrame) return
                mainFrameFailed = true
                showError(getString(R.string.error_load,
                    request.url.toString(), error.description?.toString().orEmpty()), "")
            }

            /**
             * The WebView renderer died — out of memory, or a crash inside Chromium.
             *
             * Android **kills the whole process** when a renderer is gone and the app does not
             * answer here: the household taps SHELFY, the phone's WebView loses its renderer
             * (the SHELFY sheet is a full-screen `backdrop-filter` over a page of photos, the
             * heaviest paint in the app) and the app disappears. That is the kiosk's old
             * `renderer-killed-oom` story (KioskActivity.kt handles it since 1.7.x); the phone
             * had no handler at all.
             *
             * Answering `true` keeps the process alive and rebuilds the page on a fresh WebView.
             * Three restarts in ten minutes is a loop, not a hiccup: the next one waits 20 s.
             *
             * v2.7.5: on the phone the rebuild happens IN this Activity
             * ([rebuildWebViewAfterRendererDeath]). `recreate()` — what the wall does — is a
             * full app restart here: `onDestroy()` stops the PHP server, the boot surface with
             * its checklist and its two network checks comes back, and the household reads
             * exactly what they reported, «l'app si riavvia». The renderer is gone, so the
             * WebView cannot be reused; the Activity, the runtime and the URL all survive.
             */
            override fun onRenderProcessGone(view: WebView?, detail: RenderProcessGoneDetail?): Boolean {
                val crashed = detail?.didCrash() ?: true
                val priority = detail?.rendererPriorityAtExit() ?: -1
                val now = System.currentTimeMillis()
                rendererRestarts.removeAll { now - it > 10 * 60 * 1000 }
                rendererRestarts.add(now)
                val throttled = rendererRestarts.size >= 3
                val delay = if (throttled) 20_000L else 600L
                endKind = "renderer"
                endDetail = "crashed=$crashed priority=$priority" +
                    " restarts10min=${rendererRestarts.size}"
                Log.w(TAG, "renderer ${if (crashed) "crashed" else "killed (OOM)"}" +
                    " priority=$priority restarts10min=${rendererRestarts.size} restart_in=${delay}ms")
                main.postDelayed({ rebuildWebViewAfterRendererDeath() }, delay)
                return true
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
                    denySafely(request)
                    return
                }
                val needed = ArrayList<String>(2)
                if (wantsVideo) needed.add(Manifest.permission.CAMERA)
                if (wantsAudio) needed.add(Manifest.permission.RECORD_AUDIO)
                val missing = needed.filter {
                    checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED
                }
                if (missing.isEmpty()) {
                    grantSafely(request, grantedResources(request))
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

    /**
     * Hand the page its answer — unless the page is gone.
     *
     * `grant()` and `deny()` on a `PermissionRequest` whose page has navigated or whose
     * renderer was restarted throw `IllegalStateException` **on the main thread**, and an
     * exception on the main thread ends the process: the app disappeared the instant SHELFY
     * asked for the microphone. The kiosk guards the same two calls for the same reason
     * (KioskActivity.kt, `permission-grant-stale`).
     */
    private fun grantSafely(request: PermissionRequest, resources: Array<String>) {
        try {
            request.grant(resources)
        } catch (e: Exception) {
            Log.w(TAG, "permission grant refused: ${e.message}")
        }
    }

    private fun denySafely(request: PermissionRequest) {
        try {
            request.deny()
        } catch (e: Exception) {
            Log.w(TAG, "permission deny refused: ${e.message}")
        }
    }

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

    /**
     * Leave the app for a URL: the phone's browser, the way every other Android app does it.
     *
     * No `FLAG_ACTIVITY_NEW_TASK`: that launched the browser as a task of its own, so coming
     * back meant passing through the launcher and the activity could be rebuilt from scratch
     * (the «Donate» button appeared to restart the app, v2.6.1). Called from the bridge
     * (`openExternal`), from a link the page cannot open itself, and from the project link
     * of the boot surface.
     */
    internal fun openExternally(uri: Uri) {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri))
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
        lastErrorDetails = ""
        splashShownAt = SystemClock.uptimeMillis()
        // The language picked in the shell (if any) is what the first `.env` gets.
        runtime.preferredLanguage = savedLanguage()
        resetSplash()
        applySystemBarAppearance(lightPage = false)
        Thread {
            try {
                runBootSequence()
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

    /**
     * The boot, in the order the splash lists it: can this device run EverShelf, is there a
     * newer APK, is there a newer EverShelf, can this phone run the model, then the PHP
     * runtime and the page.
     *
     * Runs on a worker thread. The two update checks are the only blocking network calls the
     * app makes outside the WebView, and each carries its own timeout (see UpdateChecker).
     * A newer APK ENDS the boot here (v2.7.2): everything after this point belongs to the
     * version that is about to be replaced.
     */
    private fun runBootSequence() {
        // 1 — the device.
        val checks = BootChecks.run(applicationContext)
        val failed = checks.filter { !it.ok && it.blocking }
        if (failed.isNotEmpty()) {
            val details = checks.joinToString("\n") { r ->
                (if (r.ok) "ok   " else "FAIL ") + getString(r.label) +
                    (if (r.detail.isBlank()) "" else " " + r.detail)
            }
            Log.e(TAG, "boot checks failed:\n$details")
            val lines = failed.joinToString("\n") { "• " + getString(it.label) +
                (if (it.detail.isBlank()) "" else " — " + it.detail) }
            showError(getString(R.string.splash_requirements_title) + "\n\n" + lines, details)
            return
        }
        stepRequirements.done(getString(R.string.splash_checks_ok, checks.size))

        val online = BootChecks.isOnline(applicationContext)
        val versionName = AppInfo.versionName(applicationContext)
        val versionCode = AppInfo.versionCode(applicationContext)
        val payloadVersion = AppInfo.payload(applicationContext)?.version.orEmpty()

        // 2 — a newer APK on GitHub (it carries the payload with it, D19).
        val release = if (online) {
            stepAppUpdate.active()
            try { UpdateChecker.checkApp(versionName, versionCode) } catch (e: Exception) { null }
        } else {
            null
        }
        if (!online) {
            stepAppUpdate.note(getString(R.string.splash_offline))
        } else if (release == null) {
            stepAppUpdate.done(getString(R.string.splash_up_to_date))
        } else {
            stepAppUpdate.note(getString(R.string.splash_update_available, release.version))
            val message = buildString {
                append(getString(R.string.update_current, versionName, versionCode,
                    release.version, release.versionCode))
                append("\n\n")
                append(release.changelog.ifBlank { getString(R.string.update_no_changelog) })
            }
            // v2.7.2 — the boot STOPS here. It used to go on while the installer was about to
            // replace this very process: the PHP runtime unpacked and started, the page
            // loaded, and the system dialog then killed the app in the middle of it; «Più
            // tardi» left the phone on an old payload with the update forgotten. A phone
            // cannot be two versions at once: from here the install is the only way forward.
            val install = askOnUi(
                getString(R.string.update_title, release.version), message,
                getString(R.string.update_install), getString(R.string.update_exit))
            if (!install) {
                // «Chiudi l'app»: not now means not this boot — nothing of the old payload
                // starts, and the next launch asks again.
                runOnUiThread { exitApp() }
                return
            }
            val failure = applyUpdate(release)
            if (failure != null) showError(failure, updateDetails(release))
            else haltForUpdate(release)
            return
        }

        // 3 — a newer EverShelf than the payload inside this APK: the phone cannot install
        // it on its own, but «your app is old» must not be a silent dead end.
        val webRelease = if (online && payloadVersion.isNotEmpty()) {
            stepEvershelf.active()
            try { UpdateChecker.checkWeb(payloadVersion) } catch (e: Exception) { null }
        } else {
            null
        }
        if (!online) {
            stepEvershelf.note(getString(R.string.splash_offline))
        } else if (webRelease == null) {
            stepEvershelf.done(getString(R.string.splash_up_to_date))
        } else if (release != null) {
            stepEvershelf.done(getString(R.string.splash_web_pending_apk, webRelease.version))
        } else {
            stepEvershelf.note(getString(R.string.splash_web_pending, webRelease.version)) {
                showChangelog(webRelease)
            }
        }

        // 3b — the phone's own AI (v2.7.2): the check of what this device can run and, on a
        // phone that can run it, the one question — here, before the payload exists, where
        // the shell knows the answer. The page asks the same thing after its preloader
        // (`localAiOfferOnBoot`); the shell publishes its answer as `status().asked` and the
        // page stands down, so the household is asked once.
        localAiBootStep()

        // 4 — the PHP runtime: unpack the payload, serve it, wait for the first answer.
        stepRuntime.active(getString(R.string.splash_runtime_prepare))
        val url = runtime.start { step ->
            stepRuntime.active(when (step) {
                PhpRuntime.BootStep.PREPARE -> getString(R.string.splash_runtime_prepare)
                PhpRuntime.BootStep.EXTRACT -> getString(R.string.splash_runtime_extract)
                PhpRuntime.BootStep.SERVER -> getString(R.string.splash_runtime_server)
                PhpRuntime.BootStep.PING -> getString(R.string.splash_runtime_wait)
            })
        }
        stepRuntime.done(getString(R.string.splash_runtime_ready))

        // 4b — the on-device AI: if the household downloaded a recipe model, its
        // OpenAI-compatible endpoint is bound here and written into the phone's `.env`
        // (the port changes at every boot, and PHP reads LLAMA_BASE_URL from there).
        try { localAi.syncEndpoint() } catch (e: Exception) { Log.w(TAG, "local AI: ${e.message}") }

        // 5 — the payload's own preloader takes over from here (hideSplash on load).
        stepUi.active(getString(R.string.splash_ui_loading))
        // v2.7.5: remember the URL — a rebuilt WebView (dead renderer) reloads this one.
        lastPageUrl = url
        runOnUiThread {
            invalidateWebViewCacheIfPayloadChanged()
            webView.loadUrl(url)
        }
    }

    /** D23: a new payload ships new `?v=` URLs, but the WebView cache is cleared anyway. */
    private fun invalidateWebViewCacheIfPayloadChanged() {
        val prefs = getSharedPreferences(PREFS, MODE_PRIVATE)
        val seen = prefs.getString("payload_version", "")
        if (seen != runtime.payloadVersion) {
            webView.clearCache(true)
            prefs.edit().putString("payload_version", runtime.payloadVersion).apply()
        }
    }

    /**
     * The renderer is gone: put a fresh WebView in the same Activity (v2.7.5).
     *
     * A dead renderer takes its WebView with it — the view cannot be reused — but nothing else
     * has to go: the Activity, the PHP server, the payload on disk and the URL all survive.
     * Swapping the view keeps the app on screen (the page reloads behind the payload's own
     * preloader) where `recreate()` restarted everything: splash, checklist, two network
     * checks, PHP unpacked and started again. That restart is what the household reported as
     * «l'app si riavvia» on a tap of SHELFY.
     *
     * Anything that goes wrong here falls back to `recreate()`, which is the old behaviour and
     * is known to work: a rebuild that fails must never leave a black screen.
     */
    private fun rebuildWebViewAfterRendererDeath() {
        if (isFinishing || isDestroyed) return
        try {
            val url = lastPageUrl.ifEmpty { webView.url ?: runtime.baseUrl }
            Log.i(TAG, "rebuild: the WebView renderer is gone, reloading $url")
            (webView.parent as? ViewGroup)?.removeView(webView)
            runCatching { webView.destroy() }
            webView = WebView(this).apply {
                layoutParams = FrameLayout.LayoutParams(
                    ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            }
            // Index 0: under the boot surface, which is only up while a boot is running.
            root.addView(webView, 0)
            hardenWebView()
            // The reloaded page asks why it is here (v2.7.5): the Activity never went away, so
            // this is the only chance to say that the page engine was the thing that died.
            lastRestartReport = runCatching {
                JSONObject().put("kind", "renderer").put("detail", endDetail).put("agoS", 0).toString()
            }.getOrDefault("")
            // This instance is alive and well: a Back from here is a normal close, not a crash.
            endKind = ""
            endDetail = ""
            webView.loadUrl(url)
        } catch (e: Exception) {
            Log.e(TAG, "rebuild failed: ${e.message}", e)
            recreate()
        }
    }

    /**
     * Why the previous session ended, as JSON `{kind, detail, agoS}` — `""` when there is
     * nothing to report (v2.7.5). Read by `StandaloneBridge.lastRestart()` and painted by the
     * payload as a strip, so the household never has to reach for logcat.
     */
    internal fun restartReport(): String = lastRestartReport

    private fun stopRuntime() {
        Thread {
            // The on-device model is ~1 GB of RAM: it goes with the server, 60 s after the
            // app leaves the foreground. The endpoint is bound again on the next boot.
            try { localAi.stop() } catch (e: Exception) { /* already stopped */ }
            try {
                runtime.stop()
            } catch (e: Exception) {
                // stopping a dead process is not an error
            }
        }.start()
    }

    /** Back to the top of the checklist: every step pending, the failure box hidden. */
    private fun resetSplash() = runOnUiThread {
        splash.animate().cancel()
        splash.alpha = 1f
        splash.visibility = View.VISIBLE
        splash.scrollTo(0, 0)
        stepsBox.visibility = View.VISIBLE
        errorBox.visibility = View.GONE
        listOf(stepRequirements, stepAppUpdate, stepEvershelf, stepLocalAi, stepRuntime, stepUi)
            .forEach { it.pending() }
    }

    /**
     * The payload's first frame is in: fade the boot surface out. `MIN_SPLASH_MS` is a floor
     * (a splash that blinks for 200 ms reads as a glitch), the fade is long enough that the
     * payload's own preloader — the same emerald — takes over without a flash of white.
     */
    private fun hideSplash() {
        if (splash.visibility != View.VISIBLE) return
        val shown = SystemClock.uptimeMillis() - splashShownAt
        main.postDelayed({
            if (mainFrameFailed || splash.visibility != View.VISIBLE) return@postDelayed
            stepUi.done(getString(R.string.splash_ready))
            splash.animate()
                .alpha(0f)
                .setDuration(SPLASH_FADE_MS)
                .withEndAction {
                    splash.visibility = View.GONE
                    applySystemBarAppearance(lightPage = true)
                }
                .start()
        }, (MIN_SPLASH_MS - shown).coerceAtLeast(0L))
    }

    /** A failure the user can act on: message, Retry, Details (message + log tail). */
    private fun showError(message: String, details: String) = runOnUiThread {
        lastErrorDetails = details
        splash.animate().cancel()
        splash.alpha = 1f
        splash.visibility = View.VISIBLE
        stepsBox.visibility = View.GONE
        errorBox.visibility = View.VISIBLE
        errorMessage.text = message
        applySystemBarAppearance(lightPage = false)
    }

    private fun showErrorDetailsDialog() {
        AlertDialog.Builder(this)
            .setTitle(R.string.action_details)
            .setMessage(lastErrorDetails.ifBlank { getString(R.string.error_no_details) })
            .setPositiveButton(android.R.string.ok, null)
            .show()
    }

    /** What changed upstream, as a dialog: the changelog section, plain text. */
    private fun showChangelog(release: UpdateChecker.WebRelease) = runOnUiThread {
        AlertDialog.Builder(this)
            .setTitle(getString(R.string.update_changelog_title, release.version))
            .setMessage(release.changelog.ifBlank { getString(R.string.update_no_changelog) })
            .setPositiveButton(R.string.update_close, null)
            .show()
    }

    /**
     * A two-answer question asked from a worker thread: blocks it until the user answers, or
     * until [DIALOG_TIMEOUT_MS] (a boot hanging on a dialog nobody sees is worse than a boot
     * that goes on). The dialog is dismissed in onDestroy, so it cannot leak a window.
     */
    private fun askOnUi(title: String, message: String, yes: String, no: String): Boolean =
        askOnUiOrNull(title, message, yes, no) == true

    /**
     * The same question, but «nobody answered» is `null` and not `false` (v2.7.2).
     *
     * The AI offer remembers its answer for good; a dialog the household never saw (the 120 s
     * timeout, or an activity already finishing) must not pass for a «no» and close the
     * question for every boot after it.
     */
    private fun askOnUiOrNull(title: String, message: String, yes: String, no: String): Boolean? {
        val lock = CountDownLatch(1)
        val answer = AtomicBoolean(false)
        val answered = AtomicBoolean(false)
        val dialog = AtomicReference<AlertDialog?>(null)
        runOnUiThread {
            if (isFinishing || isDestroyed) {
                lock.countDown()
                return@runOnUiThread
            }
            val d = AlertDialog.Builder(this)
                .setTitle(title)
                .setMessage(message)
                .setCancelable(false)
                .setPositiveButton(yes) { _, _ ->
                    answer.set(true); answered.set(true); lock.countDown()
                }
                .setNegativeButton(no) { _, _ -> answered.set(true); lock.countDown() }
                .create()
            dialog.set(d)
            bootDialog = d
            d.show()
        }
        val finished = lock.await(DIALOG_TIMEOUT_MS, TimeUnit.MILLISECONDS)
        if (!finished) runOnUiThread { dialog.get()?.dismiss() }
        return if (answered.get()) answer.get() else null
    }

    /**
     * Download, verify and install the APK the splash just found. Blocking — the boot is
     * waiting on this thread anyway, and the row on screen shows the percentage.
     *
     * Returns null when the system installer owns the app from here (the boot stops: see
     * [haltForUpdate]), or the localized reason it does not (the boot stops as well, with
     * «Riprova»).
     */
    private fun applyUpdate(release: UpdateChecker.AppRelease): String? {
        // A previous attempt of this same update already left its APK verified on disk (the
        // household cancelled the system dialog, or came back from the permission page): no
        // 38 MB to download again (v2.7.2).
        val cached = pendingInstall?.takeIf { pendingInstallVersion == release.version }
            ?: ApkInstaller.cached(applicationContext, release.sha256)
        val apk = if (cached != null) {
            cached
        } else {
            stepAppUpdate.active(getString(R.string.update_downloading, 0))
            ApkInstaller.download(applicationContext, release.apkUrl) { percent ->
                stepAppUpdate.active(getString(R.string.update_downloading, percent))
            }
        }
        if (apk == null) {
            Log.e(TAG, "update download failed: ${release.apkUrl}")
            stepAppUpdate.failed(getString(R.string.update_failed, "download"))
            return getString(R.string.update_failed, "download")
        }
        stepAppUpdate.active(getString(R.string.update_verifying))
        val rejected = ApkInstaller.verify(applicationContext, apk, release.sha256)
        if (rejected != null) {
            // Every reason ApkInstaller answers is a refusal of a file that claimed to be our
            // update: the log keeps the cause, the phone only needs to know it did not install.
            Log.e(TAG, "update refused: $rejected")
            stepAppUpdate.failed(getString(R.string.update_failed, rejected))
            return getString(R.string.update_failed, rejected)
        }
        if (!ApkInstaller.canInstall(applicationContext)) {
            // Android's own permission (Settings → install unknown apps): the APK waits in
            // filesDir/updates and onResume finishes the job when the user comes back. The
            // boot stays stopped meanwhile — the update is still the way forward.
            pendingInstall = apk
            pendingInstallVersion = release.version
            val open = askOnUi(getString(R.string.update_permission_title),
                getString(R.string.update_permission_message),
                getString(R.string.update_permission_open), getString(R.string.update_later))
            if (!open) {
                // «Più tardi» here means «without the permission»: nothing can be installed.
                stepAppUpdate.failed(getString(R.string.update_permission_needed))
                return getString(R.string.update_permission_needed)
            }
            ApkInstaller.openInstallPermission(applicationContext)
            stepAppUpdate.note(getString(R.string.splash_update_available, release.version))
            return null
        }
        return installNow(apk, release.version)
    }

    /**
     * Hand a verified APK to PackageInstaller; the system dialog does the rest.
     *
     * Returns null when the session is under way, or the localized refusal (v2.7.2: the boot
     * stops on it instead of going on with the old version).
     */
    private fun installNow(apk: File, version: String): String? {
        stepAppUpdate.active(getString(R.string.update_installing))
        val refused = ApkInstaller.install(applicationContext, apk)
        if (refused != null) {
            Log.e(TAG, "PackageInstaller refused the update: $refused")
            stepAppUpdate.failed(getString(R.string.update_failed, refused))
            return getString(R.string.update_failed, refused)
        }
        // v2.8.1: the installer owns the app from here and replaces this process without any
        // callback. Without this line the next boot reads the silence as `system` and tells the
        // household «il sistema ha chiuso l'app (memoria o permessi)» — the false alarm reported
        // right after the 2.8.0 upgrade, on a phone that had only updated itself.
        RestartLedger.end(applicationContext, "update", "v$version", durable = true)
        stepAppUpdate.note(getString(R.string.splash_update_available, version))
        return null
    }

    /**
     * The boot stops on the update (v2.7.2): the system installer owns the app from here.
     *
     * Nothing of the payload may start now — the runtime, the WebView and whatever the
     * household did in them would be killed by the install a moment later, and «Più tardi»
     * used to leave the phone booting an old payload with the update forgotten. The surface
     * says what to do; «Riprova» is the way back into the boot (the verified APK is already
     * on disk, so the retry does not download it again).
     */
    private fun haltForUpdate(release: UpdateChecker.AppRelease) = showError(
        getString(R.string.update_halted, release.version), updateDetails(release))

    /** What a bug report needs about the update the boot stopped on. */
    private fun updateDetails(release: UpdateChecker.AppRelease): String = buildString {
        appendLine("update: v${release.version} (${release.versionCode})")
        appendLine("apk: ${release.apkUrl}")
        if (release.sha256.isNotEmpty()) appendLine("sha256: ${release.sha256}")
    }

    /**
     * The phone's own AI on the boot surface (v2.7.2): capability first, then consent.
     *
     * The model is ~530 MB and nothing is downloaded without an answer, so the question is
     * asked here — where the shell knows whether this phone can run it at all — with the
     * weight on the button. A model already on disk is the payload's activation dialog, not
     * a question; an interrupted download (a `.part` file) asks again and resumes.
     */
    private fun localAiBootStep() {
        val st = try {
            localAi.status()
        } catch (e: Exception) {
            Log.w(TAG, "local AI: ${e.message}")
            stepLocalAi.note(getString(R.string.splash_local_ai_unavailable))
            return
        }
        if (!st.optBoolean("supported")) {
            // A feature a phone cannot have must say so: the row is the only place where the
            // household learns why the offer never comes.
            stepLocalAi.note(localAiReasonText(st))
            return
        }
        val sizeMb = st.optInt("sizeMb")
        when {
            st.optBoolean("installed") && st.optBoolean("active") ->
                stepLocalAi.done(getString(R.string.splash_local_ai_active))
            st.optBoolean("installed") ->
                stepLocalAi.note(getString(R.string.splash_local_ai_installed))
            st.optBoolean("downloading") ->
                stepLocalAi.active(
                    getString(R.string.splash_local_ai_downloading, st.optInt("progress")))
            localAiAsked() && !st.optBoolean("partial") ->
                stepLocalAi.note(getString(R.string.splash_local_ai_offered))
            else -> {
                val accept = askOnUiOrNull(
                    getString(R.string.local_ai_ask_title),
                    getString(R.string.local_ai_ask_message, sizeMb),
                    getString(R.string.local_ai_ask_download, sizeMb),
                    getString(R.string.update_later))
                // Only a real answer closes the question for good: a dialog nobody saw leaves
                // the payload's own offer on (`status().asked` stays false).
                if (accept != null) rememberLocalAiAsked()
                if (accept == true && localAi.download("", "")) {
                    stepLocalAi.active(getString(R.string.splash_local_ai_downloading, 0))
                } else {
                    stepLocalAi.note(getString(R.string.splash_local_ai_offered))
                }
            }
        }
    }

    /** Why this phone cannot run the model, in the household's language. */
    private fun localAiReasonText(st: JSONObject): String = when (st.optString("reason")) {
        "ram" -> getString(R.string.splash_local_ai_ram,
            String.format(Locale.ROOT, "%.1f", st.optInt("ramMb") / 1024.0))
        "storage" -> getString(R.string.splash_local_ai_storage, st.optInt("freeMb"))
        else -> getString(R.string.splash_local_ai_abi)
    }

    /** Did a previous boot ask about the model? (remembered by the shell, not by the page) */
    private fun localAiAsked(): Boolean =
        getSharedPreferences(PREFS, MODE_PRIVATE).getBoolean(KEY_LOCAL_AI_ASKED, false)

    /** Remember the answer in both places: the shell's preferences and the status the page reads. */
    private fun rememberLocalAiAsked() {
        getSharedPreferences(PREFS, MODE_PRIVATE).edit()
            .putBoolean(KEY_LOCAL_AI_ASKED, true).apply()
        localAi.bootAsked = true
    }

    /**
     * Pad the content by the system bars (and the keyboard) on the edge-to-edge window of
     * API 35: the payload's header sat under the status bar and its tab bar under the
     * gesture bar, so the bottom row was a hair away from the back gesture.
     */
    // ── the phone's voice (v2.8.2) ─────────────────────────────────────────────

    /**
     * The native TTS engine, wired the way the kiosk already does it (`KioskActivity.kt`): the
     * payload talks to one contract (`speak` / `stopSpeech` / `isTtsReady`) and listens on
     * `window._kioskTtsDone` / `_kioskTtsError` — the same names in both shells, because the
     * JS side is one file.
     *
     * The locale comes from the household's language, not the phone's: an Italian pantry on an
     * English phone read the cooking steps in English.
     */
    private fun initTts() {
        tts = TextToSpeech(this) { status ->
            if (status != TextToSpeech.SUCCESS) {
                Log.w(TAG, "tts init failed status=$status")
                return@TextToSpeech
            }
            val engine = tts ?: return@TextToSpeech
            val locale = ttsLocale()
            val res = engine.setLanguage(locale)
            if (res == TextToSpeech.LANG_MISSING_DATA || res == TextToSpeech.LANG_NOT_SUPPORTED) {
                Log.w(TAG, "tts language ${locale.toLanguageTag()} unavailable, using the system one")
                engine.language = Locale.getDefault()
            }
            pickFemaleVoice(engine, engine.language ?: locale)
            engine.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
                override fun onStart(utteranceId: String?) {}
                override fun onDone(utteranceId: String?) {
                    runOnUiThread { evalJs("if(window._kioskTtsDone)window._kioskTtsDone('$utteranceId')") }
                }
                @Deprecated("Deprecated in API 21")
                override fun onError(utteranceId: String?) {
                    runOnUiThread { evalJs("if(window._kioskTtsError)window._kioskTtsError('$utteranceId','error')") }
                }
                override fun onError(utteranceId: String?, errorCode: Int) {
                    runOnUiThread { evalJs("if(window._kioskTtsError)window._kioskTtsError('$utteranceId',$errorCode)") }
                }
            })
            ttsReady = true
            Log.i(TAG, "tts ready locale=${engine.language?.toLanguageTag()} voice=${engine.voice?.name}")
        }
    }

    /** The household's language as a speech locale (`savedLanguage()` → `it`, `en`, `pt`…). */
    private fun ttsLocale(): Locale {
        val code = savedLanguage().lowercase(Locale.ROOT).take(2)
        return when (code) {
            "it" -> Locale.ITALIAN
            "en" -> Locale.US
            "de" -> Locale.GERMAN
            "fr" -> Locale.FRENCH
            "es" -> Locale("es", "ES")
            "pt" -> Locale("pt", "PT")
            "zh" -> Locale.SIMPLIFIED_CHINESE
            else -> Locale.getDefault()
        }
    }

    /**
     * A female voice, as the household asked for.
     *
     * Android does not publish gender: a voice is named `it-it-x-ita-local`, and the engine
     * metadata rarely says more. So this is a best effort with a clear order — an engine that
     * does mark a female voice wins, an offline voice beats a network one (the pantry works
     * without internet), and the language default stays when nothing can be told apart: a
     * male voice reading the steps is better than a silent kitchen.
     */
    private fun pickFemaleVoice(engine: TextToSpeech, locale: Locale) {
        try {
            val voices = engine.voices?.filter { it.locale.language == locale.language } ?: return
            if (voices.isEmpty()) return
            val best = voices.maxByOrNull { voiceScore(it) } ?: return
            engine.voice = best
        } catch (e: Exception) {
            Log.w(TAG, "pickFemaleVoice: ${e.message}")
        }
    }

    /** Higher is better. See [pickFemaleVoice] for what can and cannot be known. */
    private fun voiceScore(voice: Voice): Int {
        val haystack = (voice.name + " " + voice.features.orEmpty().joinToString(" "))
            .lowercase(Locale.ROOT)
        var score = 0
        if (haystack.contains("female") || haystack.contains("femminile") || haystack.contains("woman")) {
            score += 10
        } else if (haystack.contains("male")) {
            score -= 10
        }
        if (!voice.isNetworkConnectionRequired) score += 5
        if (voice.quality >= Voice.QUALITY_HIGH) score += 1
        return score
    }

    /** Bridge entry: `@JavascriptInterface` arrives on a background thread, TTS needs the UI. */
    internal fun speakFromBridge(text: String, rate: Float, pitch: Float) {
        runOnUiThread {
            val engine = tts
            if (engine == null || !ttsReady) {
                evalJs("if(window._kioskTtsError)window._kioskTtsError('$TTS_UTTERANCE',-3)")
                return@runOnUiThread
            }
            engine.setSpeechRate(rate.coerceIn(0.1f, 4f))
            engine.setPitch(pitch.coerceIn(0.1f, 4f))
            val params = Bundle().apply {
                putInt(TextToSpeech.Engine.KEY_PARAM_STREAM, AudioManager.STREAM_MUSIC)
            }
            val code = engine.speak(text, TextToSpeech.QUEUE_FLUSH, params, TTS_UTTERANCE)
            if (code == TextToSpeech.ERROR) {
                evalJs("if(window._kioskTtsError)window._kioskTtsError('$TTS_UTTERANCE',-1)")
            }
        }
    }

    internal fun stopSpeechFromBridge() = runOnUiThread { tts?.stop() }

    internal fun isTtsReadyFromBridge(): String = if (ttsReady) "true" else "false"

    /** Evaluate a snippet in the page, tolerating a WebView that is not there (or gone). */
    private fun evalJs(js: String) {
        if (!::webView.isInitialized) return
        runCatching { webView.evaluateJavascript(js, null) }
    }

    // ── the phone's notifications (v2.8.2) ───────────────────────────────────

    /**
     * Armed at the first page load: notifications are ON by default, so this is the only place
     * that has to ask. Android 13+ wants `POST_NOTIFICATIONS`; a «no» is remembered by the
     * system and the Settings card shows the state (`notificationsStatus().permission`).
     */
    private fun ensureNotificationsBoot() {
        if (!notifications.isEnabled()) return
        if (notifications.permissionGranted()) {
            notifications.schedule()
            // A boot is also the catch-up: a digest the alarm missed while the app was closed
            // is still news (the plan's catch-up, without a WorkManager dependency).
            main.postDelayed({ notifications.notifyIfNeeded() }, 3000L)
            return
        }
        if (notificationPermissionAsked) return
        requestNotificationPermission()
    }

    private fun requestNotificationPermission() {
        notificationPermissionAsked = true
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            runCatching {
                requestPermissions(
                    arrayOf(Manifest.permission.POST_NOTIFICATIONS),
                    NOTIFICATION_PERMISSION_REQUEST,
                )
            }.onFailure { Log.w(TAG, "requestPermissions: ${it.message}") }
        }
    }

    /** Bridge entry: the «Consenti» button of the Settings card. */
    internal fun requestNotificationPermissionFromBridge() = runOnUiThread {
        if (notifications.permissionGranted()) {
            notifications.schedule()
            return@runOnUiThread
        }
        requestNotificationPermission()
    }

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

    /**
     * v2.7.5: paused is not closed. The system permission dialog, the launcher, another app —
     * the ledger remembers WHEN, so a process killed in that window still has an answer.
     */
    override fun onPause() {
        main.removeCallbacks(heartbeat)
        RestartLedger.background(applicationContext)
        super.onPause()
    }

    override fun onStop() {
        super.onStop()
        // D15: 60 s of grace — a phone call or a quick app switch keeps the server up.
        main.postDelayed(stopRunnable, SERVER_STOP_DELAY_MS)
    }

    override fun onRestart() {
        super.onRestart()
        if (runtime.port != 0) {
            // The server is usually still alive; a dead one is restarted by boot().
            if (!isServerAlive()) boot()
        }
    }

    /**
     * The user comes back from «install unknown apps»: finish the install that was waiting
     * for the grant (2.6.0). One row on the splash carries the outcome.
     */
    override fun onResume() {
        super.onResume()
        // v2.7.5: on screen = a heartbeat every few seconds, so a process the system kills
        // without any callback leaves a timestamp the next boot can find.
        RestartLedger.foreground(applicationContext)
        main.removeCallbacks(heartbeat)
        main.postDelayed(heartbeat, HEARTBEAT_MS)
        val apk = pendingInstall ?: return
        if (!ApkInstaller.canInstall(applicationContext)) return
        pendingInstall = null
        val version = pendingInstallVersion
        // Off the UI thread: the session copies the APK into PackageInstaller. The boot is
        // stopped on the update screen (v2.7.2): a refusal lands there, with «Riprova».
        Thread {
            val failure = installNow(apk, version)
            if (failure != null) showError(failure, "apk: ${apk.absolutePath}")
        }.start()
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

    /**
     * A configuration change we declared in the manifest: the same Activity, the same WebView,
     * the same PHP server. Logged because its ABSENCE (a `create` line right after a tap, with
     * no `config-change` before it) is what tells a renderer crash from a shell restart.
     */
    override fun onConfigurationChanged(newConfig: Configuration) {
        super.onConfigurationChanged(newConfig)
        // v2.7.5: kept as the detail of a `config` end, should one ever happen again.
        lastConfigChange = "orientation=${newConfig.orientation}" +
            " screen=${newConfig.screenWidthDp}x${newConfig.screenHeightDp}" +
            " smallestWidth=${newConfig.smallestScreenWidthDp}" +
            " fontScale=${newConfig.fontScale} densityDpi=${newConfig.densityDpi}" +
            " keyboard=${newConfig.keyboard} keyboardHidden=${newConfig.keyboardHidden}" +
            " uiMode=${newConfig.uiMode}"
        Log.i(TAG, "config-change orientation=${newConfig.orientation}" +
            " screenWidthDp=${newConfig.screenWidthDp} screenHeightDp=${newConfig.screenHeightDp}" +
            " smallestWidthDp=${newConfig.smallestScreenWidthDp}" +
            " fontScale=${newConfig.fontScale} densityDpi=${newConfig.densityDpi}" +
            " keyboardHidden=${newConfig.keyboardHidden} hardKeyboard=${newConfig.keyboard}")
    }

    override fun onDestroy() {
        Log.i(TAG, "destroy changingConfigurations=$isChangingConfigurations" +
            " finishing=$isFinishing")
        main.removeCallbacks(stopRunnable)
        main.removeCallbacks(heartbeat)
        // v2.7.5: say why this instance is going away, so the next boot can name it. An end
        // the system imposes (no finish, no configuration change) writes NOTHING on purpose:
        // the ledger reads that silence as `system` — the process was killed.
        val kind = when {
            endKind.isNotEmpty() -> endKind
            isChangingConfigurations -> "config"
            isFinishing -> "closed"
            else -> ""
        }
        if (kind.isNotEmpty()) {
            RestartLedger.end(applicationContext, kind,
                if (kind == "config") lastConfigChange else endDetail)
        }
        // A boot dialog still up (a worker is waiting on it) would leak the window.
        runCatching { bootDialog?.dismiss() }
        bootDialog = null
        stopRuntime()
        // v2.8.2: release the TTS engine — a leaked one keeps the audio focus and the service.
        ttsReady = false
        runCatching { tts?.stop() }
        runCatching { tts?.shutdown() }
        tts = null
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
            if (resources.isEmpty()) denySafely(pending) else grantSafely(pending, resources.toTypedArray())
            return
        }
        if (requestCode == NOTIFICATION_PERMISSION_REQUEST) {
            val granted = grantResults.firstOrNull() == PackageManager.PERMISSION_GRANTED
            Log.i(TAG, "notification permission granted=$granted")
            if (granted) {
                notifications.schedule()
                notifications.notifyEnabled()
            }
            // The Settings card is on screen: it asks the shell again for the new state.
            evalJs("if(window._standaloneNotifyChanged)window._standaloneNotifyChanged()")
            return
        }
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
    }

    companion object {
        private const val TAG = "EverShelfStandalone"
        private const val FILE_CHOOSER_REQUEST = 4101
        private const val MEDIA_PERMISSION_REQUEST = 4102
        /** v2.8.2: `POST_NOTIFICATIONS` on Android 13+ (local notifications, plan P3-T2). */
        private const val NOTIFICATION_PERMISSION_REQUEST = 4103
        private const val SERVER_STOP_DELAY_MS = 60_000L
        /** v2.7.5: how often the ledger is told the app is still on screen (a kill leaves no trace). */
        private const val HEARTBEAT_MS = 30_000L
        /** The utterance id the payload hears back in `window._kioskTtsDone/_kioskTtsError`. */
        private const val TTS_UTTERANCE = "standalone_tts"
        /**
         * The shell's preferences (the payload version seen, the household's language).
         * `internal`: [LocalNotifications] reads the same file for the notification language.
         */
        internal const val PREFS = "standalone"
        internal const val KEY_LANG = "app_lang"
        /** v2.7.2: the boot surface asked about the on-device model (one question per install). */
        private const val KEY_LOCAL_AI_ASKED = "local_ai_asked"
        /**
         * The seven languages EverShelf ships, each named in itself: the picker has to be
         * readable by somebody who does not speak the language the picker came up in.
         */
        private val LANGUAGE_NAMES = listOf(
            "it" to "Italiano",
            "en" to "English",
            "de" to "Deutsch",
            "fr" to "Français",
            "es" to "Español",
            "zh" to "中文",
            "pt" to "Português",
        )
        /** The boot surface never flashes: a splash that lasts 200 ms reads as a glitch. */
        private const val MIN_SPLASH_MS = 900L
        /** Long enough that the payload's own preloader takes over without a white flash. */
        private const val SPLASH_FADE_MS = 320L
        /** A boot waiting on a dialog the user does not answer must not stay stuck. */
        private const val DIALOG_TIMEOUT_MS = 120_000L
        /**
         * Requests from outside the loopback origin that would be able to run script inside
         * the WebView (a document, a frame, a worker). Images, stylesheets and fonts stay
         * allowed: product photos come from OFF / Mealie.
         */
        private val BLOCKED_REMOTE_DESTINATIONS = setOf(
            "document", "iframe", "frame", "script", "worker", "sharedworker",
            "serviceworker", "embed", "object", "manifest",
        )
    }
}
