package it.dadaloop.evershelf.standalone

import android.content.Context
import android.util.Log
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.InetSocketAddress
import java.net.ServerSocket
import java.net.URL
import java.nio.file.FileVisitResult
import java.nio.file.Files
import java.nio.file.LinkOption
import java.nio.file.Path
import java.nio.file.Paths
import java.nio.file.SimpleFileVisitor
import java.nio.file.attribute.BasicFileAttributes
import java.util.Locale
import java.util.concurrent.TimeUnit
import java.util.zip.ZipInputStream

/**
 * The on-device PHP server (todo/STANDALONE-APP-PLAN.md P2-T2).
 *
 * It owns everything between "the APK is installed" and "the WebView can load a page":
 * the payload extraction into `filesDir/runtime/<version>/`, the two D9 symlinks that
 * redirect the server's `…/data/…` references onto `filesDir/data/`, the D10 seed copy,
 * the D11 `.env` on first boot, the D22 stable port and the libphp.so child process.
 *
 * Nothing here knows about the UI: [StandaloneActivity] calls [start] on a worker thread
 * and loads [baseUrl] once it returns.
 */
internal class PhpRuntime(private val context: Context) {

    private val filesDir: File = context.filesDir
    private val runtimeRoot = File(filesDir, "runtime")
    private val dataDir = File(filesDir, "data")
    private val logsDir = File(dataDir, "logs")
    private val backupsDir = File(dataDir, "backups")
    private val portFile = File(filesDir, "port.txt")

    /** D5: the only executable location Android still allows. */
    private val binary = File(context.applicationInfo.nativeLibraryDir, "libphp.so")

    private var process: Process? = null
    private var drainThread: Thread? = null

    /** D22: stable across launches — localStorage/IndexedDB are per-origin. */
    var port: Int = 0
        private set

    var payloadVersion: String = ""
        private set

    /**
     * The language the household picked on first boot (the picker in StandaloneActivity).
     * Only [ensureEnv] reads it: it fills `__APP_LANG__` of the template instead of the
     * device locale when the phone's own language is not one EverShelf speaks (v2.6.2 —
     * the app always started in English on such a phone).
     */
    var preferredLanguage: String = ""

    val baseUrl: String
        get() = "http://127.0.0.1:$port"

    /** Last lines the PHP server wrote to stdout/stderr (for the error screen only). */
    private val serverLog = StringBuilder()

    fun logTail(maxChars: Int = 2_000): String = synchronized(serverLog) {
        val text = serverLog.toString()
        if (text.length <= maxChars) text else text.takeLast(maxChars)
    }

    /**
     * The stages of [start], in order. The boot surface names the one the phone is waiting
     * for instead of a single line of dots: unpacking the payload is the slow one (25 MB
     * from the APK on the first boot after an update), the ping is the quick one.
     */
    enum class BootStep { PREPARE, EXTRACT, SERVER, PING }

    /**
     * Prepare the runtime and start the server. Blocking — call it off the main thread.
     * Returns the base URL the WebView has to load. Throws [IOException] with a
     * human-readable reason; the caller shows it instead of a white screen.
     *
     * [onStep] is called from this thread, synchronously, between the stages.
     */
    fun start(onStep: (BootStep) -> Unit = {}): String {
        if (!binary.isFile) {
            throw IOException("libphp.so is missing from the APK (nativeLibraryDir=${binary.parent})")
        }
        onStep(BootStep.PREPARE)
        payloadVersion = readAssetText("payload-version.json")
            .let { JSONObject(it).getString("version") }
        val runtimeDir = File(runtimeRoot, payloadVersion)
        val freshPayload = !File(runtimeDir, "payload-version.json").isFile

        dataDir.mkdirs()
        logsDir.mkdirs()
        backupsDir.mkdirs()

        // D18 / P2-T5: the database of the *previous* payload is copied aside before a
        // new payload ever boots. A migration that goes wrong is then one file away.
        if (freshPayload) backupDatabaseBeforeUpgrade()

        if (freshPayload) {
            onStep(BootStep.EXTRACT)
            extractPayload(runtimeDir)
        }
        copySeeds(runtimeDir)
        linkState(runtimeDir)
        ensureEnv(runtimeDir)
        repairEnv()
        purgeOldPayloads(keep = payloadVersion)

        port = pickPort()
        onStep(BootStep.SERVER)
        startServer(runtimeDir)
        onStep(BootStep.PING)
        awaitPing()
        return baseUrl
    }

    /** D15: called when the activity has been in the background long enough. */
    fun stop() {
        process?.let { p ->
            p.destroy()
            if (!p.waitFor(3, TimeUnit.SECONDS)) p.destroyForcibly()
        }
        process = null
        drainThread?.join(1_000)
        drainThread = null
    }

    // ── payload ────────────────────────────────────────────────────────────────

    private fun readAssetText(name: String): String =
        context.assets.open(name).bufferedReader().use { it.readText().trim() }

    /**
     * Delete a directory tree **without following symbolic links** (v2.6.3).
     *
     * Kotlin's `File.deleteRecursively()` walks with `File.listFiles()` / `File.isDirectory()`,
     * and both follow a link: `runtime/<version>/data` points at `filesDir/data`, so purging
     * an old payload descended into the HOUSEHOLD's own directory and deleted the database
     * and the `.env` with it. On the first real upgrade (2.6.1 → 2.6.2) that is exactly what
     * the phone met: the pantry came back empty, the server minted a new API token (every
     * write answered «unauthorized»), and `.env` was rebuilt from `.env.example` with no
     * APP_LANG, so the app spoke English although the household had chosen Italian.
     *
     * `Files.walkFileTree()` without `FOLLOW_LINKS` answers the question we actually meant:
     * a symbolic link is one file to unlink, never a directory to walk into.
     */
    private fun deleteTreeNoFollow(dir: File) {
        val start = dir.toPath()
        if (!Files.exists(start, LinkOption.NOFOLLOW_LINKS)) return
        if (Files.isSymbolicLink(start) || !Files.isDirectory(start, LinkOption.NOFOLLOW_LINKS)) {
            Files.deleteIfExists(start)
            return
        }
        Files.walkFileTree(start, object : SimpleFileVisitor<Path>() {
            override fun visitFile(file: Path, attrs: BasicFileAttributes): FileVisitResult {
                Files.deleteIfExists(file)
                return FileVisitResult.CONTINUE
            }

            override fun postVisitDirectory(directory: Path, failure: IOException?): FileVisitResult {
                Files.deleteIfExists(directory)
                return FileVisitResult.CONTINUE
            }
        })
    }

    /** Expands assets/payload.zip into filesDir/runtime/<version>/ (D21). */
    private fun extractPayload(runtimeDir: File) {
        // Never `deleteRecursively()`: the previous payload's `data`/`logs` are symlinks into
        // filesDir/data (see deleteTreeNoFollow — v2.6.3).
        deleteTreeNoFollow(runtimeDir)
        runtimeDir.mkdirs()
        ZipInputStream(context.assets.open("payload.zip").buffered()).use { zip ->
            var entry = zip.nextEntry
            while (entry != null) {
                val name = entry.name.trimStart('/')
                if (name.isEmpty() || name.contains("..")) {
                    entry = zip.nextEntry
                    continue
                }
                val target = File(runtimeDir, name)
                if (entry.isDirectory) {
                    target.mkdirs()
                } else {
                    target.parentFile?.mkdirs()
                    target.outputStream().buffered().use { out -> zip.copyTo(out) }
                }
                entry = zip.nextEntry
            }
        }
        if (!File(runtimeDir, "payload-version.json").isFile) {
            throw IOException("payload.zip did not contain payload-version.json")
        }
    }

    /** D10: code-like data, so overwriting on every payload update is correct. */
    private fun copySeeds(runtimeDir: File) {
        val manifestFile = File(runtimeDir, "payload-seed-manifest.json")
        if (!manifestFile.isFile) return
        val manifest = JSONObject(manifestFile.readText())
        val seedDir = File(runtimeDir, manifest.optString("dir", "payload-seeds"))
        val seeds = manifest.optJSONArray("seeds") ?: return
        for (i in 0 until seeds.length()) {
            val relative = seeds.getJSONObject(i).getString("path")
            val source = File(seedDir, relative)
            if (!source.isFile) continue
            val target = File(dataDir, relative)
            target.parentFile?.mkdirs()
            source.copyTo(target, overwrite = true)
        }
    }

    /**
     * D9: `runtime/<v>/data → ../../data` and `runtime/<v>/logs → ../../data/logs`.
     * ~100 references in the server code say `EVERSHELF_ROOT . '/data/...'` or
     * `dirname(__DIR__) . '/logs'`: the symlinks redirect all of them with no code change.
     */
    private fun linkState(runtimeDir: File) {
        mapOf(
            "data" to "../../data",
            "logs" to "../../data/logs",
        ).forEach { (name, target) ->
            val link = File(runtimeDir, name)
            // A payload never ships data/ (D25), but a real directory here would make
            // the symlink impossible — clear it instead of crashing on boot. Symlink-safe:
            // a `data` that is itself a link must be unlinked, never walked (v2.6.3).
            if (link.exists() && !Files.isSymbolicLink(link.toPath())) deleteTreeNoFollow(link)
            Files.deleteIfExists(link.toPath())
            Files.createSymbolicLink(link.toPath(), Paths.get(target))
        }
    }

    /**
     * D11: first boot only. After that the file belongs to the household.
     *
     * No API token any more (v2.7.0): the payload answers on the phone's own loopback and
     * `evershelfApiTokenRequired()` (api/lib/security.php) says a standalone install has
     * nothing to protect, so the secret the household never chose to have is gone. An
     * `API_TOKEN` an older build wrote stays in the file and is simply not asked for.
     */
    private fun ensureEnv(runtimeDir: File) {
        val envFile = File(dataDir, ".env")
        if (envFile.isFile && envFile.length() > 0) return
        val template = File(runtimeDir, "env.template")
        val text = if (template.isFile) template.readText() else
            "ALLOWED_HOSTS=127.0.0.1,localhost\nAPP_LANG=__APP_LANG__\nEVERSHELF_STANDALONE=1\n"
        // The picker of the first boot wins over the device locale: it exists precisely
        // because the locale is not always one of the seven (v2.6.2).
        val language = preferredLanguage.ifEmpty { deviceLanguage() }
        val rendered = text.replace("__APP_LANG__", language)
        envFile.writeText(rendered)
        // House rule: the install's files are owner-only.
        envFile.setReadable(false, false)
        envFile.setReadable(true, true)
        envFile.setWritable(false, false)
        envFile.setWritable(true, true)
    }

    /**
     * Keep the keys the SHELL owns true on every boot (v2.6.1, widened in v2.6.3).
     *
     * [ensureEnv] runs on the first boot only, by design (D11): after that the file belongs
     * to the household. The few keys below are not the household's, though — they are the
     * install's identity, and a `.env` that lost them makes the app unusable in ways nobody
     * can see from the screen. Two real cases produced this function:
     *
     *   * an upgraded install (v2.6.1) never learned about `EVERSHELF_STANDALONE`, so it went
     *     on offering the integrations that need a server (api/lib/standalone.php);
     *   * a server that recreated `.env` from `.env.example` — which has **no** `APP_LANG`
     *     (v2.6.2 wiped its own data dir on the 2.6.1 → 2.6.2 upgrade: see
     *     [deleteTreeNoFollow]). The app came back in English and with a donation link that
     *     led nowhere. (The API token case is gone since v2.7.0: there is no token.)
     *
     * Only missing or empty keys are written: an existing value is always the household's.
     */
    private fun repairEnv() {
        val envFile = File(dataDir, ".env")
        if (!envFile.isFile || envFile.length() <= 0L) return
        if (envValue("EVERSHELF_STANDALONE").isEmpty()) {
            setEnvValue("EVERSHELF_STANDALONE", "1")
        }
        // The language the SERVER answers in (evershelfEffectiveLang()). A file from
        // .env.example has no APP_LANG at all, and the whole app fell back to English.
        if (envValue("APP_LANG").lowercase(Locale.ROOT) !in SUPPORTED_LANGUAGES) {
            setEnvValue("APP_LANG", preferredLanguage.ifEmpty { deviceLanguage() })
        }
        // The donation page («Dona ora» opens it in the phone's browser). No shipped template
        // ever carried it, so the button had nothing to open.
        if (envValue("SUPPORT_PAYPAL_URL").isEmpty()) {
            setEnvValue("SUPPORT_PAYPAL_URL", DONATION_URL)
        }
        if (envValue("SUPPORT_PAYPAL_CURRENCY").isEmpty()) {
            setEnvValue("SUPPORT_PAYPAL_CURRENCY", "EUR")
        }
        if (envValue("SUPPORT_PAYPAL_AMOUNTS").isEmpty()) {
            setEnvValue("SUPPORT_PAYPAL_AMOUNTS", "5,10,25")
        }
    }

    /** D11: the household's language, if the device speaks one of the seven. */
    fun deviceLanguage(): String {
        val language = Locale.getDefault().language.lowercase(Locale.ROOT)
        return if (language in SUPPORTED_LANGUAGES) language else "en"
    }

    /** One key of the phone's `.env`, '' when the file or the key is missing. */
    fun envValue(key: String): String {
        val envFile = File(dataDir, ".env")
        if (!envFile.isFile) return ""
        return envFile.readLines()
            .firstOrNull { it.trimStart().startsWith("$key=") }
            ?.substringAfter("$key=")
            ?.trim()
            ?.trim('"', '\'')
            .orEmpty()
    }

    /**
     * Write `KEY=value` into the household's `.env` — replaced in place when the line is
     * already there, appended when it is not. Only the language uses it (the picker in
     * Settings mirrors `changeLanguage()` in assets/js/app.js): the server's own texts read
     * APP_LANG through evershelfEffectiveLang(), so a language chosen in the page has to
     * reach the file or the two would answer in different languages.
     */
    fun setEnvValue(key: String, value: String) {
        val envFile = File(dataDir, ".env")
        if (!envFile.isFile || envFile.length() <= 0L) return
        val lines = envFile.readLines().toMutableList()
        val at = lines.indexOfFirst { it.trimStart().startsWith("$key=") }
        if (at >= 0) lines[at] = "$key=$value" else lines.add("$key=$value")
        envFile.writeText(lines.joinToString("\n") + "\n")
    }

    /** P2-T5: filesDir/data/backups/pre-upgrade-<version>.db, written once per payload. */
    private fun backupDatabaseBeforeUpgrade() {
        val db = File(dataDir, "evershelf.db")
        if (!db.isFile || db.length() == 0L) return
        val target = File(backupsDir, "pre-upgrade-$payloadVersion.db")
        if (target.isFile) return
        target.parentFile?.mkdirs()
        db.copyTo(target, overwrite = true)
        // The -wal/-shm siblings belong to the same snapshot while the server is down.
        listOf("-wal", "-shm").forEach { suffix ->
            val sidecar = File(dataDir, "evershelf.db$suffix")
            if (sidecar.isFile) sidecar.copyTo(File(backupsDir, "pre-upgrade-$payloadVersion.db$suffix"), overwrite = true)
        }
    }

    /**
     * Old payloads are 25 MB each: keep only the one we are running.
     *
     * Symlink-safe on purpose (v2.6.3): an old payload directory holds `data` → `../../data`
     * and `logs` → `../../data/logs`, so `deleteRecursively()` here wiped the household's
     * database and `.env` on every update (2.6.1 → 2.6.2 was the first one that ran it, and
     * the phone lost the pantry, the API token and the language).
     */
    private fun purgeOldPayloads(keep: String) {
        runtimeRoot.listFiles()?.forEach { dir ->
            if (dir.isDirectory && dir.name != keep) deleteTreeNoFollow(dir)
        }
    }

    // ── server ─────────────────────────────────────────────────────────────────

    /**
     * D22: reuse the persisted port while it is free, else the first free in the range.
     *
     * The read is guarded: on the very first boot `port.txt` does not exist yet, and an
     * unguarded `readText()` threw `FileNotFoundException` before the server ever started —
     * the app could not boot at all on a fresh install (found on a real device, 2026-12-31).
     */
    private fun pickPort(): Int {
        val previous = if (portFile.isFile) portFile.readText().trim().toIntOrNull() else null
        if (previous != null && previous in PORT_RANGE && isFree(previous)) return previous
        for (candidate in PORT_RANGE) {
            if (isFree(candidate)) {
                portFile.writeText(candidate.toString())
                return candidate
            }
        }
        throw IOException("no free port in $PORT_RANGE")
    }

    private fun isFree(candidate: Int): Boolean = try {
        ServerSocket().use { socket ->
            socket.reuseAddress = true
            socket.bind(InetSocketAddress("127.0.0.1", candidate))
        }
        true
    } catch (e: IOException) {
        false
    }

    /** D8/D14: the CLI server, with the router and the sandbox paths. */
    private fun startServer(runtimeDir: File) {
        val uploads = File(context.cacheDir, "uploads").apply { mkdirs() }
        val temps = File(context.cacheDir, "tmp").apply { mkdirs() }
        // v2.7.3: the runtime has NO CA store of its own. `libphp.so` was compiled with
        // OPENSSLDIR=/home/runner/work/_temp/php-android/<abi>/prefix/etc/ssl — a CI path that
        // does not exist on a phone — and libcurl's fallback (/etc/ssl/certs/…) is a Debian
        // path too, so **every HTTPS call the payload made failed certificate verification**:
        // the barcode lookup answered «not found» for every product that is not already in the
        // local database (Open Food Facts, Open Beauty/Products/PetFood Facts, UPCitemdb), the
        // offline barcode catalogue never synced, Gemini and the weather had no network. The
        // payload now ships `cacert.pem` (Mozilla's roots, standalone/cacert.pem); both PHP's
        // curl and its OpenSSL streams are pointed at it. `-n` loads no php.ini, so these
        // `-d` lines and the environment are the only way in.
        val caBundle = File(runtimeDir, "cacert.pem")
        val command = ArrayList<String>()
        command += listOf(
            binary.absolutePath,
            "-n",
            "-d", "memory_limit=256M",
            "-d", "max_execution_time=300",
            "-d", "display_errors=0",
            "-d", "log_errors=1",
            "-d", "error_log=${File(logsDir, "php_error.log").absolutePath}",
            "-d", "upload_tmp_dir=${uploads.absolutePath}",
            "-d", "sys_temp_dir=${temps.absolutePath}",
            // opcache.enable is on for the cli-server SAPI, and its shared allocator needs a
            // lock file: memfd_create() (API 30+), O_TMPFILE, or mkstemp() in this dir — the
            // default /tmp is not writable on Android ("Unable to create opcache lock file in
            // /tmp: Permission denied" kills the server before it binds the port).
            "-d", "opcache.lockfile_path=${temps.absolutePath}",
            // Measure the cache: without it api/index.php (1.2 MB) is recompiled on every
            // request (ping 148 ms on the emulator, the biggest single cost of the app).
            // validate_timestamps=0 is safe here: the runtime dir is per payload version
            // (D21), so a shipped file never changes under the same path.
            "-d", "opcache.enable=1",
            "-d", "opcache.enable_cli=1",
            "-d", "opcache.memory_consumption=64",
            "-d", "opcache.max_accelerated_files=20000",
            "-d", "opcache.validate_timestamps=0",
        )
        if (caBundle.isFile) {
            command += listOf(
                "-d", "curl.cainfo=${caBundle.absolutePath}",
                "-d", "openssl.cafile=${caBundle.absolutePath}",
            )
        } else {
            Log.w(TAG, "cacert.pem missing from the payload: HTTPS calls will fail verification")
        }
        command += listOf(
            "-S", "127.0.0.1:$port",
            "-t", runtimeDir.absolutePath,
            File(runtimeDir, "router.php").absolutePath,
        )
        val builder = ProcessBuilder(command)
            .directory(runtimeDir)
            .redirectErrorStream(true)
        builder.environment().apply {
            put("EVERSHELF_ENV_FILE", File(dataDir, ".env").absolutePath)
            // Two workers, not four: every worker is a forked PHP process with the full
            // 256M limit available to it, and a small phone's LMK kills the whole app
            // (the SPA is single-user — it never has more than two requests in flight).
            put("PHP_CLI_SERVER_WORKERS", "2")
            put("TMPDIR", context.cacheDir.absolutePath)
            // The same bundle for the libraries that read the environment: libcurl takes
            // CURL_CA_BUNDLE, OpenSSL (PHP streams) takes SSL_CERT_FILE.
            if (caBundle.isFile) {
                put("CURL_CA_BUNDLE", caBundle.absolutePath)
                put("SSL_CERT_FILE", caBundle.absolutePath)
            }
            put("HOME", filesDir.absolutePath)
        }
        val started = builder.start()
        process = started
        val drain = Thread {
            try {
                started.inputStream.bufferedReader().forEachLine { line ->
                    synchronized(serverLog) { serverLog.appendLine(line) }
                }
            } catch (e: IOException) {
                // Expected: stop() destroys the process, and Android's libcore answers a read
                // that is blocked on a closed pipe with `InterruptedIOException: read interrupted
                // by close() on another thread` instead of a clean EOF. Uncaught, that is a
                // FATAL EXCEPTION and takes the app down when it stops its own server.
            }
        }
        drain.isDaemon = true
        drain.start()
        drainThread = drain
    }

    /**
     * D8: the gate — `api/ping` is a public action, so it answers without the token.
     *
     * The wait backs off (150 ms doubling to 1 s) instead of a fixed 200 ms: `ping` shares the
     * `boot_probe` rate-limit bucket with `health_check` and `app_bootstrap` (60/min, 120 when
     * paired, api/index.php:198). A flat 5 req/s spent the whole bucket during a slow first
     * boot, and the SPA's own health_check then got a 429 — the app looked like a fresh
     * install with a dead splash screen.
     */
    private fun awaitPing() {
        val deadline = System.currentTimeMillis() + PING_TIMEOUT_MS
        var wait = PING_FIRST_DELAY_MS
        while (System.currentTimeMillis() < deadline) {
            if (process?.isAlive == false) break
            val body = httpGet("$baseUrl/api/ping")
            if (body != null && body.contains("\"ok\":true")) return
            Thread.sleep(wait)
            wait = minOf(wait * 2, PING_MAX_DELAY_MS)
        }
        val tail = logTail()
        stop()
        throw IOException("the PHP server never answered on $baseUrl" + if (tail.isBlank()) "" else "\n$tail")
    }

    private fun httpGet(url: String): String? = try {
        val connection = (URL(url).openConnection() as HttpURLConnection).apply {
            connectTimeout = 2_000
            readTimeout = 5_000
            requestMethod = "GET"
        }
        try {
            if (connection.responseCode in 200..299) {
                connection.inputStream.bufferedReader().use { it.readText() }
            } else null
        } finally {
            connection.disconnect()
        }
    } catch (e: Exception) {
        null
    }

    companion object {
        /** The one logcat tag of the shell (same string as StandaloneActivity/StandaloneBridge). */
        private const val TAG = "EverShelfStandalone"
        /** D22: the fixed range; the port is not a secret (v2.7.0: there is no token). */
        private val PORT_RANGE = 47800..47899
        private const val PING_TIMEOUT_MS = 30_000L
        /** First ping delay and the ceiling of the backoff (see awaitPing). */
        private const val PING_FIRST_DELAY_MS = 150L
        private const val PING_MAX_DELAY_MS = 1_000L

        /** The seven locales the payload ships (translations/ and api/vocab/, one file each). */
        private val SUPPORTED_LANGUAGES = listOf("it", "en", "de", "fr", "es", "zh", "pt")

        /**
         * The project's own donation page (the ``SUPPORT_PAYPAL_URL`` of the server product).
         * A hosted PayPal button: it ignores a pre-filled amount, which is why
         * [repairEnv] also writes the plain currency/amounts the dialog expects.
         */
        private const val DONATION_URL =
            "https://www.paypal.com/donate/?hosted_button_id=PWFJDMB8ME59L"
    }
}
