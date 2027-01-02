package it.dadaloop.evershelf.standalone

import android.app.ActivityManager
import android.content.Context
import android.os.Build
import android.util.Log
import com.google.mediapipe.tasks.genai.llminference.LlmInference
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.FileOutputStream
import java.net.HttpURLConnection
import java.net.InetAddress
import java.net.InetSocketAddress
import java.net.ServerSocket
import java.net.Socket
import java.net.URL
import java.security.MessageDigest
import java.util.Locale
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit

/**
 * The on-device AI (v2.7.1): a recipe model that runs on the phone, instead of Gemini.
 *
 * Three jobs, one file:
 *
 *  1. **Can this phone run it?** [capability] reads the ABI, the RAM and the free storage.
 *     A 1B model in int4 answers in a couple of seconds on a modern phone and needs about
 *     1.5 GB of RAM while it generates: a 2 GB device would be swapping, so it is not
 *     offered there at all.
 *  2. **The model itself.** NOT in the APK: it is ~530 MB and belongs to the household's
 *     choice ([download]). It lands in `filesDir/models/`, is checked against its SHA-256
 *     and is removed by [remove].
 *  3. **An OpenAI-compatible endpoint on the loopback.** The payload already knows how to
 *     talk to a local model (`AI_PROVIDER=llama`, `LLAMA_BASE_URL`): [ensureServer] serves
 *     `POST /v1/chat/completions` on 127.0.0.1 and backs it with MediaPipe LLM Inference.
 *     Nothing in the PHP code has to know that the "llama server" is this phone.
 *
 * The model is Gemma 3 1B IT int4 (`.task`), the LiteRT Community build: multilingual
 * (it/en/de/fr/es/pt), 1B parameters, instruction-tuned — the smallest model that still
 * writes a recipe in Italian. The official file lives in a *gated* HuggingFace repo
 * (litert-community/Gemma3-1B-IT) that answers 401 without an account: [SOURCES] lists the
 * URLs to try in order, and a HuggingFace token (Settings) or a custom URL is accepted.
 */
internal class LocalAi(private val context: Context, private val runtime: PhpRuntime) {

    private val modelsDir = File(context.filesDir, "models")
    private val modelFile = File(modelsDir, "$MODEL_ID.task")
    private val partFile = File(modelsDir, "$MODEL_ID.task.part")

    /** The one model this build knows how to run. */
    fun modelId(): String = MODEL_ID

    fun modelPath(): String = modelFile.absolutePath

    fun isInstalled(): Boolean = modelFile.isFile && modelFile.length() > MIN_MODEL_BYTES

    // ── capability ────────────────────────────────────────────────────────────

    /**
     * What this phone can do, as the page asks for it: `{supported, reason, abi, ramMb,
     * freeMb, installed, partial, downloading, progress, bytes, totalBytes, error, port,
     * active, asked}`.
     *
     * `reason` is one of `abi`, `ram`, `storage` or `""`: the settings card says WHY the
     * option is greyed out instead of hiding it, and the consent dialog never appears on a
     * phone that would only fail after a 530 MB download.
     */
    fun status(): JSONObject {
        val cap = capability()
        val out = JSONObject()
        out.put("supported", cap.optBoolean("supported"))
        out.put("reason", cap.optString("reason"))
        out.put("abi", cap.optString("abi"))
        out.put("ramMb", cap.optInt("ramMb"))
        out.put("freeMb", cap.optInt("freeMb"))
        out.put("installed", isInstalled())
        // A `.part` on disk: a download was interrupted (screen locked, app restarted) and the
        // next one resumes it. The boot question is asked again while it is there (v2.7.2).
        out.put("partial", partFile.isFile && partFile.length() > 0L)
        out.put("downloading", downloading)
        out.put("progress", progressPercent())
        out.put("bytes", downloadedBytes)
        out.put("totalBytes", if (totalBytes > 0) totalBytes else MODEL_BYTES)
        out.put("error", error)
        out.put("port", port)
        out.put("active", active())
        out.put("asked", bootAsked)
        out.put("model", MODEL_LABEL)
        out.put("modelId", MODEL_ID)
        out.put("sizeMb", (MODEL_BYTES / (1024 * 1024)).toInt())
        out.put("need", MODEL_ID + ".task")
        return out
    }

    /** ABI, RAM and storage — the three facts that decide whether a 1B model fits. */
    private fun capability(): JSONObject {
        val out = JSONObject()
        val abis = Build.SUPPORTED_ABIS ?: emptyArray()
        val arm64 = abis.any { it == "arm64-v8a" }
        val am = context.getSystemService(Context.ACTIVITY_SERVICE) as? ActivityManager
        val info = ActivityManager.MemoryInfo()
        if (am != null) am.getMemoryInfo(info)
        val ramMb = (info.totalMem / (1024 * 1024)).toInt()
        modelsDir.mkdirs()
        val freeMb = (modelsDir.usableSpace / (1024 * 1024)).toInt()
        val reason = when {
            !arm64 -> "abi"
            ramMb < MIN_RAM_MB -> "ram"
            freeMb < MIN_FREE_MB -> "storage"
            else -> ""
        }
        out.put("supported", reason.isEmpty())
        out.put("reason", reason)
        out.put("abi", abis.firstOrNull().orEmpty())
        out.put("ramMb", ramMb)
        out.put("freeMb", freeMb)
        return out
    }

    private fun progressPercent(): Int {
        val total = if (totalBytes > 0) totalBytes else MODEL_BYTES
        if (total <= 0) return 0
        if (isInstalled()) return 100
        return ((downloadedBytes.coerceAtMost(total) * 100) / total).toInt()
    }

    /** Is the payload currently pointed at THIS phone's model? */
    fun active(): Boolean =
        runtime.envValue("AI_PROVIDER").lowercase(Locale.ROOT) == "llama" &&
            runtime.envValue("LLAMA_BASE_URL").startsWith(LOOPBACK_PREFIX)

    // ── state (written by the download thread, read by the bridge) ─────────────

    /**
     * True once the boot surface asked the household about the model (v2.7.2).
     *
     * The shell asks the question on its own screen — before the payload exists — and
     * remembers the answer in its preferences; the Activity publishes it here so the page's
     * first-boot offer (`localAiOfferOnBoot`) stands down. One question per install, not two.
     */
    @Volatile var bootAsked: Boolean = false

    @Volatile private var downloading = false
    @Volatile private var downloadedBytes = 0L
    @Volatile private var totalBytes = 0L
    @Volatile private var error: String = ""
    @Volatile private var cancelled = false
    private var downloadThread: Thread? = null

    // ── download ──────────────────────────────────────────────────────────────

    /**
     * Start the download. [url] empty → the built-in sources, in order; [token] is a
     * HuggingFace access token for the gated official repository (never logged, never
     * written to `.env`).
     *
     * Returns immediately: the page polls [status] for `progress`. A `.part` left by a
     * previous run is resumed with a `Range` request (530 MB on a phone connection is not
     * something to start over because the screen locked).
     */
    fun download(url: String, token: String): Boolean {
        if (downloading) return false
        if (isInstalled()) return true
        if (!capability().optBoolean("supported")) return false
        modelsDir.mkdirs()
        cancelled = false
        error = ""
        downloading = true
        downloadThread = Thread({ runDownload(url.trim(), token.trim()) }, "evershelf-model").also {
            it.isDaemon = true
            it.start()
        }
        return true
    }

    private fun runDownload(url: String, token: String) {
        val sources = if (url.isNotEmpty()) listOf(url) else SOURCES.map { it.first }
        var lastError = ""
        for (source in sources) {
            if (cancelled) break
            try {
                if (fetch(source, token)) {
                    downloading = false
                    return
                }
            } catch (e: Exception) {
                lastError = e.message ?: e.javaClass.simpleName
                Log.w(TAG, "model download failed from $source: $lastError")
            }
        }
        if (!cancelled && lastError.isNotEmpty()) error = lastError
        downloading = false
    }

    /** One source: resume, hash, rename. Throws on a network or integrity failure. */
    private fun fetch(source: String, token: String): Boolean {
        val expectSha = SOURCES.firstOrNull { it.first == source }?.second.orEmpty()
        var have = if (partFile.isFile) partFile.length() else 0L
        val conn = (URL(source).openConnection() as HttpURLConnection).apply {
            connectTimeout = 30_000
            readTimeout = 60_000
            instanceFollowRedirects = true
            setRequestProperty("User-Agent", "EverShelf/" + AppInfo.versionName(context))
            if (token.isNotEmpty()) setRequestProperty("Authorization", "Bearer $token")
            if (have > 0L) setRequestProperty("Range", "bytes=$have-")
        }
        try {
            val code = conn.responseCode
            if (code == 401 || code == 403) throw IllegalStateException("gated")
            if (code == 416) {                          // the .part is already complete
                if (verify(expectSha)) { finishDownload(); return true }
                partFile.delete()
                throw IllegalStateException("incomplete")
            }
            if (code != 200 && code != 206) throw IllegalStateException("http $code")
            if (code == 200) { partFile.delete(); have = 0L }
            val advertised = conn.contentLengthLong
            totalBytes = if (code == 206) have + advertised else advertised
            downloadedBytes = have
            val input = conn.inputStream
            FileOutputStream(partFile, have > 0L).use { out ->
                val buf = ByteArray(64 * 1024)
                var lastFlush = 0L
                while (true) {
                    if (cancelled) throw IllegalStateException("cancelled")
                    val read = input.read(buf)
                    if (read < 0) break
                    out.write(buf, 0, read)
                    have += read
                    downloadedBytes = have
                    val now = System.currentTimeMillis()
                    if (now - lastFlush > 400) { lastFlush = now; out.flush() }
                }
                out.flush()
            }
            input.close()
            if (cancelled) return false
            if (!verify(expectSha)) {
                partFile.delete()
                throw IllegalStateException("checksum")
            }
            finishDownload()
            return true
        } finally {
            conn.disconnect()
        }
    }

    private fun finishDownload() {
        if (partFile.isFile) {
            if (modelFile.exists()) modelFile.delete()
            partFile.renameTo(modelFile)
        }
        downloadedBytes = modelFile.length()
        totalBytes = downloadedBytes
        partFile.delete()
    }

    /**
     * SHA-256 of the downloaded file against the manifest. An empty expectation (a custom
     * URL the household pasted) or a file that is not there: nothing to compare.
     */
    private fun verify(want: String): Boolean {
        if (want.isEmpty() || !partFile.isFile) return true
        val digest = MessageDigest.getInstance("SHA-256")
        partFile.inputStream().use { input ->
            val buf = ByteArray(256 * 1024)
            while (true) {
                val read = input.read(buf)
                if (read < 0) break
                digest.update(buf, 0, read)
            }
        }
        val got = digest.digest().joinToString("") { String.format("%02x", it) }
        if (got.equals(want, ignoreCase = true)) return true
        Log.e(TAG, "model checksum mismatch: $got != $want")
        return false
    }

    fun cancel() {
        cancelled = true
        downloading = false
    }

    /** Remove the model (and its partial file) from the phone. */
    fun remove(): Boolean {
        cancel()
        unloadEngine()
        if (modelFile.isFile) modelFile.delete()
        if (partFile.isFile) partFile.delete()
        downloadedBytes = 0L
        totalBytes = 0L
        error = ""
        return !isInstalled()
    }

    // ── activation ────────────────────────────────────────────────────────────

    /**
     * Turn the local model on or off in the payload's own configuration.
     *
     * On: `AI_PROVIDER=llama` + `LLAMA_BASE_URL=http://127.0.0.1:<port>/v1` + `LLAMA_MODEL`
     * — the provider the app already knows how to talk to (Settings → AI shows it, and the
     * Google key stays one tap away). Off: back to `gemini`, so a household that wants
     * Google again does not have to edit a file.
     */
    fun activate(on: Boolean): Boolean {
        if (!on) {
            runtime.setEnvValue("AI_PROVIDER", "gemini")
            return true
        }
        if (!isInstalled()) return false
        val p = ensureServer()
        if (p == 0) return false
        writeEndpoint(p)
        runtime.setEnvValue("AI_PROVIDER", "llama")
        return true
    }

    /** The three keys that make the payload talk to this phone's model. */
    private fun writeEndpoint(p: Int) {
        runtime.setEnvValue("LLAMA_BASE_URL", "$LOOPBACK_PREFIX$p/v1")
        runtime.setEnvValue("LLAMA_MODEL", MODEL_ID)
    }

    /**
     * Called at every boot: the port is chosen then, and the payload reads `LLAMA_BASE_URL`
     * from `.env`. Only our own loopback address is overwritten — a household that pointed
     * `LLAMA_BASE_URL` at a machine of its own keeps it.
     */
    fun syncEndpoint() {
        if (!isInstalled()) return
        val p = ensureServer()
        if (p == 0) return
        val current = runtime.envValue("LLAMA_BASE_URL")
        if (current.isEmpty() || current.startsWith(LOOPBACK_PREFIX)) {
            writeEndpoint(p)
            if (runtime.envValue("AI_PROVIDER").isEmpty()) runtime.setEnvValue("AI_PROVIDER", "llama")
        }
    }

    // ── the loopback OpenAI-compatible endpoint ────────────────────────────────

    private var server: ServerSocket? = null
    private var serverThread: Thread? = null
    private val clients = Executors.newCachedThreadPool { r ->
        Thread(r, "evershelf-localai-client").also { it.isDaemon = true }
    }
    private val inference = Executors.newSingleThreadExecutor { r ->
        Thread(r, "evershelf-localai-infer").also { it.isDaemon = true }
    }
    private var engine: LlmInference? = null
    private val inferenceLock = Any()

    @Volatile var port: Int = 0
        private set

    /** Bind the endpoint (idempotent). 0 = the model is not on this phone. */
    fun ensureServer(): Int {
        if (port != 0) return port
        if (!isInstalled()) return 0
        synchronized(this) {
            if (port != 0) return port
            val socket = ServerSocket()
            socket.reuseAddress = true
            socket.bind(InetSocketAddress(InetAddress.getByName("127.0.0.1"), 0))
            // An ephemeral port: the payload learns it from `.env` at every boot, and
            // nothing else on the phone has to know a fixed number.
            server = socket
            port = socket.localPort
            serverThread = Thread({ acceptLoop(socket) }, "evershelf-localai").also {
                it.isDaemon = true
                it.start()
            }
            Log.i(TAG, "local AI endpoint on 127.0.0.1:$port")
            return port
        }
    }

    private fun acceptLoop(socket: ServerSocket) {
        while (!socket.isClosed) {
            try {
                val client = socket.accept()
                clients.execute { handle(client) }
            } catch (e: Exception) {
                if (socket.isClosed) break
                Log.w(TAG, "accept failed: ${e.message}")
            }
        }
    }

    /** Stop the endpoint and release the model (the app went to the background). */
    fun stop() {
        try { server?.close() } catch (e: Exception) { /* already closed */ }
        server = null
        serverThread = null
        port = 0
        unloadEngine()
    }

    private fun unloadEngine() {
        synchronized(inferenceLock) {
            try { engine?.close() } catch (e: Exception) { /* already closed */ }
            engine = null
        }
    }

    // ── HTTP: just enough of the OpenAI chat-completions protocol ──────────────

    private fun handle(client: Socket) {
        try {
            client.use { socket ->
                socket.soTimeout = 20_000
                val input = socket.getInputStream().buffered()
                val requestLine = readLine(input) ?: return
                val parts = requestLine.split(" ")
                val method = parts.getOrNull(0).orEmpty()
                val path = parts.getOrNull(1).orEmpty()
                var contentLength = 0
                while (true) {
                    val line = readLine(input) ?: break
                    if (line.isEmpty()) break
                    val idx = line.indexOf(':')
                    if (idx <= 0) continue
                    if (line.substring(0, idx).trim().lowercase(Locale.ROOT) != "content-length") continue
                    contentLength = line.substring(idx + 1).trim().toIntOrNull() ?: 0
                }
                val body = if (contentLength > 0) String(readBody(input, contentLength), Charsets.UTF_8) else ""
                when {
                    method == "POST" && path.startsWith("/v1/chat/completions") -> chat(socket, body)
                    method == "GET" && path.startsWith("/v1/models") -> respond(socket, 200, modelsJson())
                    method == "GET" -> respond(socket, 200, "{\"ok\":true,\"model\":\"$MODEL_ID\"}")
                    else -> respond(socket, 404, errorJson("not_found"))
                }
            }
        } catch (e: Exception) {
            Log.w(TAG, "request failed: ${e.message}")
            try { respond(client, 500, errorJson(e.message ?: "error")) } catch (_: Exception) { }
        }
    }

    private fun chat(socket: Socket, body: String) {
        if (!isInstalled()) {
            respond(socket, 503, errorJson("model_missing"))
            return
        }
        val payload = try { JSONObject(body) } catch (e: Exception) {
            respond(socket, 400, errorJson("bad_json"))
            return
        }
        val prompt = buildPrompt(payload.optJSONArray("messages") ?: JSONArray())
        val reply = try {
            generate(prompt)
        } catch (e: Exception) {
            Log.e(TAG, "inference failed", e)
            respond(socket, 503, errorJson(e.message ?: "inference_failed"))
            return
        }
        respond(socket, 200, completionJson(reply, prompt))
    }

    /** Blocking generation on ONE thread: MediaPipe's session is not re-entrant. */
    private fun generate(prompt: String): String =
        inference.submit<String> { generateNow(prompt) }.get(GENERATE_TIMEOUT_S, TimeUnit.SECONDS)

    private fun generateNow(prompt: String): String {
        val llm = synchronized(inferenceLock) {
            var current = engine
            if (current == null) {
                val options = LlmInference.LlmInferenceOptions.builder()
                    .setModelPath(modelFile.absolutePath)
                    .setMaxTokens(MAX_TOKENS)
                    .setMaxTopK(40)
                    .build()
                current = LlmInference.createFromOptions(context, options)
                engine = current
            }
            current
        }
        return llm.generateResponse(prompt).trim()
    }

    private fun readLine(input: java.io.InputStream): String? {
        val sb = StringBuilder()
        while (true) {
            val b = input.read()
            if (b < 0) return if (sb.isEmpty()) null else sb.toString()
            if (b == '\n'.code) return sb.toString().trimEnd('\r')
            sb.append(b.toChar())
            if (sb.length > 8192) return sb.toString()
        }
    }

    private fun readBody(input: java.io.InputStream, length: Int): ByteArray {
        val buffer = ByteArray(length)
        var read = 0
        while (read < length) {
            val n = input.read(buffer, read, length - read)
            if (n < 0) break
            read += n
        }
        return buffer
    }

    private fun respond(socket: Socket, code: Int, json: String) {
        val bytes = json.toByteArray(Charsets.UTF_8)
        val head = "HTTP/1.1 $code ${if (code == 200) "OK" else "Error"}\r\n" +
            "Content-Type: application/json; charset=utf-8\r\n" +
            "Content-Length: ${bytes.size}\r\n" +
            "Connection: close\r\n\r\n"
        val out = socket.getOutputStream()
        out.write(head.toByteArray(Charsets.US_ASCII))
        out.write(bytes)
        out.flush()
    }

    private fun errorJson(message: String): String =
        JSONObject().put("error", JSONObject().put("message", message).put("type", "local_ai")).toString()

    private fun modelsJson(): String = JSONObject()
        .put("object", "list")
        .put("data", JSONArray().put(JSONObject().put("id", MODEL_ID).put("object", "model")))
        .toString()

    private fun completionJson(reply: String, prompt: String): String {
        val promptTokens = (prompt.length / 4).coerceAtLeast(1)
        val completionTokens = (reply.length / 4).coerceAtLeast(1)
        return JSONObject()
            .put("id", "chatcmpl-evershelf")
            .put("object", "chat.completion")
            .put("created", System.currentTimeMillis() / 1000)
            .put("model", MODEL_ID)
            .put("choices", JSONArray().put(
                JSONObject()
                    .put("index", 0)
                    .put("message", JSONObject().put("role", "assistant").put("content", reply))
                    .put("finish_reason", "stop")
            ))
            .put("usage", JSONObject()
                .put("prompt_tokens", promptTokens)
                .put("completion_tokens", completionTokens)
                .put("total_tokens", promptTokens + completionTokens))
            .toString()
    }

    // ── prompt ────────────────────────────────────────────────────────────────

    /**
     * The Gemma 3 chat template, built from the OpenAI `messages` array.
     *
     * Gemma has no `system` role: the server prompt is folded into the FIRST user turn (that
     * is what the template expects — a separate system block is not part of it), the turns
     * keep their order, and the answer starts from a trailing `<start_of_turn>model`.
     *
     * The prompt is then cut to what the KV cache holds: the head (the role and the rules)
     * and the tail (the question) survive, the middle of a long pantry list does not. A
     * list of 200 products cannot fit in 1280 tokens, and a truncated instruction would be
     * worse than a truncated inventory.
     */
    private fun buildPrompt(messages: JSONArray): String {
        var system = ""
        val turns = ArrayList<Pair<String, String>>()
        for (i in 0 until messages.length()) {
            val m = messages.optJSONObject(i) ?: continue
            val role = m.optString("role").lowercase(Locale.ROOT)
            val text = contentOf(m)
            if (text.isBlank()) continue
            when (role) {
                "system", "developer" -> system = text
                "assistant" -> turns.add(Pair("model", text))
                else -> turns.add(Pair("user", text))
            }
        }
        val sb = StringBuilder()
        var systemPlaced = system.isBlank()
        for ((role, text) in turns) {
            val body = if (role == "user" && !systemPlaced) {
                systemPlaced = true
                system + "\n\n" + text
            } else text
            sb.append("<start_of_turn>").append(role).append("\n").append(body).append("<end_of_turn>\n")
        }
        if (!systemPlaced) sb.append("<start_of_turn>user\n").append(system).append("<end_of_turn>\n")
        sb.append("<start_of_turn>model\n")
        return truncatePrompt(sb.toString())
    }

    /** A message `content` is a string in OpenAI's schema; an array of parts is accepted. */
    private fun contentOf(message: JSONObject): String {
        val raw = message.opt("content") ?: return ""
        if (raw is JSONArray) {
            val sb = StringBuilder()
            for (i in 0 until raw.length()) {
                sb.append(raw.optJSONObject(i)?.optString("text").orEmpty())
            }
            return sb.toString().trim()
        }
        return raw.toString().trim()
    }

    private fun truncatePrompt(prompt: String): String {
        if (prompt.length <= MAX_PROMPT_CHARS) return prompt
        val head = prompt.substring(0, HEAD_CHARS)
        val tail = prompt.substring(prompt.length - TAIL_CHARS)
        return "$head\n…\n$tail"
    }

    companion object {
        private const val TAG = "EverShelfLocalAi"

        /** The model this build runs. One, and it is a recipe model in the household's language. */
        const val MODEL_ID = "gemma3-1b-it-int4"
        private const val MODEL_LABEL = "Gemma 3 1B IT"
        private const val MODEL_BYTES = 554_661_243L
        private const val MIN_MODEL_BYTES = 100L * 1024 * 1024

        /** A 1B model in int4 needs ~1.5 GB while it generates: below 3 GB of RAM it swaps. */
        private const val MIN_RAM_MB = 3072
        private const val MIN_FREE_MB = 1500

        private const val MAX_TOKENS = 1024
        private const val MAX_PROMPT_CHARS = 2300
        /**
         * The cut keeps the HEAD (role + rules + the tool catalogue and its worked example)
         * and the TAIL (the newest observation + the question). The head used to be 900, which
         * ended inside the rules once the example was added (v2.8.2); 1250 keeps the whole
         * instruction, and 1050 is still more than one observation (CHAT_TOOL_OBSERVATION_CHARS
         * 900) plus the turn markers.
         */
        private const val HEAD_CHARS = 1250
        private const val TAIL_CHARS = 1050
        private const val GENERATE_TIMEOUT_S = 180L
        private const val LOOPBACK_PREFIX = "http://127.0.0.1:"

        /**
         * Where the model comes from, in order, with the SHA-256 the download is checked
         * against:
         *  - the LiteRT Community build on HuggingFace — the official one, but a GATED repo
         *    (401 without a HuggingFace token, which Settings accepts);
         *  - a public mirror of the very same file (same size, same digest), so a fresh
         *    install works without an account.
         * A household that hosts the file itself can paste its own URL in Settings: an
         * unknown URL is downloaded and kept, only the built-in ones are hash-checked.
         */
        private val SOURCES: List<Pair<String, String>> = listOf(
            "https://huggingface.co/litert-community/Gemma3-1B-IT/resolve/main/gemma3-1b-it-int4.task"
                to "e3d981c01aeaaac69a84ffa0d4be13281b3176731063f1bea1c9fe6887bd9dee",
            "https://huggingface.co/Ashash01/gemma3-1b-it-int4-litert/resolve/main/gemma3-1b-it-int4.task"
                to "e3d981c01aeaaac69a84ffa0d4be13281b3176731063f1bea1c9fe6887bd9dee",
        )
    }
}






