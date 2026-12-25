<?php
declare(strict_types=1);
/**
 * Guard: a demo never reads the ICS feed secret (ICS_TOKEN).
 *
 * The report behind this check: on a public demo `?demo=1&action=get_ics_settings`
 * answered with the hosting instance's `ICS_TOKEN`, and `calendar_ics` is a public
 * action that authenticates with exactly that token — so a visitor could subscribe
 * to the LIVE household's expiry feed. Two facts made it possible and must stay
 * locked:
 *   1. `get_ics_settings` answers without the API token while a demo is requested
 *      (evershelfDemoReadOnlyActions) — that is fine, it draws the Settings card;
 *   2. the secret comes from `.env`, not from the demo database, so it has to be
 *      blanked by the handler (`getIcsSettings` → `evershelfIcsToken()`).
 *
 * Usage: php scripts/check-demo-ics-redaction.php
 */

/** Child process: run one scenario with its own environment (env() caches per process). */
function evershelfCheckIcsRedactionChild(string $mode): int
{
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
    $root = dirname(__DIR__);
    require_once $root . '/api/lib/env.php';
    require_once $root . '/api/lib/demo.php';
    require_once $root . '/api/lib/security.php';
    require_once $root . '/api/lib/calendar_ics.php';
    if (!class_exists('EverLog')) {
        class EverLog
        {
            public static function debug($m, $c = []): void {}
            public static function info($m, $c = []): void {}
            public static function warn($m, $c = []): void {}
            public static function error($m, $c = []): void {}
            public static function exception($e, $m = ''): void {}
        }
    }

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("
        CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, brand TEXT, unit TEXT);
        CREATE TABLE inventory (id INTEGER PRIMARY KEY, product_id INTEGER, quantity REAL, location TEXT, expiry_date TEXT);
    ");

    ob_start();
    getIcsSettings($db);
    $payload = json_decode((string)ob_get_clean(), true);

    echo json_encode([
        'mode'                 => $mode,
        'demo_requested'       => evershelfDemoRequested(),
        'needs_auth'           => evershelfActionNeedsAuth('get_ics_settings', 'GET'),
        'demo_blocks_settings' => evershelfDemoBlocksAction('get_ics_settings', 'GET'),
        'demo_blocks_feed'     => evershelfDemoBlocksAction('calendar_ics', 'GET'),
        'token_helper'         => evershelfIcsToken(),
        'payload'              => $payload,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return 0;
}

$childArg = '';
foreach (($argv ?? []) as $i => $arg) {
    if ($i > 0 && str_starts_with((string)$arg, '--child=')) {
        $childArg = substr((string)$arg, 8);
    }
}
if ($childArg !== '') {
    exit(evershelfCheckIcsRedactionChild($childArg));
}

// ── parent: two scenarios, one fresh process each ──────────────────────────────

$failures = 0;
$check = static function (bool $ok, string $msg) use (&$failures): void {
    if ($ok) {
        echo "ok   {$msg}\n";
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL {$msg}\n");
};

/** Run the child against a throwaway .env and return its decoded JSON. */
$runChild = static function (string $mode, array $envVars): array {
    $dir = sys_get_temp_dir() . '/evershelf_ics_redaction_' . $mode . '_' . uniqid();
    mkdir($dir, 0775, true);
    $envFile = $dir . '/.env';
    $lines = [];
    foreach ($envVars as $k => $v) {
        $lines[] = $k . '=' . $v;
    }
    file_put_contents($envFile, implode("\n", $lines) . "\n");
    $cmd = 'EVERSHELF_ENV_FILE=' . escapeshellarg($envFile)
        . ' ' . escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg(__FILE__)
        . ' --child=' . escapeshellarg($mode)
        . ' 2>/dev/null';
    $out = (string)shell_exec($cmd);
    @unlink($envFile);
    @rmdir($dir);
    $decoded = json_decode(trim($out), true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "FAIL child '{$mode}' printed no JSON (got: " . substr($out, 0, 300) . ")\n");
        exit(1);
    }
    return $decoded;
};

$secret = 'ics-secret-should-never-leak-0123456789';

// 1. The live install: the authenticated Settings tab must still get the URL.
$live = $runChild('live', [
    'DEMO_MODE'   => 'false',
    'API_TOKEN'   => 'api-token-for-the-check',
    'ICS_ENABLED' => 'true',
    'ICS_TOKEN'   => $secret,
]);
$check($live['demo_requested'] === false, 'live: no demo in force');
$check($live['needs_auth'] === true, 'live: get_ics_settings asks for the API token');
$check(($live['payload']['ics_token'] ?? '') === $secret, 'live: Settings still reads the feed token');
$check(str_contains((string)($live['payload']['ics_url'] ?? ''), 'token=' . $secret), 'live: Settings still reads the subscribe URL');
$check($live['demo_blocks_settings'] === false && $live['demo_blocks_feed'] === false, 'live: nothing is blocked by the demo guard');

// 2. A demo (DEMO_MODE=true — the `/demo` mount of the marketing site): the
//    handler answers without auth, and must answer with the secret blanked.
$demo = $runChild('demo', [
    'DEMO_MODE'   => 'true',
    'API_TOKEN'   => 'api-token-for-the-check',
    'ICS_ENABLED' => 'true',
    'ICS_TOKEN'   => $secret,
]);
$check($demo['demo_requested'] === true, 'demo: demo mode is in force');
$check($demo['needs_auth'] === false, 'demo: get_ics_settings answers without the API token (the reason for the redaction)');
$check($demo['demo_blocks_settings'] === false, 'demo: the Settings card still loads (read-only action)');
$check($demo['demo_blocks_feed'] === true, 'demo: the ICS feed itself is blocked');
$check(($demo['payload']['success'] ?? false) === true, 'demo: the payload is still a success');
$check(($demo['payload']['ics_token'] ?? 'x') === '', 'demo: ics_token is blanked');
$check(($demo['payload']['ics_url'] ?? 'x') === '', 'demo: ics_url is blanked');
$check($demo['token_helper'] === '', 'demo: evershelfIcsToken() returns an empty string');
$check(!str_contains(json_encode($demo['payload']), $secret), 'demo: the secret appears nowhere in the payload');

// 3. Static wiring: the two entries that make the bypass reachable stay documented.
$calendarSrc = (string)file_get_contents(dirname(__DIR__) . '/api/lib/calendar_ics.php');
$securitySrc = (string)file_get_contents(dirname(__DIR__) . '/api/lib/security.php');
$check(preg_match('/function getIcsSettings\b.*?evershelfDemoRequested\(\)/s', $calendarSrc) === 1, 'calendar_ics.php: getIcsSettings() checks evershelfDemoRequested()');
$check(preg_match('/function evershelfIcsToken\b.*?evershelfDemoRequested\(\)/s', $calendarSrc) === 1, 'calendar_ics.php: evershelfIcsToken() answers empty in demo');
$check(preg_match("/'get_ics_settings'/", $securitySrc) === 1, 'security.php: get_ics_settings is still listed as demo read-only');
$check(preg_match("/'calendar_ics'/", $securitySrc) === 1, 'security.php: calendar_ics is still a public action');

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} check(s) failed\n");
    exit(1);
}
echo "\nAll demo/ICS redaction checks passed.\n";
exit(0);
