#!/usr/bin/env bash
# standalone-poc-emulator.sh — P0-T2: prove that the PHP runtime runs inside the Android app.
#
# This runs ON the CI runner with an emulator already attached (the workflow starts it with
# reactivecircus/android-emulator-runner). It asserts, in order:
#
#   1. the APK installs and ProbeActivity starts
#   2. libphp.so exec()ed from nativeLibraryDir prints its version and the D7 module set
#   3. `-r` writes a row into SQLite inside the app sandbox (PDO)
#   4. `libphp.so -S 127.0.0.1:<port>` answers HTTP from a *second* process, reading the
#      database the first one wrote
#   5. the same port, forwarded with `adb forward`, is served to curl on the host
#
# The app itself is the judge: every assertion is an `EVPHPPROBE ...` line it logs (PhpProbe.kt).
# This script only greps, and prints the whole transcript so a failure is readable in the log.
#
# Usage: standalone-poc-emulator.sh <path-to-app-debug.apk>
set -euo pipefail

APK="${1:?usage: standalone-poc-emulator.sh <path-to-app-debug.apk>}"
PKG="it.dadaloop.evershelf.standalone.dev"
ACTIVITY="$PKG/it.dadaloop.evershelf.standalone.ProbeActivity"
TAG="EvershelfProbe"
RESULT_FILE="probe-result.txt"   # files/probe-result.txt inside the app sandbox
LOG="${TMPDIR:-/tmp}/standalone-poc-logcat.txt"
HTTP_OUT="${TMPDIR:-/tmp}/standalone-poc-http.txt"
PORT=""

die() { printf 'standalone-poc: %s\n' "$*" >&2; exit 1; }
probe_lines() { adb logcat -d -s "$TAG:I" 2>/dev/null | grep 'EVPHPPROBE' || true; }

[ -f "$APK" ] || die "APK not found: $APK"

adb wait-for-device
for _ in $(seq 1 60); do
    [ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = "1" ] && break
    sleep 2
done
[ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = "1" ] \
    || die "the emulator never finished booting"
echo "device: Android $(adb shell getprop ro.build.version.release | tr -d '\r')" \
     "(API $(adb shell getprop ro.build.version.sdk | tr -d '\r')," \
     "$(adb shell getprop ro.product.cpu.abi | tr -d '\r'))"

adb install -r -t "$APK"

# Wake and unlock first. The headless emulator boots to the keyguard, and an activity started
# behind it is never visible: Android marks the app cached, the cached-app freezer suspends its
# threads and netd tears its sockets down. PoC run #9 lost its `RESULT:` line exactly this way —
# every functional assertion had passed, then the 30 s sleep in PhpProbe never woke up.
adb shell svc power stayon true || true
adb shell settings put system screen_off_timeout 1800000 || true
adb shell input keyevent KEYCODE_WAKEUP || true
adb shell wm dismiss-keyguard || true
adb shell input keyevent 82 || true

adb logcat -c
adb shell am start -W -n "$ACTIVITY" >/dev/null
sleep 2
# Whatever is on top proves the probe really is the foreground app (not frozen, not covered).
echo "foreground: $(adb shell dumpsys activity activities 2>/dev/null \
    | grep -m1 -o 'ResumedActivity.*' || echo '(unknown)')"

# The app picks a free port and logs it as soon as the CLI server answers it.
for _ in $(seq 1 90); do
    PORT=$(probe_lines | sed -n 's/.*EVPHPPROBE listening:\([0-9][0-9]*\).*/\1/p' | tail -1)
    [ -n "$PORT" ] && break
    sleep 1
done
if [ -z "$PORT" ]; then
    probe_lines || true
    die "the app never logged a listening port — the CLI server did not come up"
fi
echo "app-side server: 127.0.0.1:$PORT (inside the emulator)"

# Host-side request: the plan asks for curl, and curl is on the runner, not in the image.
adb forward "tcp:$PORT" "tcp:$PORT"
HTTP_CODE=$(curl -sS -m 15 -o "$HTTP_OUT" -w '%{http_code}' "http://127.0.0.1:$PORT/" || true)
echo "curl http://127.0.0.1:$PORT/ -> $HTTP_CODE $(cat "$HTTP_OUT" 2>/dev/null || true)"

# The server stays up for a 30 s shell window, then the app prints its verdict.
for _ in $(seq 1 120); do
    grep -q 'EVPHPPROBE RESULT:' <<<"$(probe_lines)" && break
    sleep 1
done
probe_lines > "$LOG"
cat "$LOG"

fail=0
check() { # check <pattern> <message>
    grep -q "$1" "$LOG" || { echo "::error::$2"; fail=1; }
}
check 'EVPHPPROBE cli-version:PHP 8\.'  'libphp.so did not report a PHP 8 version (exec() from nativeLibraryDir failed?)'
check 'EVPHPPROBE modules:ok'           'the D7 extension set is incomplete in the binary'
check 'EVPHPPROBE pdo:driver=sqlite'    'PDO could not write SQLite inside the app sandbox'
check 'EVPHPPROBE http-status:200'      'the CLI server did not answer the HTTP request'
# v2.7.4: the runtime reaches the internet over HTTPS on a device, with the payload's CA
# bundle (`cacert.pem`). Without this line the app answers «non trovato» for every barcode:
# `OPENSSLDIR` in the cross-compiled binary is the CI path it was built in, `-n` loads no
# php.ini, and every certificate check failed. A red line here is either the CA bundle or the
# emulator's network — the `https-control:` line next to it tells the two apart.
check 'EVPHPPROBE https:ok'             'libphp.so could not reach Open Food Facts over HTTPS (CA bundle or network)'
check 'EVPHPPROBE RESULT:PASS'          'the probe reported FAIL'

[ "$HTTP_CODE" = "200" ] || { echo "::error::curl through adb forward got HTTP $HTTP_CODE"; fail=1; }
grep -q 'php-ok' "$HTTP_OUT" || { echo "::error::the curl body is not the PHP response"; fail=1; }

if [ "$fail" -ne 0 ]; then
    # The transcript is flushed on disk after every line (ProbeActivity), so even a frozen or
    # killed app leaves the evidence behind.
    echo "--- probe transcript on disk ---"
    adb shell run-as "$PKG" cat "files/$RESULT_FILE" 2>/dev/null || echo '(unreadable)'
    echo "--- app process ---"
    echo "pid: $(adb shell pidof "$PKG" 2>/dev/null || echo 'not running')"
    echo "--- probe / app / crash logcat ---"
    adb logcat -d 2>/dev/null \
        | grep -iE 'EvershelfProbe|dadaloop|AndroidRuntime|FATAL|freez' | tail -80 || true
    echo "--- last 120 logcat lines ---"
    adb logcat -d | tail -120
    exit 1
fi
echo "PASS — libphp.so executed from nativeLibraryDir and served HTTP over loopback (port $PORT)"
