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
adb logcat -c
adb shell am start -W -n "$ACTIVITY" >/dev/null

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
check 'EVPHPPROBE RESULT:PASS'          'the probe reported FAIL'

[ "$HTTP_CODE" = "200" ] || { echo "::error::curl through adb forward got HTTP $HTTP_CODE"; fail=1; }
grep -q 'php-ok' "$HTTP_OUT" || { echo "::error::the curl body is not the PHP response"; fail=1; }

if [ "$fail" -ne 0 ]; then
    echo "--- last 120 logcat lines ---"
    adb logcat -d | tail -120
    exit 1
fi
echo "PASS — libphp.so executed from nativeLibraryDir and served HTTP over loopback (port $PORT)"
