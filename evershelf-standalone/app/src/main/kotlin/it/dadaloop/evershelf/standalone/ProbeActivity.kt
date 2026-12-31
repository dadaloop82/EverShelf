package it.dadaloop.evershelf.standalone

import android.app.Activity
import android.os.Bundle
import android.util.Log
import java.io.File

/**
 * P0-T2: the whole activity is the probe (see PhpProbe for what it asserts).
 *
 * Nothing is shown on screen on purpose — the verdict is a transcript, not a UI:
 *   * every line goes to logcat under the tag `EvershelfProbe` (that is what the CI harness
 *     greps, and what a human sees with `adb logcat -s EvershelfProbe:I`);
 *   * the same lines are written to `files/probe-result.txt`, readable afterwards with
 *     `adb shell run-as it.dadaloop.evershelf.standalone.dev cat files/probe-result.txt`.
 *
 * Launch it with `adb shell am start -n <pkg>/it.dadaloop.evershelf.standalone.ProbeActivity`.
 */
class ProbeActivity : Activity() {

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        Thread {
            val transcript = StringBuilder()
            val log: (String) -> Unit = { line ->
                synchronized(transcript) { transcript.appendLine(line) }
                Log.i(TAG, line)
            }
            val ok = try {
                PhpProbe(this, log).run()
            } catch (t: Throwable) {
                // An exec() refused by SELinux surfaces as IOException/Permission denied here:
                // report it as a normal verdict instead of crashing the process.
                log("EVPHPPROBE step-failed:exception ${t.javaClass.simpleName}: ${t.message}")
                false
            }
            log("EVPHPPROBE RESULT:" + if (ok) "PASS" else "FAIL")
            File(filesDir, RESULT_FILE).writeText(transcript.toString())
            runOnUiThread { finish() }
        }.start()
    }

    private companion object {
        const val TAG = "EvershelfProbe"
        const val RESULT_FILE = "probe-result.txt"
    }
}
