<?php
/**
 * EverShelf — request router for the PHP built-in web server (`php -S`).
 *
 * The standalone Android app has no Apache: the embedded PHP CLI binary serves the
 * payload from a loopback port, i.e.
 *
 *     php -S 127.0.0.1:47800 -t <payload-root> <payload-root>/router.php
 *
 * The built-in server ignores `.htaccess`, so the two jobs the Apache config did for
 * the server product are done here instead:
 *
 *   1. keep the state out of reach — Apache answered 403 for `data/`, `docker/`,
 *      `.env*` and dot-files (root `.htaccess:4-21`, `data/.htaccess`). On the phone
 *      the SQLite database and the `.env` holding the API token must never be a static
 *      download for any other app that can reach the loopback port;
 *   2. reproduce the two API rewrites — `.htaccess:83` (`/api/v1/*` →
 *      `api/v1/index.php?v1_path=*`) and `.htaccess:88` (`/api/*` →
 *      `api/index.php?action=*`), keeping the original query string.
 *
 * Everything else is handed back to the built-in server (`return false`): it serves the
 * static payload with its own MIME table and its conditional-request handling. Measured
 * on PHP 8.2: `.js` → application/javascript, `.wasm` → application/wasm,
 * `.json` → application/json, `.css` → text/css, `.html` → text/html, `/` → index.html.
 * `.wasm` matters: the OCR/barcode engines use WebAssembly.instantiateStreaming, which
 * rejects anything that is not `application/wasm`.
 *
 * NOT reproduced on purpose:
 *   - `?demo=1` env rewrite (`.htaccess:51-52`): the standalone never runs demo mode;
 *   - HTTPS redirect (`.htaccess:74-78`): the server listens on 127.0.0.1 only;
 *   - the header block (`.htaccess:53-68`): a router that returns false cannot set
 *     response headers — the built-in server discards them (verified). The PHP responses
 *     still carry theirs (`api/lib/security.php:412,422-424`); a static file has no
 *     framing/MIME-sniffing exposure inside our own WebView.
 *
 * Security note: this file must never be reachable over HTTP itself. The rule below
 * refuses every `.php` that is not under `/api/`.
 */

$evershelfRoot = __DIR__;

/**
 * Normalise a request path to the `/<segment>/<segment>` form.
 *
 * Returns null when the path is not absolute, carries a NUL byte or tries to walk
 * upwards with `..` (also after URL-decoding, so `/%2e%2e/` is caught): the caller
 * answers 400 and nothing is ever resolved outside the payload root.
 */
function evershelfStandalonePath(string $path): ?string
{
    if ($path === '' || $path[0] !== '/' || strpos($path, "\0") !== false) {
        return null;
    }
    $out = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            return null;
        }
        $out[] = $segment;
    }
    return '/' . implode('/', $out);
}

/** True when $path is $prefix or lives inside it (segment-aware: `/data` ≠ `/database`). */
function evershelfStandaloneUnder(string $path, string $prefix): bool
{
    return $path === $prefix || str_starts_with($path, $prefix . '/');
}

/** Answer and stop — the shape Apache gave with `Require all denied` / a 404. */
function evershelfStandaloneRefuse(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $message;
    exit;
}

// ── 0. Only the built-in server has any use for this file ────────────────────
if (PHP_SAPI !== 'cli-server') {
    evershelfStandaloneRefuse(403, "This router is only used by the PHP built-in server\n");
}

$evershelfUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
// Cut the query string by hand instead of parse_url(): a URI that starts with `//`
// (e.g. `//api//ping`) is parsed as protocol-relative, and the host would swallow the
// first segment. The raw path is what Apache matched against, so we match the same.
$evershelfQmark   = strpos($evershelfUri, '?');
$evershelfRawPath = $evershelfQmark === false ? $evershelfUri : substr($evershelfUri, 0, $evershelfQmark);
$evershelfPath    = evershelfStandalonePath(rawurldecode($evershelfRawPath));
if ($evershelfPath === null) {
    evershelfStandaloneRefuse(400, "Bad Request\n");
}

// ── 1. Nothing that holds state or describes the server is reachable ─────────
// `data/` (SQLite DB, `.env`, backups, caches, rate limits), `logs/`, and the
// directories that only exist in the git repository or in the server image.
$evershelfDeniedDirs = [
    '/data', '/logs', '/docker', '/scripts', '/tests', '/node_modules', '/standalone',
    '/mcp-server', '/evershelf-kiosk', '/evershelf-health-bridge', '/evershelf-standalone',
    // Library code: every file here is an include, never an endpoint. Apache happily
    // answered 200-with-an-empty-body for `/api/lib/env.php` (measured on the alpha APK);
    // a device that *is* the server has no reason to hand out that surface at all.
    '/api/lib',
];
foreach ($evershelfDeniedDirs as $evershelfDir) {
    if (evershelfStandaloneUnder($evershelfPath, $evershelfDir)) {
        evershelfStandaloneRefuse(403, "Forbidden\n");
    }
}

// Any dot-segment: `.env`, `.env.example`, `.htaccess`, `.git/config`, …
// (`.htaccess:4-15` denied these one by one — here it is one rule that cannot be
// forgotten when a new dot-file appears).
foreach (explode('/', $evershelfPath) as $evershelfSegment) {
    if ($evershelfSegment !== '' && $evershelfSegment[0] === '.') {
        evershelfStandaloneRefuse(403, "Forbidden\n");
    }
}

// Belt and braces: a database file is refused by extension wherever it sits.
if (preg_match('/\.(db|db-wal|db-shm|db-journal|sqlite3?|sql)$/i', $evershelfPath) === 1) {
    evershelfStandaloneRefuse(403, "Forbidden\n");
}

// ── 2. A real file: hand it to the built-in server ───────────────────────────
// PHP is executable only under `/api/`: `router.php` itself, or anything a future
// payload might drop at the root, is refused instead of being run.
$evershelfAbs = $evershelfRoot . $evershelfPath;
if (is_file($evershelfAbs)) {
    if (str_ends_with($evershelfPath, '.php') && !str_starts_with($evershelfPath, '/api/')) {
        evershelfStandaloneRefuse(403, "Forbidden\n");
    }
    return false;
}

// ── 3. Directories: never a listing ──────────────────────────────────────────
if ($evershelfPath === '/') {
    return false; // the built-in server answers with index.html
}
if (is_dir($evershelfAbs)) {
    // `/api/v1/` is a directory too, but it is an API mount: it belongs to the rewrite
    // below (`api/v1/index.php` answers it, exactly like mod_rewrite's `!-d` guard would
    // if the mount were a file). Answering 404 here made a bare `/api/v1/` unreachable.
    if (!str_starts_with($evershelfPath, '/api/')) {
        evershelfStandaloneRefuse(404, "Not Found\n");
    }
}

// ── 4. The API rewrites (`.htaccess:81-88`) ──────────────────────────────────
// A target that does not exist is a 404, exactly like mod_rewrite with `!-f`.
$evershelfRun = null;
if (evershelfStandaloneUnder($evershelfPath, '/api/v1')) {
    if (!is_file($evershelfRoot . '/api/v1/index.php')) {
        evershelfStandaloneRefuse(404, "Not Found\n");
    }
    // `^api/v1(?:/(.*))?$` → v1_path=$1  (`.htaccess:83`); the query string stays.
    $_GET['v1_path'] = ltrim(substr($evershelfPath, strlen('/api/v1')), '/');
    $evershelfRun    = [$evershelfRoot . '/api/v1/index.php', '/api/v1/index.php'];
} elseif (str_starts_with($evershelfPath, '/api/')) {
    if (!is_file($evershelfRoot . '/api/index.php')) {
        evershelfStandaloneRefuse(404, "Not Found\n");
    }
    // `^api/(.*)$` → action=$1&%{QUERY_STRING}  (`.htaccess:88`).
    $_GET['action'] = substr($evershelfPath, strlen('/api/'));
    $evershelfRun   = [$evershelfRoot . '/api/index.php', '/api/index.php'];
}

if ($evershelfRun === null) {
    evershelfStandaloneRefuse(404, "Not Found\n");
}

// Run the entry point the way an internal rewrite did: `REQUEST_URI` keeps the pretty
// URL the client asked for, `SCRIPT_NAME`/`SCRIPT_FILENAME` point at the real script.
// `api/index.php` and `api/lib/calendar_ics.php` build their own absolute links from
// that pair (`SCRIPT_NAME` minus `/api/index.php` = base path), so getting it right
// keeps the ICS feed, the update URLs and the QR links valid on the phone.
[$evershelfTarget, $evershelfScript] = $evershelfRun;
$_SERVER['SCRIPT_FILENAME'] = $evershelfTarget;
$_SERVER['SCRIPT_NAME']     = $evershelfScript;
$_SERVER['PHP_SELF']        = $evershelfScript;
chdir(dirname($evershelfTarget));
require $evershelfTarget;
return true;
