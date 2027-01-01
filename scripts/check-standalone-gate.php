<?php
/**
 * EverShelf — guard the standalone gate (api/lib/standalone.php).
 *
 * The Android app runs this payload with `EVERSHELF_STANDALONE=1`: every integration
 * that talks to another machine answers an honest no-op, while the AI keeps working
 * (it is the reason the phone is online at all). This script is the static half of
 * that contract — the runtime half is in scripts/check-standalone-loopback.sh:
 *
 *   1. every blocked name is a real route in api/index.php (a typo would silently
 *      un-block an integration);
 *   2. no AI action is in the list;
 *   3. the tabs marked `data-server-only` in index.html are exactly the ones the
 *      frontend hides (_SERVER_ONLY_SETTINGS_TABS in assets/js/app.js).
 *
 *   usage: php scripts/check-standalone-gate.php     (exit 1 = something drifted)
 */

$root = dirname(__DIR__);
$fails = [];
$checks = 0;
$ok = function (string $label) use (&$checks): void {
    $checks++;
    echo "  ok    $label\n";
};
$fail = function (string $label) use (&$checks, &$fails): void {
    $checks++;
    $fails[] = $label;
    echo "  FAIL  $label\n";
};

// standalone.php only needs env(): declare the smallest possible one instead of
// booting api/lib/env.php, which would open the real database of this checkout.
function env(string $key, string $default = ''): string
{
    $value = getenv($key);
    return $value === false || $value === '' ? $default : (string)$value;
}
require $root . '/api/lib/standalone.php';

// ── 1. the flag itself ───────────────────────────────────────────────────────
// Off values must never switch the gate on; the router reads `EVERSHELF_STANDALONE=1`
// (the line the shell renders, standalone/env.template).
foreach (['', '0', 'false', 'no', 'off'] as $off) {
    if (evershelfStandaloneFlagOn($off)) {
        $fail("evershelfStandaloneFlagOn('$off') is true");
    }
}
foreach (['1', 'true', 'YES', ' on '] as $on) {
    if (!evershelfStandaloneFlagOn($on)) {
        $fail("evershelfStandaloneFlagOn('$on') is false");
    }
}
$ok('the flag values are read the way the shell writes them');

// The gate is cached per request, so this script tests the ON case (the Android app).
putenv('EVERSHELF_STANDALONE=1');
if (!evershelfIsStandalone()) {
    $fail('evershelfIsStandalone() is false with EVERSHELF_STANDALONE=1');
} else {
    $ok('EVERSHELF_STANDALONE=1 → the standalone gate is on');
}
$expectBlocked = ['notify_test' => true, 'ha_sensor' => true, 'mealie_probe' => true,
                  'gdrive_push' => true, 'pairing_code' => true, 'calendar_ics' => true,
                  'generate_recipe' => false, 'inventory_add' => false, 'get_settings' => false,
                  'ai_test' => false, 'shopping_list' => false];
foreach ($expectBlocked as $action => $want) {
    if (evershelfStandaloneBlocksAction($action) !== $want) {
        $fail(sprintf('%s should be %s standalone', $action, $want ? 'blocked' : 'allowed'));
    }
}
$ok('blocks the integrations, allows the pantry and the AI');

// ── 2. every blocked action is a real route ──────────────────────────────────
$router = (string)file_get_contents($root . '/api/index.php');
preg_match_all("/^\s*case '([a-z0-9_]+)':/m", $router, $m);
// The early-exit branches (ping, health_bridge_hello, gdrive_oauth_callback) answer
// before the switch and are still real routes.
preg_match_all("/\(\\\$_GET\['action'\] \?\? ''\)\s*===\s*'([a-z0-9_]+)'/", $router, $early);
$routes = array_flip(array_merge($m[1], $early[1]));
$blocked = evershelfStandaloneBlockedActions();
$missing = array_values(array_filter($blocked, fn(string $a): bool => !isset($routes[$a])));
if ($missing) {
    $fail('blocked actions that are not routes in api/index.php: ' . implode(', ', $missing));
} else {
    $ok(count($blocked) . ' blocked actions, all of them real routes');
}

// ── 3. the AI is not blocked ─────────────────────────────────────────────────
$aiFamily = ['generate_recipe', 'generate_recipe_stream', 'chat_to_recipe', 'recipe_from_ingredient',
             'parse_receipt', 'ai_test', 'ai_product_suggest', 'guess_category'];
$aiBlocked = [];
foreach ($blocked as $action) {
    if (str_starts_with($action, 'gemini_') || str_starts_with($action, 'ai_')
        || in_array($action, $aiFamily, true)) {
        $aiBlocked[] = $action;
    }
}
if ($aiBlocked) {
    $fail('AI actions in the standalone block list: ' . implode(', ', $aiBlocked));
} else {
    $ok('no AI action is blocked standalone');
}

// ── 4. index.html ↔ the JS list ──────────────────────────────────────────────
$html = (string)file_get_contents($root . '/index.html');
preg_match_all('/data-tab="(tab-[a-z-]+)"[^>]*\bdata-server-only\b/', $html, $h);
$htmlTabs = array_values(array_unique($h[1]));
$js = (string)file_get_contents($root . '/assets/js/app.js');
if (!preg_match('/const _SERVER_ONLY_SETTINGS_TABS = \[(.*?)\];/s', $js, $jm)) {
    $fail('_SERVER_ONLY_SETTINGS_TABS not found in assets/js/app.js');
} else {
    preg_match_all("/'(tab-[a-z-]+)'/", $jm[1], $jm2);
    $jsTabs = array_values(array_unique($jm2[1]));
    sort($htmlTabs);
    sort($jsTabs);
    if ($htmlTabs === $jsTabs) {
        $ok('the hidden tabs match: ' . implode(', ', $htmlTabs));
    } else {
        $fail('index.html hides [' . implode(', ', $htmlTabs) . '] but app.js lists [' . implode(', ', $jsTabs) . ']');
    }
}

// ── 5. the shell never walks a symlink into the household's data ──────────────
// runtime/<version>/data and /logs are links into filesDir/data, so Kotlin's
// File.deleteRecursively() (File.listFiles()/isDirectory: both follow a link) wiped the
// database and the .env on the 2.6.1 → 2.6.2 upgrade — the pantry came back empty, every
// write answered «unauthorized» and the app spoke English. PhpRuntime.deleteTreeNoFollow()
// is the only door; this check keeps a plain deleteRecursively() from creeping back.
$kotlinDir = $root . '/evershelf-standalone/app/src/main/kotlin/it/dadaloop/evershelf/standalone';
$kotlin = '';
foreach (glob($kotlinDir . '/*.kt') ?: [] as $file) {
    $kotlin .= "\n// " . basename($file) . "\n" . file_get_contents($file);
}
if (preg_match_all('/^(?!\s*(?:\/\*|\*|\/\/)).*deleteRecursively\s*\(/m', $kotlin, $dm)) {
    $fail('Kotlin deleteRecursively() in the shell — it follows the D9 symlinks (use deleteTreeNoFollow)');
} else {
    $ok('the shell deletes payloads without following the data/logs symlinks');
}

// ── 6. one donation link, two places that write it ───────────────────────────
$template = (string)@file_get_contents($root . '/standalone/env.template');
$runtimeKt = (string)@file_get_contents($kotlinDir . '/PhpRuntime.kt');
preg_match('/^SUPPORT_PAYPAL_URL=(\S+)/m', $template, $tm);
preg_match('/DONATION_URL\s*=\s*"([^"]+)"/', $runtimeKt, $km);
if (!isset($tm[1], $km[1])) {
    $fail('SUPPORT_PAYPAL_URL missing from standalone/env.template or DONATION_URL from PhpRuntime.kt');
} elseif (stripos($tm[1], 'paypal.') === false) {
    $fail('SUPPORT_PAYPAL_URL in standalone/env.template is not a PayPal link: ' . $tm[1]);
} elseif ($tm[1] !== $km[1]) {
    $fail('standalone/env.template and PhpRuntime.DONATION_URL disagree: ' . $tm[1] . ' vs ' . $km[1]);
} else {
    $ok('the phone’s donation link is one URL: ' . $tm[1]);
}

// ── 7. the standalone app asks for NO API token (v2.7.0) ─────────────────────
// The payload answers on the phone's own loopback: no LAN, no second device, no secret.
// `evershelfApiTokenRequired()` is the ONE gate (the router, saveSettings() and the log
// viewer all go through it), so it is the one function that has to stand down.
$security = (string)file_get_contents($root . '/api/lib/security.php');
if (!preg_match('/function evershelfApiTokenRequired\(\): bool\s*\{(.*?)\n\}/s', $security, $sm)) {
    $fail('evershelfApiTokenRequired() not found in api/lib/security.php');
} elseif (strpos($sm[1], 'evershelfIsStandalone()') === false) {
    $fail('evershelfApiTokenRequired() does not stand down on a standalone install');
} elseif (!preg_match('/^require_once __DIR__ \. \x27\/standalone\.php\x27;/m', $security)) {
    $fail('api/lib/security.php does not require standalone.php (the standalone check would be silent)');
} else {
    $ok('evershelfApiTokenRequired() stands down on a standalone install');
}
// A second gate that reads the raw value is exactly the bug this check exists for:
// saveSettings() answered 403 on the phone while the router let the request through.
if (!preg_match('/function saveSettings\(\): void\s*\{(.*?)\n\}/s', $router, $sav)) {
    $fail('saveSettings() not found in api/index.php');
} elseif (preg_match('/\$requiredToken = evershelfEffectiveApiToken\(\);/', $sav[1])) {
    $fail('saveSettings() gates on the raw API token — standalone would answer 403');
} else {
    $ok('saveSettings() asks evershelfApiTokenRequired(), not the raw token');
}

echo "\n";
if ($fails) {
    echo "FAILED: " . count($fails) . " of $checks standalone-gate checks\n";
    exit(1);
}
echo "PASS — $checks standalone-gate checks\n";
