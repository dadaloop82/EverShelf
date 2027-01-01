#!/usr/bin/env bash
#
# EverShelf — gate the standalone payload (todo/STANDALONE-APP-PLAN.md, P1-T4).
#
#   usage: scripts/check-standalone-payload.sh [payload.zip]     (default: dist/payload.zip)
#
# The zip is the only thing the Android shell ships, so it is the only place where a
# mistake is expensive: a leaked `data/evershelf.db` would put the household's pantry in
# a public APK, and a 24 MB MiniLM would be downloaded by every user on install.
#
# Fails (exit 1) when the archive
#   * carries something that must never leave the repo: a database, `.env`, `.git`, the
#     `assets/vendor/transformers/` weights, `*.min.js`/`*.min.css` outside `assets/vendor/`,
#     docs/scripts/docker/mcp-server, logs, backups, rate limits, or a `data/` dir (D25 —
#     the runtime layout needs that name for the symlink of D9);
#   * lacks a file the app cannot boot without (router, index.html, sw.js, api/, 7 locales);
#   * disagrees with its own manifests (`payload-version.json`, `payload-seed-manifest.json`)
#     or with the `?v=` asset stamp of index.html (D23);
#   * exceeds the size budget: WARN above 14 MB, FAIL above 20 MB.
#     Measured 2026-12-31: 186 files, 25.3 MB raw, 11.9 MB zipped (F25).
#
# Needs only zip + python3 (+ unzip if the payload has to be built first).
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ZIP="${1:-$ROOT/dist/payload.zip}"

for tool in python3 unzip; do
    command -v "$tool" >/dev/null 2>&1 || { echo "check-standalone-payload: missing tool: $tool" >&2; exit 2; }
done

if [ ! -f "$ZIP" ]; then
    echo "payload not found ($ZIP) — building it first"
    bash "$ROOT/scripts/build-standalone-payload.sh" >/dev/null
fi

python3 - "$ZIP" <<'PY'
import hashlib
import json
import os
import re
import sys
import zipfile

zip_path = sys.argv[1]
zip_bytes = os.path.getsize(zip_path)
WARN_BYTES = 14 * 1024 * 1024     # 14 MB — 11.9 MB today, +18% headroom
MAX_BYTES = 20 * 1024 * 1024      # 20 MB — hard stop

fails = []
oks = []


def ok(message):
    oks.append(message)


def fail(message):
    fails.append(message)


with zipfile.ZipFile(zip_path) as archive:
    infos = [info for info in archive.infolist() if not info.is_dir()]
    names = [info.filename for info in infos]
    sizes = {info.filename: info.file_size for info in infos}
    name_set = set(names)
    crc_broken = archive.testzip()

    record = None
    seed_manifest = None
    index_html = ''
    app_manifest = {}

    if crc_broken:
        fail('corrupt entry in the archive: %s' % crc_broken)
    else:
        ok('archive integrity (all %d entries readable)' % len(names))

    # ── 1. what must never be inside ─────────────────────────────────────────
    FORBIDDEN = [
        (r'^data/', 'a `data/` dir (D25: the runtime layout needs that name for the symlink)'),
        (r'(^|/)\.env$', 'a real .env (the shell writes it on the device, D11)'),
        (r'\.db(-wal|-shm|-journal)?$', 'a SQLite database'),
        (r'\.sqlite3?$', 'a SQLite database'),
        (r'(^|/)\.git(/|$)', 'git metadata'),
        (r'^assets/vendor/transformers/', 'the MiniLM weights (24 MB, downloaded on demand)'),
        (r'^(?!assets/vendor/).*\.min\.(js|css)$', 'a minified bundle outside assets/vendor/ (optional build output)'),
        (r'^payload-seeds/(?!.*\.json$)', 'a non-JSON file under payload-seeds/ (D25: the seeds are data)'),
        (r'^docs/', 'documentation'),
        (r'^scripts/', 'build scripts'),
        (r'^screenshots/', 'screenshots'),
        (r'^mcp-server/', 'the MCP server'),
        (r'^docker/', 'docker files'),
        (r'^\.github/', 'CI metadata'),
        (r'^evershelf-', 'a sibling project (the Android shell is not part of the payload)'),
        (r'^tests?/', 'tests'),
        (r'^vendor/', 'composer vendor'),
        (r'(^|/)node_modules/', 'node_modules'),
        (r'(^|/)todo/', 'internal notes'),
        (r'(^|/)backups/', 'database backups'),
        (r'(^|/)rate_limits/', 'rate-limit state'),
        (r'\.log$', 'a log file'),
        (r'(^|/)\.htaccess$', 'an Apache config (the payload runs under `php -S`)'),
        (r'(^|/)\.gitkeep$', 'a git placeholder'),
        (r'(^|/)\.clineignore$', 'agent metadata'),
        (r'(^|/)(Dockerfile|docker-compose\.ya?ml)$', 'docker files'),
        (r'^composer\.(json|lock)$', 'composer metadata'),
        (r'^package(-lock)?\.json$', 'npm metadata'),
        (r'\.(apk|aab|keystore|jks)$', 'an Android artifact'),
        (r'(^|/)api_token_autogen\.json$', 'a minted pairing token'),
        (r'\.(bak|orig|swp|tmp)$', 'an editor/backup leftover'),
    ]
    forbidden_hits = []
    for name in names:
        for pattern, reason in FORBIDDEN:
            if re.search(pattern, name):
                forbidden_hits.append('forbidden entry %s — %s' % (name, reason))
    for hit in forbidden_hits:
        fail(hit)
    if not forbidden_hits:
        ok('no forbidden entry (no db, .env, .git, transformers, min.js, data/, docs/, scripts/)')

    # ── 2. what must be inside ───────────────────────────────────────────────
    REQUIRED = [
        'router.php', 'index.html', 'manifest.json', 'sw.js', 'LICENSE',
        '.env.example', 'env.template', 'payload-version.json', 'payload-seed-manifest.json',
        'cacert.pem',
        'api/index.php', 'api/bootstrap.php', 'api/database.php', 'api/logger.php',
        'api/lib/env.php', 'api/lib/security.php', 'api/lib/prompt_pack.php',
        'assets/js/app.js', 'assets/js/core/auth.js', 'assets/css/style.css',
        'translations/it.json', 'translations/en.json', 'translations/de.json',
        'translations/fr.json', 'translations/es.json', 'translations/zh.json',
        'translations/pt.json',
    ]
    missing = [name for name in REQUIRED if name not in name_set]
    if missing:
        fail('missing required entry/entries: %s' % ', '.join(missing))
    else:
        ok('all %d required entries present (router, SPA shell, api, 7 locales)' % len(REQUIRED))

    # ── 2b. the HTTPS trust store of the phone's PHP (v2.7.3) ────────────────
    # The cross-compiled libphp.so has no CA store: without this file every HTTPS call the
    # payload makes (Open Food Facts and the barcode lookup, Gemini, the weather) fails
    # certificate verification. A truncated bundle would be worse than none, so the count of
    # roots is checked, not only the name.
    if 'cacert.pem' in name_set:
        bundle = archive.read('cacert.pem').decode('utf-8', 'replace')
        roots = bundle.count('-----BEGIN CERTIFICATE-----')
        if roots < 50:
            fail('cacert.pem carries only %d root certificates (expected the full Mozilla bundle)' % roots)
        else:
            ok('cacert.pem: %d root certificates, %d bytes (PHP curl + OpenSSL trust store)'
               % (roots, sizes.get('cacert.pem', 0)))

    # ── 3. the manifests must agree with the archive ─────────────────────────
    def load_json(name):
        """Parse a JSON entry of the archive; report instead of raising."""
        if name not in name_set:
            return None
        try:
            return json.loads(archive.read(name).decode('utf-8'))
        except Exception as exc:  # noqa: BLE001 — a broken manifest is a finding, not a crash
            fail('%s is not valid JSON: %s' % (name, exc))
            return None

    record = load_json('payload-version.json')
    seed_manifest = load_json('payload-seed-manifest.json')
    app_manifest = load_json('manifest.json') or {}
    if 'index.html' in name_set:
        index_html = archive.read('index.html').decode('utf-8', 'replace')

    # every shipped translation must parse: a broken locale is a blank UI
    broken = []
    for locale in ('it', 'en', 'de', 'fr', 'es', 'zh', 'pt'):
        name = 'translations/%s.json' % locale
        if name not in name_set:
            continue
        try:
            json.loads(archive.read(name).decode('utf-8'))
        except Exception as exc:  # noqa: BLE001
            broken.append('%s (%s)' % (name, exc))
    if broken:
        fail('unparseable translation file(s): %s' % ', '.join(broken))
    elif 'translations/it.json' in name_set:
        ok('the 7 translation files parse (%d top-level keys in it.json)'
           % len(json.loads(archive.read('translations/it.json').decode('utf-8'))))

    if record:
        version = str(record.get('version'))
        if version != str(app_manifest.get('version')):
            fail('payload-version.json version %r != manifest.json %r'
                 % (version, app_manifest.get('version')))
        try:
            major, minor, patch = (int(part) for part in version.split('.'))
            derived = major * 10000000 + minor * 100000 + patch * 1000 + 900
            if record.get('version_code') != derived:
                fail('version_code %r is not derived from %s (expected %d, D19)'
                     % (record.get('version_code'), version, derived))
        except ValueError:
            fail('version %r is not X.Y.Z' % version)
        counted_files = len([n for n in names if n not in
                             ('payload-version.json', 'payload-seed-manifest.json')])
        counted_bytes = sum(sizes[n] for n in names if n not in
                            ('payload-version.json', 'payload-seed-manifest.json'))
        if record.get('shipped_files') != counted_files:
            fail('shipped_files %r but the archive holds %d' % (record.get('shipped_files'), counted_files))
        if record.get('shipped_bytes') != counted_bytes:
            fail('shipped_bytes %r but the entries sum to %d' % (record.get('shipped_bytes'), counted_bytes))
        if record.get('router') not in name_set:
            fail('the record names router %r, absent from the archive' % record.get('router'))
        if record.get('env_template') not in name_set:
            fail('the record names env_template %r, absent from the archive' % record.get('env_template'))
        if record.get('seed_dir') != 'payload-seeds':
            fail('seed_dir is %r, expected payload-seeds (D25)' % record.get('seed_dir'))
        stamp = record.get('asset_stamp') or ''
        if not stamp or ('?v=%s' % stamp) not in index_html:
            fail('asset_stamp %r does not match the ?v= stamp of index.html (D23)' % stamp)
        if not [f for f in fails if 'record' in f or 'version' in f or 'shipped' in f or 'asset' in f or 'seed_dir' in f]:
            ok('payload-version.json agrees with the archive (v%s, code %s, %d files, %d bytes)'
               % (version, record.get('version_code'), counted_files, counted_bytes))

    # ── 4. the seed manifest must match payload-seeds/ byte for byte ─────────
    if seed_manifest:
        listed = {seed['path']: seed for seed in seed_manifest.get('seeds', [])}
        actual = {name[len('payload-seeds/'):] for name in names if name.startswith('payload-seeds/')}
        if set(listed) != actual:
            fail('payload-seed-manifest.json and payload-seeds/ disagree: %s'
                 % ', '.join(sorted(set(listed) ^ actual)))
        else:
            bad = []
            for path, seed in listed.items():
                blob = archive.read('payload-seeds/%s' % path)
                if len(blob) != seed.get('bytes'):
                    bad.append('%s (bytes %d != %s)' % (path, len(blob), seed.get('bytes')))
                elif hashlib.sha256(blob).hexdigest() != seed.get('sha256'):
                    bad.append('%s (sha256)' % path)
            if bad:
                fail('seed mismatch: %s' % ', '.join(bad))
            else:
                ok('%d seeds match payload-seed-manifest.json (bytes + sha256)' % len(listed))

    # ── 5. every local asset index.html points at must be in the archive ─────
    # index.html also links things that are NOT part of the payload by design:
    #   ca.crt      generated at runtime by the HTTPS helper, never in git;
    #   releases/   the kiosk / health-bridge APKs the server offers — tracked, not shipped.
    NOT_SHIPPED = ('ca.crt', 'releases/')
    wanted = set()
    for match in re.finditer(r'(?:href|src)="([^"#]+)"', index_html):
        ref = match.group(1)
        if re.match(r'^(https?:|data:|mailto:|//)', ref):
            continue
        ref = ref.split('?', 1)[0].lstrip('./')
        if ref and not ref.startswith(NOT_SHIPPED):
            wanted.add(ref)
    lost = sorted(ref for ref in wanted if ref not in name_set)
    if lost:
        fail('index.html points at %d file(s) absent from the payload: %s'
             % (len(lost), ', '.join(lost[:8])))
    elif wanted:
        ok('every local asset of index.html is in the payload (%d references)' % len(wanted))

    # ── 6. the size budget ───────────────────────────────────────────────────
    groups = {}
    for name in names:
        top = name.split('/', 1)[0] if '/' in name else '(root)'
        groups[top] = groups.get(top, 0) + sizes[name]
    composition = ' · '.join('%s %.1f MB' % (key, value / 1048576.0)
                             for key, value in sorted(groups.items(), key=lambda kv: -kv[1])[:4])
    if zip_bytes > MAX_BYTES:
        fail('the archive is %.1f MB, above the hard limit of %.0f MB'
             % (zip_bytes / 1048576.0, MAX_BYTES / 1048576.0))
    elif zip_bytes > WARN_BYTES:
        ok('size %.1f MB zipped — above the %.0f MB warning line but under the %.0f MB limit'
           % (zip_bytes / 1048576.0, WARN_BYTES / 1048576.0, MAX_BYTES / 1048576.0))
    else:
        ok('size %.1f MB zipped / %.1f MB raw (%d files) — under the %.0f MB warning line'
           % (zip_bytes / 1048576.0, sum(sizes.values()) / 1048576.0,
              len(names), WARN_BYTES / 1048576.0))
    print('  info  composition: %s' % composition)

print('EverShelf standalone payload gate — %s' % zip_path)
if fails:
    for message in fails:
        print('  FAIL  %s' % message)
    print()
    print('FAILED: %d problem(s)' % len(fails))
    sys.exit(1)
for message in oks:
    print('  ok    %s' % message)
print()
print('PASS — %d checks' % len(oks))
PY
