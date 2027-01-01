package it.dadaloop.evershelf.standalone

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInstaller
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import java.io.File
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest

/**
 * The install half of the standalone updater (2.6.0), the same shape the kiosk and the
 * health bridge already use: download, prove the file, hand it to PackageInstaller.
 *
 * An update is the only download that ends in an installer, so everything is verified before
 * the phone is asked for the permission to install it: the SHA-256 the CI published with the
 * release, our package name, a HIGHER versionCode and the SAME signing certificate as the
 * running app. A file that fails any of these is deleted — never kept around for a retry.
 */
internal object ApkInstaller {

    private const val APK_NAME = "evershelf-standalone.apk"

    /** Where the verified APK waits for the user answer (Settings → install unknown apps). */
    private fun updateDir(context: Context): File = File(context.filesDir, "updates").apply { mkdirs() }

    /** Blocking download with progress in percent. Null on any failure (the file is removed). */
    fun download(context: Context, url: String, onProgress: (Int) -> Unit): File? {
        if (!url.startsWith("https://")) return null
        val dest = File(updateDir(context), APK_NAME)
        if (dest.exists()) dest.delete()
        val connection = try {
            (URL(url).openConnection() as HttpURLConnection).apply {
                connectTimeout = 10_000
                readTimeout = 30_000
                instanceFollowRedirects = true
                setRequestProperty("User-Agent", "EverShelf-Standalone")
            }
        } catch (e: Exception) {
            return null
        }
        try {
            if (connection.responseCode != HttpURLConnection.HTTP_OK) return null
            val total = connection.contentLengthLong
            var done = 0L
            var lastPercent = -1
            connection.inputStream.use { input ->
                dest.outputStream().buffered().use { out ->
                    val buffer = ByteArray(64 * 1024)
                    while (true) {
                        val read = input.read(buffer)
                        if (read <= 0) break
                        out.write(buffer, 0, read)
                        done += read
                        if (total > 0) {
                            val percent = ((done * 100) / total).toInt().coerceIn(0, 100)
                            if (percent != lastPercent) {
                                lastPercent = percent
                                onProgress(percent)
                            }
                        }
                    }
                }
            }
            if (total > 0 && done != total) {
                dest.delete()
                return null
            }
            onProgress(100)
            return dest
        } catch (e: Exception) {
            dest.delete()
            return null
        } finally {
            connection.disconnect()
        }
    }

    /**
     * The APK a previous attempt already downloaded and verified, or null (v2.7.2).
     *
     * A boot that halted on the update and is retried — the household cancelled the system
     * dialog, or came back from the permission page — must not pull 38 MB again: the file is
     * still there and [verify] proves it once more (`verify` deletes a file it refuses, so a
     * bad leftover cannot survive the retry).
     */
    fun cached(context: Context, expectedSha256: String): File? {
        val file = File(updateDir(context), APK_NAME)
        if (!file.isFile) return null
        return if (verify(context, file, expectedSha256) == null) file else null
    }

    /**
     * Proves [apk] is OUR next version. Returns null when it is safe to install, or a short
     * lowercase reason (`not_an_apk`, `signer_mismatch`…) after deleting the file.
     */
    fun verify(context: Context, apk: File, expectedSha256: String): String? {
        if (!apk.isFile || apk.length() < 1_000_000L) {
            apk.delete()
            return "file_missing"
        }
        val header = ByteArray(2)
        val isZip = try {
            apk.inputStream().use { it.read(header) }
            header[0] == 'P'.code.toByte() && header[1] == 'K'.code.toByte()
        } catch (e: Exception) {
            false
        }
        if (!isZip) {
            apk.delete()
            return "not_an_apk"
        }
        // The CI publishes the sha256 of the exact APK it attached (build-standalone.yml).
        if (expectedSha256.isNotEmpty() && !sha256(apk).equals(expectedSha256, ignoreCase = true)) {
            apk.delete()
            return "sha256_mismatch"
        }
        val pm = context.packageManager
        val archive = try {
            pm.getPackageArchiveInfo(apk.absolutePath, PackageManager.GET_SIGNING_CERTIFICATES)
        } catch (e: Exception) {
            null
        }
        if (archive == null || archive.packageName != context.packageName) {
            apk.delete()
            return "wrong_package"
        }
        if (archive.longVersionCode > 0L && archive.longVersionCode <= AppInfo.versionCode(context)) {
            apk.delete()
            return "not_newer"
        }
        val installedSigner = signerFingerprint(context, null)
        val archiveSigner = signerFingerprint(context, apk.absolutePath)
        if (installedSigner.isBlank() || archiveSigner.isBlank() || installedSigner != archiveSigner) {
            apk.delete()
            return "signer_mismatch"
        }
        return null
    }

    private fun sha256(file: File): String = try {
        val digest = MessageDigest.getInstance("SHA-256")
        file.inputStream().use { input ->
            val buffer = ByteArray(64 * 1024)
            while (true) {
                val read = input.read(buffer)
                if (read <= 0) break
                digest.update(buffer, 0, read)
            }
        }
        digest.digest().joinToString("") { "%02x".format(it) }
    } catch (e: Exception) {
        ""
    }

    private fun signerFingerprint(context: Context, apkPath: String?): String = try {
        val pm = context.packageManager
        val info = if (apkPath == null) {
            pm.getPackageInfo(context.packageName, PackageManager.GET_SIGNING_CERTIFICATES)
        } else {
            pm.getPackageArchiveInfo(apkPath, PackageManager.GET_SIGNING_CERTIFICATES) ?: return ""
        }
        val signers = info.signingInfo?.apkContentsSigners ?: return ""
        val cert = signers.firstOrNull()?.toByteArray() ?: return ""
        MessageDigest.getInstance("SHA-256").digest(cert).joinToString("") { "%02x".format(it) }
    } catch (e: Exception) {
        ""
    }

    /** Whether Android will let this app open the installer (the «install unknown apps» grant). */
    fun canInstall(context: Context): Boolean = try {
        context.packageManager.canRequestPackageInstalls()
    } catch (e: Exception) {
        true
    }

    /** The system page for «install unknown apps» of this app. */
    fun openInstallPermission(context: Context) {
        try {
            context.startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                Uri.parse("package:${context.packageName}")).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        } catch (e: Exception) {
            try {
                context.startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            } catch (ignored: Exception) {
                // No settings app (a stripped ROM): the caller reports the failure instead.
            }
        }
    }

    /**
     * Hands the verified APK to PackageInstaller — the path Android 14+ accepts for a
     * self-update, and the one that does not need a file:// Uri. Null when the session
     * started, else a short reason.
     */
    fun install(context: Context, apk: File): String? = try {
        val installer = context.packageManager.packageInstaller
        val params = PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            params.setInstallReason(PackageManager.INSTALL_REASON_USER)
        }
        val sessionId = installer.createSession(params)
        val session = installer.openSession(sessionId)
        try {
            apk.inputStream().use { input ->
                session.openWrite("package", 0, apk.length()).use { out ->
                    input.copyTo(out)
                    session.fsync(out)
                }
            }
            // API 31+ requires an explicit mutability flag; the installer fills the intent in.
            val flags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                PendingIntent.FLAG_MUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
            } else {
                PendingIntent.FLAG_UPDATE_CURRENT
            }
            val result = Intent(context, InstallResultReceiver::class.java)
                .putExtra(InstallResultReceiver.EXTRA_SESSION, sessionId)
            session.commit(PendingIntent.getBroadcast(context, sessionId, result, flags).intentSender)
        } catch (e: Exception) {
            runCatching { session.abandon() }
            throw e
        }
        null
    } catch (e: Exception) {
        e.javaClass.simpleName
    }
}
