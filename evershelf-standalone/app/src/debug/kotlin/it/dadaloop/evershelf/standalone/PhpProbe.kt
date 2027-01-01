package it.dadaloop.evershelf.standalone

import android.content.Context
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.ServerSocket
import java.net.URL
import java.util.concurrent.TimeUnit

/**
 * P0-T2 probe — the go/no-go question of the standalone app (todo/STANDALONE-APP-PLAN.md, D5):
 * can an Android app exec() the PHP binary that ships inside its own APK?
 *
 * Android 10+ refuses exec() on files in the app home directory (W^X). The one executable,
 * read-only place we control is `applicationInfo.nativeLibraryDir`, which the installer
 * populates only when the APK is packaged with legacy jniLibs packaging (see
 * app/build.gradle.kts). The runtime is therefore named `libphp.so` and executed by absolute
 * path from that directory.
 *
 * Every step prints one `EVPHPPROBE ...` line: the CI harness
 * (scripts/standalone-poc-emulator.sh) greps them and nothing else, so the app owns the verdict.
 *
 *   1. -v   the binary runs at all
 *   2. -m   the D7 extension set is really in it (and zip/intl really are not)
 *   3. -r   PDO creates a table and inserts a row into SQLite inside the app sandbox
 *   4. -S   the CLI server answers HTTP, and the answer is built by *another process*
 *           reading the same database through PDO
 */
internal class PhpProbe(
    private val context: Context,
    private val log: (String) -> Unit,
) {
    private val binary = File(context.applicationInfo.nativeLibraryDir, "libphp.so")
    private val filesDir = context.filesDir
    private val dbFile = File(filesDir, "probe.sqlite")
    private val docRoot = File(filesDir, "probe-www")

    /**
     * PHP's temp dir. `opcache.enable` is on by default for the cli-server SAPI (it is off
     * only for the plain cli SAPI, `opcache.enable_cli=0`), and opcache's shared allocator
     * creates a lock file — memfd_create() at API 30+, O_TMPFILE, otherwise `mkstemp()` in
     * `opcache.lockfile_path`, which defaults to /tmp. Android has no writable /tmp, so the
     * server died at startup: `Unable to create opcache lock file in /tmp: Permission denied`.
     */
    private val tmpDir = File(context.cacheDir, "tmp").apply { mkdirs() }

    /** What the Android build must have (D7; D30 links all of it into the one binary). */
    private val requiredModules = listOf(
        "pdo_sqlite", "sqlite3", "curl", "openssl", "mbstring", "gd", "iconv", "fileinfo",
        "zlib", "json", "ctype", "filter", "session", "pcre",
    )

    /** Left out on purpose: scripts/check-php-extension-usage.php fails the build if used. */
    private val forbiddenModules = listOf("zip", "intl", "xdebug")

    /** How long the server stays up so the harness can curl it through `adb forward`. */
    private val shellWindowSeconds = 30L

    fun run(): Boolean {
        log("EVPHPPROBE binary:${binary.absolutePath}")
        if (!binary.isFile || !binary.canExecute()) {
            log("EVPHPPROBE step-failed:binary-missing-or-not-executable")
            return false
        }
        log("EVPHPPROBE binary-bytes:${binary.length()}")

        if (!probeCliVersion()) return false
        if (!probeModules()) return false
        if (!probeSqlite()) return false
        // v2.7.4: the HTTPS question comes before the long shell window, so a failing run
        // fails fast and its line is already in the transcript.
        probeHttps()
        if (!probeHttpServer()) return false
        return true
    }

    /** `libphp.so -v` — does the ELF start at all? */
    private fun probeCliVersion(): Boolean {
        val result = exec(listOf(binary.absolutePath, "-v"))
        val first = result.output.lineSequence().firstOrNull { it.isNotBlank() }?.trim().orEmpty()
        log("EVPHPPROBE cli-version:$first")
        if (result.exit != 0 || !first.startsWith("PHP ")) {
            log("EVPHPPROBE step-failed:cli-v exit=${result.exit} output=${result.output.take(200)}")
            return false
        }
        return true
    }

    /** `libphp.so -n -m` — the extension list of D7, present and absent. */
    private fun probeModules(): Boolean {
        val result = exec(listOf(binary.absolutePath, "-n", "-m"))
        if (result.exit != 0) {
            log("EVPHPPROBE step-failed:modules exit=${result.exit} output=${result.output.take(200)}")
            return false
        }
        val loaded = result.output.lineSequence()
            .map { it.trim().lowercase() }
            .filter { it.isNotEmpty() && !it.startsWith("[") }
            .toSet()
        val missing = requiredModules.filter { it !in loaded }
        val unexpected = forbiddenModules.filter { it in loaded }
        log("EVPHPPROBE modules-count:${loaded.size}")
        if (missing.isNotEmpty()) {
            log("EVPHPPROBE modules-missing:${missing.joinToString(",")}")
            return false
        }
        if (unexpected.isNotEmpty()) {
            log("EVPHPPROBE modules-unexpected:${unexpected.joinToString(",")}")
            return false
        }
        log("EVPHPPROBE modules:ok")
        return true
    }

    /** `libphp.so -n -r '…'` — PDO writes a row into SQLite in the app sandbox. */
    private fun probeSqlite(): Boolean {
        dbFile.delete()
        val dbPath = dbFile.absolutePath.replace("'", "\\'")
        val code = "\$p=new PDO('sqlite:$dbPath');" +
            "\$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);" +
            "\$p->exec('CREATE TABLE IF NOT EXISTS probe(id INTEGER PRIMARY KEY,note TEXT)');" +
            "\$s=\$p->prepare('INSERT INTO probe(note) VALUES(?)');" +
            "\$s->execute(['p0-t2']);" +
            "echo 'driver=',\$p->getAttribute(PDO::ATTR_DRIVER_NAME),' rows='," +
            "\$p->query('SELECT COUNT(*) FROM probe')->fetchColumn(),PHP_EOL;"
        val result = exec(listOf(binary.absolutePath, "-n", "-r", code))
        val line = result.output.lineSequence().firstOrNull { it.isNotBlank() }?.trim().orEmpty()
        log("EVPHPPROBE pdo:$line exit=${result.exit} db-bytes=${dbFile.length()}")
        if (result.exit != 0 || !line.contains("driver=sqlite") || !dbFile.isFile) {
            log("EVPHPPROBE step-failed:pdo output=${result.output.take(200)}")
            return false
        }
        return true
    }

    /**
     * `libphp.so -n -d curl.cainfo=… -r '…'` — does the runtime reach the internet over HTTPS?
     *
     * v2.7.3 gave the cross-compiled PHP a CA store (`standalone/cacert.pem`, unpacked at the
     * payload root) and points libcurl and OpenSSL at it, because `OPENSSLDIR` in the binary is
     * the CI path it was built in and `-n` loads no php.ini: every HTTPS call the payload made
     * failed certificate verification, and the app showed it as «non trovato» for every barcode
     * (`barcodeHttpParallel()` → null → `{"found":false}`).
     *
     * The fix was proved on a desktop PHP (`curl_errno` 0 with the bundle, 77 with a bad path).
     * This is the same question asked on Android, with the real binary, the real bundle and no
     * php.ini. Two runs one flag apart: WITHOUT the bundle is the control (TLS must fail there
     * — a device with no network fails both, and that is what the harness reads), WITH it the
     * public barcode API has to answer.
     */
    private fun probeHttps(): Boolean {
        val caFile = extractCaBundle()
        if (caFile == null) {
            log("EVPHPPROBE https:skipped (assets/payload.zip has no cacert.pem)")
            return true      // the probe APK can be built without an embedded payload
        }
        val code = "\$c=curl_init('__URL__');" +
            "curl_setopt_array(\$c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20," +
            "CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_HTTPHEADER=>['User-Agent: EverShelf/1.0']]);" +
            "\$b=curl_exec(\$c);" +
            "echo 'errno=',curl_errno(\$c),' http=',(int)curl_getinfo(\$c,CURLINFO_HTTP_CODE)," +
            "' len=',strlen((string)\$b),' body=',substr(str_replace(\"\\n\",' ',(string)\$b),0,80),PHP_EOL;"

        // The control: same request, no bundle. `-n` means no php.ini and no CA store of its
        // own, so this is what the app did before v2.7.3 — it must NOT verify anything.
        val control = runCurl(code, caFile, withBundle = false, url = "https://example.com/")
        log("EVPHPPROBE https-control:${control.output.trim().take(160)} exit=${control.exit}")

        var ok = false
        for (url in listOf(
            "https://world.openfoodfacts.org/api/v2/product/3017620422003.json?fields=code,product_name",
            "https://example.com/",
        )) {
            val result = runCurl(code, caFile, withBundle = true, url = url)
            val line = result.output.lineSequence().firstOrNull { it.isNotBlank() }?.trim().orEmpty()
            log("EVPHPPROBE https[$url]:${line.take(200)} exit=${result.exit}")
            if (line.contains("errno=0") && line.contains("http=200")) {
                ok = true
                break
            }
        }
        log(if (ok) "EVPHPPROBE https:ok" else "EVPHPPROBE https:fail")
        return true
    }

    /** `cacert.pem` out of the payload asset, exactly where the shell finds it (D21). */
    private fun extractCaBundle(): File? {
        val target = File(filesDir, "probe-ca/cacert.pem")
        if (target.isFile && target.length() > 1_000) return target
        return try {
            java.util.zip.ZipInputStream(context.assets.open("payload.zip").buffered()).use { zip ->
                var entry = zip.nextEntry
                while (entry != null) {
                    if (entry.name.trimStart('/') == "cacert.pem") {
                        target.parentFile?.mkdirs()
                        target.outputStream().buffered().use { out -> zip.copyTo(out) }
                        return target
                    }
                    entry = zip.nextEntry
                }
                null
            }
        } catch (e: Exception) {
            null
        }
    }

    /** One curl call through the runtime, with or without the bundle — the same flags as the shell. */
    private fun runCurl(code: String, ca: File, withBundle: Boolean, url: String = ""): ExecResult {
        val command = ArrayList<String>()
        command += listOf(binary.absolutePath, "-n")
        if (withBundle) {
            command += listOf(
                "-d", "curl.cainfo=${ca.absolutePath}",
                "-d", "openssl.cafile=${ca.absolutePath}",
            )
        }
        command += listOf("-r", code.replace("__URL__", url))
        val builder = ProcessBuilder(command)
            .redirectErrorStream(true)
            .directory(filesDir)
        builder.environment()["TMPDIR"] = context.cacheDir.absolutePath
        builder.environment()["HOME"] = filesDir.absolutePath
        if (withBundle) {
            builder.environment()["CURL_CA_BUNDLE"] = ca.absolutePath
            builder.environment()["SSL_CERT_FILE"] = ca.absolutePath
        }
        val process = builder.start()
        val out = StringBuilder()
        val drain = drainAsync(process, out)
        val finished = process.waitFor(40, TimeUnit.SECONDS)
        if (!finished) process.destroyForcibly()
        drain.join(2_000)
        return ExecResult(if (finished) process.exitValue() else -1, out.toString())
    }

    /**
     * `libphp.so -n -S 127.0.0.1:<port> -t <docroot>` — the CLI server answers a real HTTP
     * request, and the page it serves is produced by PHP reading the database the *other*
     * process wrote (so both halves of the runtime are proven at once).
     */
    private fun probeHttpServer(): Boolean {
        docRoot.mkdirs()
        File(docRoot, "index.php").writeText(
            """
            <?php
            // Served by `libphp.so -S`: reads the database the CLI process just wrote.
            ${'$'}db = new PDO('sqlite:' . dirname(__DIR__) . '/probe.sqlite');
            ${'$'}rows = (int) ${'$'}db->query('SELECT COUNT(*) FROM probe')->fetchColumn();
            header('Content-Type: text/plain');
            echo 'php-ok ', PHP_VERSION, ' sapi=', PHP_SAPI, ' rows=', ${'$'}rows, PHP_EOL;
            """.trimIndent() + "\n",
        )

        val port = ServerSocket(0).use { it.localPort }
        val process = ProcessBuilder(
            binary.absolutePath, "-n",
            "-d", "opcache.lockfile_path=${tmpDir.absolutePath}",
            "-d", "sys_temp_dir=${tmpDir.absolutePath}",
            "-d", "upload_tmp_dir=${tmpDir.absolutePath}",
            "-S", "127.0.0.1:$port", "-t", docRoot.absolutePath,
        ).directory(filesDir).redirectErrorStream(true).start()

        val serverLog = StringBuilder()
        val drain = drainAsync(process, serverLog)

        var status = -1
        var body = ""
        val deadline = System.currentTimeMillis() + 20_000
        while (System.currentTimeMillis() < deadline) {
            val answer = httpGet("http://127.0.0.1:$port/")
            if (answer != null) {
                status = answer.first
                body = answer.second
                break
            }
            Thread.sleep(250)
        }
        val firstServerLine = serverLog.toString().lineSequence().firstOrNull { it.isNotBlank() }.orEmpty()
        log("EVPHPPROBE http-status:$status")
        log("EVPHPPROBE http-body:${body.trim()}")
        log("EVPHPPROBE server-log:$firstServerLine")

        val served = status == 200 && body.contains("php-ok") && body.contains("rows=1")
        if (served) {
            // The harness now has the port: it forwards it and curls from the host.
            log("EVPHPPROBE listening:$port")
            Thread.sleep(shellWindowSeconds * 1000)
        } else {
            log("EVPHPPROBE step-failed:http port=$port")
        }

        process.destroy()
        if (!process.waitFor(5, TimeUnit.SECONDS)) process.destroyForcibly()
        drain.join(1_000)
        return served
    }

    private fun httpGet(url: String): Pair<Int, String>? = try {
        val connection = (URL(url).openConnection() as HttpURLConnection).apply {
            connectTimeout = 2_000
            readTimeout = 5_000
            requestMethod = "GET"
        }
        val code = connection.responseCode
        val stream = if (code in 200..299) connection.inputStream else connection.errorStream
        val text = stream?.bufferedReader()?.use { it.readText() }.orEmpty()
        connection.disconnect()
        code to text
    } catch (e: Exception) {
        null
    }

    private data class ExecResult(val exit: Int, val output: String)

    /** Runs the binary and collects stdout+stderr; never throws on a non-zero exit. */
    private fun exec(command: List<String>, timeoutSeconds: Long = 60): ExecResult {
        val builder = ProcessBuilder(command)
            .redirectErrorStream(true)
            .directory(filesDir)
        // Keep temp files inside the sandbox: /tmp does not exist for an app.
        builder.environment()["TMPDIR"] = context.cacheDir.absolutePath
        builder.environment()["HOME"] = filesDir.absolutePath
        val process = builder.start()
        val out = StringBuilder()
        val drain = drainAsync(process, out)
        val finished = process.waitFor(timeoutSeconds, TimeUnit.SECONDS)
        if (!finished) process.destroyForcibly()
        drain.join(2_000)
        return ExecResult(if (finished) process.exitValue() else -1, out.toString())
    }

    /**
     * Copies a child's stdout+stderr into [sink] on a daemon thread, and never lets the reader
     * escape: `Process.destroy()` closes the pipe under the blocked `readLine()`, and Android's
     * libcore answers with `InterruptedIOException: read interrupted by close() on another
     * thread` instead of a clean EOF. Uncaught in a bare Thread that is a FATAL EXCEPTION and
     * takes the whole app down — it killed the probe after its server window had already
     * succeeded, swallowing the `RESULT:PASS` line (PoC run #10), and it would kill the real
     * app every time it stops its server.
     */
    private fun drainAsync(process: Process, sink: StringBuilder): Thread =
        Thread {
            try {
                process.inputStream.bufferedReader().forEachLine { line ->
                    synchronized(sink) { sink.appendLine(line) }
                }
            } catch (e: IOException) {
                // Expected: we closed this process ourselves.
            }
        }.apply {
            isDaemon = true
            start()
        }
}
