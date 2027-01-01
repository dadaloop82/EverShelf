#!/usr/bin/env bash
#
# EverShelf — boot the standalone payload exactly the way the Android shell will, and
# check the answers end to end. This is the exit gate of phase P1
# (todo/STANDALONE-APP-PLAN.md, P1-T3): if this passes, the payload + `php -S` + router +
# loopback layout are sound and only the Android shell is left.
#
#   usage: scripts/check-standalone-loopback.sh [payload.zip]
#          default: dist/payload.zip — built on demand by scripts/build-standalone-payload.sh
#
# Reproduces the device layout of D9/D10/D11/D22 on the desktop:
#   $WORK/files/runtime/<version>/    the unzipped payload (the app's filesDir/runtime/<v>)
#   $WORK/files/data/                 every bit of state: DB, .env, backups/, logs/
#   runtime/<v>/data  -> ../../data   the two symlinks of D9
#   runtime/<v>/logs  -> ../../data/logs
#   files/data/.env                   rendered from the payload's env.template (D11/D28) — on the
#                                     device Kotlin does exactly this, once, on first boot
#   EVERSHELF_ENV_FILE=<.env>         exported to the php process, never read from the file
# Everything lives in a throw-away directory: the repository and the real `data/` are
# never touched, and the temporary directory is removed on exit.
#
# Nothing here needs the network, an emulator or an APK — only php, unzip, curl, python3.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ZIP="${1:-$ROOT/dist/payload.zip}"

WORK=""
SERVER_PID=""
cleanup() {
    if [ -n "$SERVER_PID" ]; then kill "$SERVER_PID" 2>/dev/null || true; fi
    if [ -n "$WORK" ]; then rm -rf "$WORK"; fi
}
trap cleanup EXIT

for tool in unzip php curl python3; do
    command -v "$tool" >/dev/null 2>&1 || { echo "check-standalone-loopback: missing tool: $tool" >&2; exit 2; }
done

if [ ! -f "$ZIP" ]; then
    echo "payload not found ($ZIP) — building it first"
    bash "$ROOT/scripts/build-standalone-payload.sh" >/dev/null
fi

VERSION="$(unzip -p "$ZIP" payload-version.json | python3 -c 'import json,sys;print(json.load(sys.stdin)["version"])')"
echo "EverShelf standalone loopback check — payload v$VERSION"
echo "  zip:    $ZIP ($(stat -c '%s' "$ZIP") bytes, sha256 $(sha256sum "$ZIP" | cut -d' ' -f1))"

# ── the device layout ────────────────────────────────────────────────────────
WORK="$(mktemp -d "${TMPDIR:-/tmp}/evershelf-loopback.XXXXXX")"
FILES="$WORK/files"
RUNTIME="$FILES/runtime/$VERSION"
mkdir -p "$RUNTIME" "$FILES/data/logs"
unzip -q "$ZIP" -d "$RUNTIME"

# D10: the seeds are copied into filesDir/data — here, on the first boot.
python3 - "$RUNTIME" "$FILES/data" <<'PY'
import json, os, shutil, sys
runtime, data = sys.argv[1], sys.argv[2]
with open(os.path.join(runtime, 'payload-seed-manifest.json'), encoding='utf-8') as handle:
    manifest = json.load(handle)
source = os.path.join(runtime, manifest['dir'])
for seed in manifest['seeds']:
    shutil.copyfile(os.path.join(source, seed['path']), os.path.join(data, seed['path']))
print('  seeds:  %d copied into files/data' % len(manifest['seeds']))
PY

# D9: the two symlinks that redirect ~100 `…/data/…` references with no code change.
ln -sfn ../../data "$RUNTIME/data"
ln -sfn ../../data/logs "$RUNTIME/logs"

# D11: on the device Kotlin writes this file. Here the payload's own `env.template` is
# rendered — the gate therefore tests the real file, and fails if a placeholder survives.
python3 - "$RUNTIME/env.template" "$FILES/data/.env" "it" <<'PY'
import re, sys
template, out, lang = sys.argv[1:4]
with open(template, encoding='utf-8') as handle:
    text = handle.read()
text = text.replace('__APP_LANG__', lang)
left = sorted(set(re.findall(r'__[A-Z_]+__', text)))
if left:
    sys.exit('check-standalone-loopback: unrendered placeholder(s): %s' % ', '.join(left))
with open(out, 'w', encoding='utf-8') as handle:
    handle.write(text)
PY
chmod 600 "$FILES/data/.env"

# The rendered file must be readable the way the router reads it (loadEnv() is what
# evershelfEnvFile() feeds): proves the template's keys parse. The keys the phone cannot
# work without are asserted one by one: without APP_LANG the app speaks English whatever
# the picker said, without SUPPORT_PAYPAL_URL «Dona ora» has nothing to open, without
# EVERSHELF_STANDALONE the app offers the integrations that need a server. There is no
# API_TOKEN any more (v2.7.0): a standalone install asks for no token at all.
for KEY in EVERSHELF_STANDALONE APP_LANG SUPPORT_PAYPAL_URL; do
    VAL="$(EVERSHELF_ENV_FILE="$FILES/data/.env" \
        php -r 'require $argv[1]; echo (loadEnv()[$argv[2]] ?? "");' \
        "$ROOT/api/lib/env.php" "$KEY")"
    [ -n "$VAL" ] || { echo "$KEY is empty in the rendered .env (env.template)" >&2; exit 2; }
    if [ "$KEY" = "EVERSHELF_STANDALONE" ]; then FLAG="$VAL"; fi
done
if grep -q '^API_TOKEN=' "$FILES/data/.env"; then
    echo "  FAIL   env.template still renders an API_TOKEN (v2.7.0: the standalone app needs none)" >&2
    exit 2
fi
echo "  env:    env.template rendered into files/data/.env (EVERSHELF_STANDALONE=$FLAG, APP_LANG, donation link; no API token)"

# The static half of the standalone gate (blocked routes, the hidden settings tabs, the
# AI left alone) — the runtime half is the api checks at the bottom of this script.
php "$ROOT/scripts/check-standalone-gate.php"

# D22: a port from the fixed range, the first one that is free.
PORT="$(python3 - <<'PY'
import socket
for port in range(47800, 47900):
    sock = socket.socket()
    try:
        sock.bind(('127.0.0.1', port))
    except OSError:
        continue
    finally:
        sock.close()
    print(port)
    break
PY
)"
[ -n "$PORT" ] || { echo "no free port in 47800-47899" >&2; exit 2; }
BASE="http://127.0.0.1:$PORT"
echo "  port:   $PORT (first free in the D22 range)"

# ── start the built-in server the way the shell does (D14: with the router) ──
LOGFILE="$WORK/server.log"
EVERSHELF_ENV_FILE="$FILES/data/.env" \
    php -S "127.0.0.1:$PORT" -t "$RUNTIME" "$RUNTIME/router.php" >"$LOGFILE" 2>&1 &
SERVER_PID=$!

ready=0
for _ in $(seq 1 60); do
    if curl -fsS -m 2 "$BASE/api/ping" >/dev/null 2>&1; then ready=1; break; fi
    sleep 0.25
done
if [ "$ready" != 1 ]; then
    echo "the server never answered on $BASE" >&2
    tail -20 "$LOGFILE" >&2
    exit 1
fi
echo

# ── the checks ───────────────────────────────────────────────────────────────
FAILED=0
TOTAL=0
ok()  { TOTAL=$((TOTAL + 1)); echo "  ok    $1"; }
nok() { TOTAL=$((TOTAL + 1)); FAILED=$((FAILED + 1)); echo "  FAIL  $1"; }

# expect <label> <expected-http> <body-needle|-> <curl args…>
expect() {
    local label="$1" want="$2" needle="$3"; shift 3
    local got
    got="$(curl -s -o "$WORK/body" -w '%{http_code}' -m 20 "$@")"
    if [ "$got" != "$want" ]; then
        nok "$label — expected HTTP $want, got $got: $(head -c 200 "$WORK/body")"
    elif [ "$needle" != "-" ] && ! grep -qF -- "$needle" "$WORK/body"; then
        nok "$label — HTTP $got but the body has no '$needle': $(head -c 200 "$WORK/body")"
    else
        ok "$label"
    fi
}

# expect_type <label> <url> <content-type substring>
expect_type() {
    local label="$1" url="$2" want="$3" got
    got="$(curl -s -o /dev/null -w '%{content_type}' -m 20 "$url")"
    case "$got" in
        *"$want"*) ok "$label ($got)" ;;
        *) nok "$label — content-type '$got', expected '$want'" ;;
    esac
}

# No token header anywhere: v2.7.0. The standalone app talks to its own loopback and the
# server asks for nothing (evershelfApiTokenRequired() is false with EVERSHELF_STANDALONE=1).
AUTH=()

# static files: served by the built-in server (D23), with the right MIME type (F19)
expect      "static: index.html"                 200 '-'                        "$BASE/"
expect_type "static: app.js is javascript"       "$BASE/assets/js/app.js"      'javascript'
expect_type "static: zbar.wasm is application/wasm" "$BASE/assets/vendor/zbar/zbar.wasm" 'application/wasm'
expect      "static: no directory listing"       404 '-'                        "$BASE/assets/"
expect      "static: /payload-seeds is not a state dir" 200 -                   "$BASE/payload-seeds/sale_units.json"

# the state must never be downloadable (D14)
expect      "/.env is 403"                       403 '-'                        "$BASE/.env"
expect      "/data/evershelf.db is 403"          403 '-'                        "$BASE/data/evershelf.db"
expect      "/logs is 403"                       403 '-'                        "$BASE/logs/evershelf.log"

# the API answers without any token, over the loopback origin (v2.7.0)
expect      "api: ping"                          200 '"ok":true'                "$BASE/api/ping"
expect      "api: get_settings with no token answers (no pairing)" 200 '"ai_enabled"' "$BASE/api/get_settings"
expect      "api: app_bootstrap asks for no token" 200 '"api_token_required":false' "$BASE/api/app_bootstrap"
expect      "api: get_settings with the token"   200 '"ai_enabled"'             "${AUTH[@]}" "$BASE/api/get_settings"
expect      "api: health_check sees a writable data dir" 200 '"data_dir":{"ok":true' "${AUTH[@]}" "$BASE/api/health_check"
expect      "api: health_check sees php + pdo_sqlite"    200 '"ext_pdo_sqlite":{'    "${AUTH[@]}" "$BASE/api/health_check"
# v2.6.2: a phone is not a server. The checks that describe a server's machine — the
# optional zip/intl extensions the bundled libphp.so does not compile in, the cron backups
# in data/backups/ — were the "3 warnings found" the boot rail showed on every start.
HC_BODY="$(curl -s -m 20 "${AUTH[@]}" "$BASE/api/health_check" || true)"
for gone in ext_zip ext_intl data_backups; do
    case "$HC_BODY" in
        *"\"$gone\""*) nok "api: health_check still reports $gone standalone" ;;
        *)             ok  "api: health_check drops $gone standalone" ;;
    esac
done
expect      "api: save_settings writes"          200 '"success":true'           "${AUTH[@]}" -H 'Content-Type: application/json' \
                                                 -d '{"dark_mode":"dark"}' "$BASE/api/save_settings"
expect      "api: the write is read back"        200 '"dark_mode":"dark"'       "${AUTH[@]}" "$BASE/api/get_settings"

# The standalone gate (api/lib/standalone.php): an integration that talks to another
# machine answers the honest no-op, the LAN discovery beacon is off, and the AI — the one
# online feature a phone keeps — is NOT blocked.
expect      "api: a server-only integration answers the standalone no-op" 200 '"standalone":true' \
                                                 "${AUTH[@]}" -H 'X-EverShelf-Request: 1' \
                                                 -H 'Content-Type: application/json' \
                                                 -d '{}' "$BASE/api/notify_test"
expect      "api: the Health Bridge beacon is off" 200 '"standalone":true'          "$BASE/api/health_bridge_hello"
AI_BODY="$(curl -s -m 30 "${AUTH[@]}" "$BASE/api/ai_test" || true)"
case "$AI_BODY" in
    *'"standalone":true'*) nok "api: the AI was blocked by the standalone gate (ai_test)" ;;
    *) ok "api: the AI is not blocked standalone (ai_test)" ;;
esac

# the state really lives in files/data, through the symlinks of D9
if [ -s "$FILES/data/evershelf.db" ]; then
    ok "the database was created in files/data ($(stat -c '%s' "$FILES/data/evershelf.db") bytes)"
else
    nok "no database in files/data"
fi
if [ "$(readlink -f "$RUNTIME/data/evershelf.db")" = "$(readlink -f "$FILES/data/evershelf.db")" ]; then
    ok "runtime/<v>/data/evershelf.db resolves to the same file (D9 symlink)"
else
    nok "runtime/<v>/data/evershelf.db does not resolve to files/data/evershelf.db"
fi
if compgen -G "$FILES/data/logs/evershelf_*.log" >/dev/null; then
    ok "the log file landed in files/data/logs"
else
    nok "no log file in files/data/logs (api/logger.php writes to dirname(__DIR__)/logs)"
fi
if [ -f "$FILES/data/seasonal_produce_it.json" ]; then
    ok "the seeds are in files/data (D10)"
else
    nok "the seeds were not copied into files/data"
fi
# the .env of D11 is honoured: the app must not mint a second token and ask for pairing
if [ -e "$FILES/data/api_token_autogen.json" ]; then
    nok "the app minted data/api_token_autogen.json — .env was not honoured"
else
    ok "no pairing token was minted (D11)"
fi

echo
if [ "$FAILED" -gt 0 ]; then
    echo "FAILED: $FAILED of $TOTAL checks"
    echo "— last lines of the server log:"
    tail -15 "$LOGFILE"
    exit 1
fi
echo "PASS — $TOTAL checks: the payload boots and answers exactly as on the device (v$VERSION, port $PORT)"
