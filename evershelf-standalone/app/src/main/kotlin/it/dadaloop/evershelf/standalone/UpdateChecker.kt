package it.dadaloop.evershelf.standalone

import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.net.HttpURLConnection
import java.net.URL
import java.nio.charset.StandardCharsets

/**
 * What the boot surface asks GitHub while the runtime starts (2.6.0).
 *
 * Two different questions, deliberately kept apart:
 *
 *  - **the app**: is there a newer APK in the `standalone-alpha` pre-release? It carries the
 *    payload with it (the two versions are one number, D19), so an APK update is also a web
 *    update — and it is the only one the phone can install itself.
 *  - **EverShelf**: is there a newer release upstream than the payload inside this APK? A
 *    phone left on an old build must not be a silent dead end: the splash says so and shows
 *    what changed.
 *
 * Nothing here installs anything: [ApkInstaller] verifies the file first, and the check is
 * read-only. Every failure (offline, rate limit, malformed JSON) is `null` — «no update»,
 * never an error screen.
 */
internal object UpdateChecker {

    /** D32: the alias pre-release the phone download link points at. */
    const val RELEASE_TAG = "standalone-alpha"
    /** The two assets the workflow attaches to it (`build-standalone.yml`). */
    private const val VERSION_ASSET = "evershelf-standalone-version.json"
    private const val APK_ASSET = "evershelf-standalone.apk"

    private const val API_RELEASE =
        "https://api.github.com/repos/${AppInfo.REPO_OWNER}/${AppInfo.REPO_NAME}/releases/tags/$RELEASE_TAG"
    private const val DOWNLOAD_BASE =
        "https://github.com/${AppInfo.REPO_OWNER}/${AppInfo.REPO_NAME}/releases/download/$RELEASE_TAG/"
    private const val RAW_BASE =
        "https://raw.githubusercontent.com/${AppInfo.REPO_OWNER}/${AppInfo.REPO_NAME}"

    /** The changelog is 750 KB and grows: the head holds the last few releases. */
    private const val CHANGELOG_BYTES = 96 * 1024
    private const val JSON_BYTES = 64 * 1024
    private const val MAX_CHANGELOG_CHARS = 1_400
    private const val USER_AGENT = "EverShelf-Standalone"

    /** A newer APK on GitHub. */
    data class AppRelease(
        val version: String,
        val versionCode: Long,
        val apkUrl: String,
        val sha256: String,
        val changelog: String,
    )

    /** A newer EverShelf than the payload in this APK. */
    data class WebRelease(
        val version: String,
        val changelog: String,
    )

    // ── the app ────────────────────────────────────────────────────────────────

    /**
     * The APK to install, or null when this build is the newest.
     *
     * The version comes from the small `…-version.json` record the workflow writes next to
     * the APK (it has a `version_code`, which the tag alone cannot give); when that asset is
     * missing the tag `standalone-<version>` still answers, compared as a version string.
     */
    fun checkApp(currentVersion: String, currentVersionCode: Long): AppRelease? {
        val releaseJson = getText(API_RELEASE, JSON_BYTES)
            ?.let { runCatching { JSONObject(it) }.getOrNull() } ?: return null
        val tag = releaseJson.optString("tag_name")
        val body = releaseJson.optString("body").trim()

        val record = getText(DOWNLOAD_BASE + VERSION_ASSET, JSON_BYTES)
            ?.let { runCatching { JSONObject(it) }.getOrNull() }
        val version = record?.optString("version").orEmpty().ifEmpty {
            tag.removePrefix("standalone-").removePrefix("v")
        }
        if (version.isEmpty()) return null
        val versionCode = record?.optLong("version_code", 0L) ?: 0L
        if (!isNewer(version, versionCode, currentVersion, currentVersionCode)) return null

        return AppRelease(
            version = version,
            versionCode = versionCode,
            apkUrl = apkUrlOf(releaseJson),
            sha256 = record?.optString("sha256").orEmpty(),
            changelog = changelogSince(currentVersion, "standalone-$version") ?: body,
        )
    }

    /**
     * The asset URL must belong to OUR repository: the API answer is data, and a redirect to
     * somewhere else must not become an installer prompt (same guard as the kiosk updater).
     */
    private fun apkUrlOf(release: JSONObject): String {
        val assets = release.optJSONArray("assets")
        if (assets != null) {
            for (i in 0 until assets.length()) {
                val asset = assets.optJSONObject(i) ?: continue
                val url = asset.optString("browser_download_url")
                if (asset.optString("name") == APK_ASSET && isRepoUrl(url)) return url
            }
        }
        return DOWNLOAD_BASE + APK_ASSET
    }

    private fun isRepoUrl(url: String): Boolean =
        url.startsWith("https://github.com/${AppInfo.REPO_OWNER}/${AppInfo.REPO_NAME}/") ||
            url.startsWith("https://objects.githubusercontent.com/")

    // ── EverShelf (the payload) ────────────────────────────────────────────────

    /** A newer EverShelf than [bundledVersion] (the payload inside this APK), or null. */
    fun checkWeb(bundledVersion: String): WebRelease? {
        if (bundledVersion.isEmpty()) return null
        val manifest = getText("$RAW_BASE/main/manifest.json", JSON_BYTES)
            ?.let { runCatching { JSONObject(it) }.getOrNull() } ?: return null
        val version = manifest.optString("version")
        if (version.isEmpty() || !isNewerVersion(version, bundledVersion)) return null
        val changelog = changelogSince(bundledVersion, "v$version")
            ?: changelogSince(bundledVersion, "main")
            ?: ""
        return WebRelease(version, changelog)
    }

    // ── version comparison ─────────────────────────────────────────────────────

    /** `versionCode` first (it is the number Android installs by), the version string second. */
    fun isNewer(remoteVersion: String, remoteCode: Long, localVersion: String, localCode: Long): Boolean {
        if (remoteCode > 0L && localCode > 0L && remoteCode != localCode) return remoteCode > localCode
        return isNewerVersion(remoteVersion, localVersion)
    }

    /** `2.6.0` > `2.5.3`; anything unparsable is not newer. */
    fun isNewerVersion(remote: String, local: String): Boolean {
        val remoteParts = parts(remote)
        val localParts = parts(local)
        if (remoteParts.isEmpty() || localParts.isEmpty()) return false
        for (i in 0 until maxOf(remoteParts.size, localParts.size)) {
            val r = remoteParts.getOrElse(i) { 0 }
            val l = localParts.getOrElse(i) { 0 }
            if (r != l) return r > l
        }
        return false
    }

    private fun parts(version: String): List<Int> {
        val out = ArrayList<Int>(3)
        for (part in version.trim().removePrefix("v").split('.', '-', '+')) {
            out.add(part.filter(Char::isDigit).toIntOrNull() ?: return emptyList())
        }
        return out
    }

    // ── changelog ──────────────────────────────────────────────────────────────

    /** The CHANGELOG.md of a ref, cut down to the entries newer than [currentVersion]. */
    private fun changelogSince(currentVersion: String, ref: String): String? {
        val markdown = getText("$RAW_BASE/$ref/CHANGELOG.md", CHANGELOG_BYTES) ?: return null
        return extractChangelog(markdown, currentVersion).ifBlank { null }
    }

    /**
     * The `## [x.y.z] - date` sections of the Keep-a-Changelog file that are newer than
     * `current`, with the markdown noise (`**`, backticks, `###`) stripped: the dialog shows
     * plain text, not a renderer.
     */
    internal fun extractChangelog(markdown: String, current: String, maxChars: Int = MAX_CHANGELOG_CHARS): String {
        val out = StringBuilder()
        var keeping = false
        for (raw in markdown.lineSequence()) {
            val line = raw.trimEnd()
            if (line.startsWith("## [")) {
                val version = line.substringAfter('[').substringBefore(']').trim()
                keeping = version.isNotEmpty() && isNewerVersion(version, current)
                if (keeping) {
                    if (out.isNotEmpty()) out.append('\n')
                    out.append("v").append(version)
                    val date = line.substringAfter(']').trim().trim('-', ' ').trim()
                    if (date.isNotEmpty()) out.append(" · ").append(date)
                    out.append('\n')
                }
                continue
            }
            if (!keeping || line.startsWith("---")) continue
            val text = line
                .removePrefix("### ").removePrefix("#### ")
                .replace("**", "")
                .replace("`", "")
                .trim()
            if (text.isEmpty()) continue
            out.append(text).append('\n')
            if (out.length > maxChars) break
        }
        val text = out.toString().trim()
        return if (text.length <= maxChars) text else text.take(maxChars).trimEnd() + "…"
    }

    // ── HTTP ───────────────────────────────────────────────────────────────────

    /**
     * A GET with a hard cap on the body and short timeouts: the splash is waiting for this.
     * Null on anything that is not a 200 — offline, rate-limited, 404.
     */
    private fun getText(url: String, maxBytes: Int): String? {
        val connection = try {
            (URL(url).openConnection() as HttpURLConnection).apply {
                connectTimeout = 8_000
                readTimeout = 12_000
                instanceFollowRedirects = true
                setRequestProperty("Accept", "application/vnd.github+json, application/json, text/plain")
                setRequestProperty("User-Agent", USER_AGENT)
            }
        } catch (e: Exception) {
            return null
        }
        try {
            if (connection.responseCode != HttpURLConnection.HTTP_OK) return null
            connection.inputStream.use { input ->
                val out = ByteArrayOutputStream()
                val buffer = ByteArray(8 * 1024)
                var total = 0
                while (total < maxBytes) {
                    val read = input.read(buffer, 0, minOf(buffer.size, maxBytes - total))
                    if (read <= 0) break
                    out.write(buffer, 0, read)
                    total += read
                }
                return String(out.toByteArray(), StandardCharsets.UTF_8)
            }
        } catch (e: Exception) {
            return null
        } finally {
            connection.disconnect()
        }
    }
}
