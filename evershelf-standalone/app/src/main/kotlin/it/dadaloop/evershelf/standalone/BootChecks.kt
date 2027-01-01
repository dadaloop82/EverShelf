package it.dadaloop.evershelf.standalone

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.Build
import android.os.StatFs
import java.io.File

/**
 * The checks the boot surface runs before it starts anything (2.6.0).
 *
 * Every one of them is a way the first alpha failed on a real phone, turned into a sentence
 * the user can read *before* the app dies with a stack trace in logcat: an x86 emulator with
 * no ARM translation (no `libphp.so`), a 32-bit phone, an APK whose assets were stripped,
 * a data partition with no room to unpack 25 MB of payload.
 *
 * A check never throws: a check that cannot answer is a failed check, not a crashed splash.
 */
internal object BootChecks {

    /** Below this the payload cannot be unpacked; the runtime needs ~25 MB plus the database. */
    private const val MIN_FREE_BYTES = 40L * 1024 * 1024

    /** One row of the checklist. `label` is a string resource: the splash is localized. */
    data class Result(
        val label: Int,
        val ok: Boolean,
        val detail: String = "",
        /** A failed blocking check stops the boot; a warning one does not. */
        val blocking: Boolean = true,
    )

    /** Runs every check, in the order the splash lists them. Blocking call — off the UI thread. */
    fun run(context: Context): List<Result> = listOf(
        androidVersion(),
        abi(),
        runtime(context),
        payload(context),
        storage(context),
        writable(context),
    )

    /** minSdk is 28, but a sideloaded build can arrive on anything: say it, do not crash. */
    private fun androidVersion(): Result {
        val ok = Build.VERSION.SDK_INT >= Build.VERSION_CODES.P
        val detail = "Android ${Build.VERSION.RELEASE} (API ${Build.VERSION.SDK_INT})"
        return Result(R.string.check_android, ok, detail)
    }

    /** Only arm64-v8a ships libphp.so: an x86 emulator needs the ARM translation. */
    private fun abi(): Result {
        val abis = Build.SUPPORTED_ABIS ?: emptyArray()
        val ok = abis.contains("arm64-v8a")
        return Result(R.string.check_abi, ok, abis.joinToString(", "))
    }

    /**
     * D5: the PHP binary is the APK's own `libphp.so`, the only executable place Android
     * still allows. Missing means a broken install or an ABI we do not ship.
     */
    private fun runtime(context: Context): Result {
        val file = File(context.applicationInfo.nativeLibraryDir, "libphp.so")
        val ok = file.isFile && file.length() > 1_000_000L
        val detail = if (ok) "${file.length() / (1024 * 1024)} MB" else file.absolutePath
        return Result(R.string.check_runtime, ok, detail)
    }

    /** `assets/payload.zip` + its manifest: the payload is the app, without it there is no UI. */
    private fun payload(context: Context): Result {
        val version = AppInfo.payload(context)?.version.orEmpty()
        val hasZip = try {
            context.assets.open("payload.zip").use { it.read() >= 0 }
        } catch (e: Exception) {
            false
        }
        val ok = hasZip && version.isNotEmpty()
        val detail = if (ok) "v$version" else if (!hasZip) "payload.zip" else "payload-version.json"
        return Result(R.string.check_payload, ok, detail)
    }

    /** D21: the payload is unpacked into filesDir — 25 MB + the database + a backup of it. */
    private fun storage(context: Context): Result {
        val free = try {
            StatFs(context.filesDir.absolutePath).availableBytes
        } catch (e: Exception) {
            -1L
        }
        val ok = free < 0 || free >= MIN_FREE_BYTES
        val detail = if (free < 0) "" else "${free / (1024 * 1024)} MB"
        return Result(R.string.check_storage, ok, detail)
    }

    /** The payload's `data/` lives in filesDir: if we cannot write there, nothing can. */
    private fun writable(context: Context): Result {
        val probe = File(context.filesDir, ".boot-probe")
        val ok = try {
            probe.writeText("ok")
            val read = probe.readText() == "ok"
            probe.delete()
            read
        } catch (e: Exception) {
            probe.delete()
            false
        }
        return Result(R.string.check_write, ok, context.filesDir.absolutePath)
    }

    /**
     * Whether the update checks can reach GitHub. Asked through the platform's own answer
     * (not by pinging anything): offline is a normal state, not an error.
     */
    fun isOnline(context: Context): Boolean = try {
        val manager = context.getSystemService(Context.CONNECTIVITY_SERVICE) as? ConnectivityManager
            ?: return false
        val network = manager.activeNetwork ?: return false
        val capabilities = manager.getNetworkCapabilities(network) ?: return false
        capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET) &&
            capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
    } catch (e: Exception) {
        false
    }
}
