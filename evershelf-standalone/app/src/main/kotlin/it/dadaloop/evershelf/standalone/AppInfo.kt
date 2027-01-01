package it.dadaloop.evershelf.standalone

import android.content.Context
import org.json.JSONObject
import java.time.Instant
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.FormatStyle
import java.time.OffsetDateTime
import java.util.Locale

/**
 * Who the app is and what it carries — the one place the splash, the updater and the JS
 * bridge read the identity from.
 *
 * The version of the APK and the version of the payload inside it are the same number by
 * construction (`build-standalone.yml` passes `dist/payload-version.json` to both Gradle and
 * `assets/payload-version.json`, D19), but they come from different places at runtime: the
 * first from the package manager, the second from the asset, and only the second knows the
 * commit and the build date.
 */
internal object AppInfo {

    /** The public repository: the splash links to it, the updater reads the releases from it. */
    const val REPO_OWNER = "dadaloop82"
    const val REPO_NAME = "EverShelf"
    const val REPO_URL = "https://github.com/$REPO_OWNER/$REPO_NAME"
    /** The author shown on the splash. The account name — it is the one on the commits. */
    const val AUTHOR = "dadaloop82"

    /** The payload manifest the build script writes next to `payload.zip`. */
    private const val PAYLOAD_MANIFEST = "payload-version.json"

    /**
     * What the payload says about itself: `dist/payload-version.json` (see
     * `scripts/build-standalone-payload.sh`). `builtAt` is the commit time — the closest
     * honest answer to «when was this build made» that a reproducible build can give.
     */
    data class Payload(
        val version: String,
        val versionCode: Long,
        val commit: String,
        val builtAt: Instant?,
    )

    /** The payload bundle inside this APK, or null when the asset is missing or malformed. */
    fun payload(context: Context): Payload? = try {
        val text = context.assets.open(PAYLOAD_MANIFEST).bufferedReader().use { it.readText() }
        val json = JSONObject(text)
        Payload(
            version = json.optString("version"),
            versionCode = json.optLong("version_code", 0L),
            commit = json.optString("commit"),
            builtAt = builtAt(json),
        )
    } catch (e: Exception) {
        null
    }

    /** `source_date_epoch` first (an exact number), then the ISO `commit_date`. */
    private fun builtAt(json: JSONObject): Instant? {
        val epoch = json.optLong("source_date_epoch", 0L)
        if (epoch > 0L) return Instant.ofEpochSecond(epoch)
        val iso = json.optString("commit_date")
        if (iso.isEmpty()) return null
        return try {
            OffsetDateTime.parse(iso).toInstant()
        } catch (e: Exception) {
            null
        }
    }

    /** The version name of the installed APK (`2.5.3`), or "?" when the package is unreadable. */
    fun versionName(context: Context): String = try {
        @Suppress("DEPRECATION")
        val info = context.packageManager.getPackageInfo(context.packageName, 0)
        info.versionName.orEmpty().ifEmpty { "?" }
    } catch (e: Exception) {
        "?"
    }

    /** The `versionCode` of the installed APK. Compared against the release before installing. */
    fun versionCode(context: Context): Long = try {
        val info = context.packageManager.getPackageInfo(context.packageName, 0)
        @Suppress("DEPRECATION")
        if (info.longVersionCode != 0L) info.longVersionCode else info.versionCode.toLong()
    } catch (e: Exception) {
        0L
    }

    /**
     * A date the household reads, in its own language ("31 dic 2026"): the boot surface is
     * the first thing a phone shows, and an ISO timestamp is not a sentence.
     */
    fun formatBuildDate(instant: Instant?): String? {
        if (instant == null) return null
        return try {
            DateTimeFormatter.ofLocalizedDate(FormatStyle.MEDIUM)
                .withLocale(Locale.getDefault())
                .withZone(ZoneId.systemDefault())
                .format(instant)
        } catch (e: Exception) {
            DateTimeFormatter.ISO_LOCAL_DATE.withZone(ZoneId.systemDefault()).format(instant)
        }
    }
}
