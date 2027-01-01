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

echo "\n";
if ($fails) {
    echo "FAILED: " . count($fails) . " of $checks standalone-gate checks\n";
    exit(1);
}
echo "PASS — $checks standalone-gate checks\n";
