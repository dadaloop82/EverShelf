#!/usr/bin/env bash
#
# EverShelf — build the payload of the standalone Android app.
#
# Spec: docs/ANDROID-STANDALONE-APP.md · decisions: todo/STANDALONE-APP-PLAN.md (D9-D14, D21)
#
#   usage: scripts/build-standalone-payload.sh [output-dir]     (default: dist/)
#
# Output:
#   payload.zip                  the payload — deterministic: entries sorted, mtime = the
#                                commit date, `zip -X` (no uid/gid, no extended timestamps).
#                                Two builds of the same commit are byte-identical.
#   payload-version.json         the release record: the same object that lives INSIDE the
#                                zip plus `zip_sha256` / `zip_bytes`
#   payload-seed-manifest.json   (inside the zip) the `data/` seeds the shell copies into
#                                filesDir/data on first boot and after every payload update (D10)
#
# What goes in (D21): index.html, manifest.json, sw.js, LICENSE, .env.example, api/, assets/,
# translations/, the 18 `data/` seeds (shipped under `payload-seeds/`, see D25),
# standalone/router.php (renamed to `router.php` at the payload root, so the shell only has
# to run `php -S … router.php` — D14), standalone/env.template (renamed to `env.template`,
# the file the shell renders into filesDir/data/.env on first boot — D11) and
# standalone/cacert.pem (renamed to `cacert.pem`: Mozilla's roots, the HTTPS trust store the
# cross-compiled PHP has no other way to find — v2.7.3).
# What stays out: assets/vendor/transformers/** (24 MB MiniLM, downloaded on demand),
# docs/, scripts/, screenshots/, evershelf-*/, mcp-server/, docker/, node_modules/, tests,
# .git/ — and, by construction, everything git does not track: `data/evershelf.db*`,
# `.env`, `data/backups/`, `data/logs/`, `data/rate_limits/`, the *untracked* `*.min.js`
# / `*.min.css` of the dev tree (production does not ship them either).
#
# The list comes from `git ls-files` (the index) but the bytes come from the working tree:
# the payload is "the code as it is now", exactly like the deploy, so an edit does not need
# a commit to be testable. A file that is neither tracked nor added is invisible here — that
# is the point (it also means: `git add` a new payload file before building).
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$ROOT/dist}"

# ── the payload, per D21 ─────────────────────────────────────────────────────
INCLUDE_PATHS=(index.html manifest.json sw.js LICENSE .env.example api assets translations data)
EXCLUDE_PREFIXES=("assets/vendor/transformers/")
ROUTER_SRC="standalone/router.php"   # shipped at the payload root (D14)
ROUTER_DST="router.php"
ENV_TEMPLATE_SRC="standalone/env.template"   # the .env the shell renders on first boot (D11)
ENV_TEMPLATE_DST="env.template"
CA_BUNDLE_SRC="standalone/cacert.pem"        # Mozilla's roots: PHP's HTTPS trust store (v2.7.3)
CA_BUNDLE_DST="cacert.pem"

die()  { echo "build-standalone-payload: $*" >&2; exit 1; }
note() { echo "  $*"; }

for tool in git zip python3 sha256sum install; do
    command -v "$tool" >/dev/null 2>&1 || die "missing tool: $tool"
done
[ -f "$ROOT/$ROUTER_SRC" ] || die "missing $ROUTER_SRC (the payload router, D14)"
[ -f "$ROOT/$ENV_TEMPLATE_SRC" ] || die "missing $ENV_TEMPLATE_SRC (the device .env, D11)"
[ -f "$ROOT/$CA_BUNDLE_SRC" ] || die "missing $CA_BUNDLE_SRC (the HTTPS trust store of the phone's PHP, v2.7.3)"

cd "$ROOT"

# ── identity: version, commit, timestamps ────────────────────────────────────
# The version is manifest.json's — the same value `_appVersion()` returns to the SPA
# (api/index.php:26441). versionCode is derived, never typed (D19).
VERSION="$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1],encoding="utf-8"))["version"])' "$ROOT/manifest.json")"
IFS=. read -r V_MAJOR V_MINOR V_PATCH <<< "$VERSION"
case "$V_MAJOR$V_MINOR$V_PATCH" in
    *[!0-9]*|"") die "manifest.json version is not X.Y.Z: '$VERSION'" ;;
esac
VERSION_CODE=$(( 10#$V_MAJOR * 10000000 + 10#$V_MINOR * 100000 + 10#$V_PATCH * 1000 + 900 ))

COMMIT="$(git rev-parse --short HEAD)"
COMMIT_DATE="$(git show -s --format=%cI HEAD)"
SOURCE_DATE_EPOCH="$(git show -s --format=%ct HEAD)"

# The `?v=` stamp of index.html is the cache key of every asset in the WebView (D23).
ASSET_STAMP="$(grep -o '?v=[0-9A-Za-z]*' index.html | head -1 | cut -d= -f2 || true)"
[ -n "$ASSET_STAMP" ] || die "no ?v= asset stamp found in index.html (run scripts/bump-version.sh)"

echo "EverShelf standalone payload — v$VERSION (versionCode $VERSION_CODE), commit $COMMIT"

# ── the file list ────────────────────────────────────────────────────────────
STAGE="$(mktemp -d "${TMPDIR:-/tmp}/evershelf-payload.XXXXXX")"
trap 'rm -rf "$STAGE"' EXIT

files=()
seeds=()
skipped_vendor=0
skipped_data=0
while IFS= read -r -d '' path; do
    skip=0
    for prefix in "${EXCLUDE_PREFIXES[@]}"; do
        case "$path" in "$prefix"*) skip=1 ;; esac
    done
    if [ "$skip" = 1 ]; then skipped_vendor=$((skipped_vendor + 1)); continue; fi
    case "$path" in
        data/*)
            # The `data/` seeds ship under `payload-seeds/`, NOT under `data/`: in the
            # runtime layout `runtime/<v>/data` is the symlink to filesDir/data (D9), so the
            # payload must not occupy that name (D25). `.gitkeep` / `.htaccess` are
            # repository artifacts and stay behind.
            case "$path" in
                *.json) seeds+=("$path") ;;
                *) skipped_data=$((skipped_data + 1)) ;;
            esac
            ;;
        *) files+=("$path") ;;
    esac
done < <(git ls-files -z -- "${INCLUDE_PATHS[@]}")

[ "${#files[@]}" -gt 0 ] || die "git ls-files returned nothing — am I in the right directory?"

for path in "${files[@]}"; do
    [ -f "$ROOT/$path" ] || die "tracked but missing on disk: $path"
    install -D -m 644 "$ROOT/$path" "$STAGE/$path"
done
install -D -m 644 "$ROOT/$ROUTER_SRC" "$STAGE/$ROUTER_DST"
install -D -m 644 "$ROOT/$ENV_TEMPLATE_SRC" "$STAGE/$ENV_TEMPLATE_DST"
install -D -m 644 "$ROOT/$CA_BUNDLE_SRC" "$STAGE/$CA_BUNDLE_DST"
for path in "${seeds[@]}"; do
    [ -f "$ROOT/$path" ] || die "tracked but missing on disk: $path"
    install -D -m 644 "$ROOT/$path" "$STAGE/payload-seeds/${path#data/}"
done

note "files: ${#files[@]} (+router, +env.template, +cacert.pem) + ${#seeds[@]} seeds · skipped: $skipped_vendor transformers, $skipped_data data/ artifacts"

# ── the seed manifest (D10) ──────────────────────────────────────────────────
python3 - "$STAGE" "$VERSION" <<'PY'
import hashlib, json, os, sys

stage, version = sys.argv[1], sys.argv[2]
data_dir = os.path.join(stage, 'payload-seeds')
seeds = []
for name in sorted(os.listdir(data_dir)):
    if not name.endswith('.json'):
        continue
    path = os.path.join(data_dir, name)
    with open(path, 'rb') as handle:
        digest = hashlib.sha256(handle.read()).hexdigest()
    seeds.append({'path': name, 'bytes': os.path.getsize(path), 'sha256': digest})
if not seeds:
    sys.exit('build-standalone-payload: no data/ seeds found')
manifest = {
    'payload_version': version,
    'dir': 'payload-seeds',
    'note': 'copied into filesDir/data by the shell on first boot and after every payload update',
    'seeds': seeds,
}
with open(os.path.join(stage, 'payload-seed-manifest.json'), 'w', encoding='utf-8') as handle:
    json.dump(manifest, handle, indent=2, ensure_ascii=False)
    handle.write('\n')
print('  seeds: %d (%d bytes)' % (len(seeds), sum(s['bytes'] for s in seeds)))
PY

# ── the payload record (lives inside the zip) ────────────────────────────────
shipped_files=0
shipped_bytes=0
while IFS= read -r -d '' path; do
    case "$path" in ./payload-version.json|./payload-seed-manifest.json) continue ;; esac
    shipped_files=$((shipped_files + 1))
    shipped_bytes=$((shipped_bytes + $(stat -c '%s' "$STAGE/$path")))
done < <(cd "$STAGE" && find . -type f -print0)

python3 - "$STAGE/payload-version.json" "$VERSION" "$VERSION_CODE" "$COMMIT" "$COMMIT_DATE" \
         "$SOURCE_DATE_EPOCH" "$ASSET_STAMP" "$shipped_files" "$shipped_bytes" "$ROUTER_DST" \
         "$ENV_TEMPLATE_DST" <<'PY'
import json, sys
(out, version, code, commit, commit_date, epoch, stamp, files, size, router,
 env_template) = sys.argv[1:12]
record = {
    'version': version,
    'version_code': int(code),
    'commit': commit,
    'commit_date': commit_date,
    'source_date_epoch': int(epoch),
    'asset_stamp': stamp,
    'shipped_files': int(files),
    'shipped_bytes': int(size),
    'router': router,
    'env_template': env_template,
    'requires_php': '8.6',
    'seed_manifest': 'payload-seed-manifest.json',
    'seed_dir': 'payload-seeds',
}
with open(out, 'w', encoding='utf-8') as handle:
    json.dump(record, handle, indent=2, ensure_ascii=False)
    handle.write('\n')
PY
note "shipped: $shipped_files files, $shipped_bytes bytes raw"

# ── normalise modes and timestamps, then zip ─────────────────────────────────
find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +
find "$STAGE" -exec touch -h -d "@$SOURCE_DATE_EPOCH" {} +

mkdir -p "$OUT"
ZIP="$OUT/payload.zip"
rm -f "$ZIP"
# Sorted entry list + `-X` (no uid/gid, no extended timestamps) + a fixed mtime ⇒ the same
# bytes for the same commit, on any machine.
( cd "$STAGE" && find . -type f -printf '%P\n' | LC_ALL=C sort | zip -X -9 -q "$ZIP" -@ )

ZIP_BYTES="$(stat -c '%s' "$ZIP")"
ZIP_SHA="$(sha256sum "$ZIP" | cut -d' ' -f1)"

# The release record: the in-zip record plus the digest of the archive that carries it.
python3 - "$STAGE/payload-version.json" "$OUT/payload-version.json" "$ZIP_BYTES" "$ZIP_SHA" <<'PY'
import json, sys
(src, dst, size, sha) = sys.argv[1:5]
with open(src, encoding='utf-8') as handle:
    record = json.load(handle)
record['zip_bytes'] = int(size)
record['zip_sha256'] = sha
with open(dst, 'w', encoding='utf-8') as handle:
    json.dump(record, handle, indent=2, ensure_ascii=False)
    handle.write('\n')
PY

echo "  payload: $ZIP"
note "$ZIP_BYTES bytes zipped ($(( ZIP_BYTES / 1024 / 1024 )) MB), sha256 $ZIP_SHA"
note "record:  $OUT/payload-version.json"


