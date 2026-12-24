<?php
/**
 * check-opened-extend.php — guard test for the opened-too-long banner's «Estendi scadenza».
 *
 *   php scripts/check-opened-extend.php
 *
 * Locks: the inline button on food opened banners (not medicines), the 15/30/50/90 choices,
 * the remembered preference stored through the client-settings allowlist, and the snooze
 * window matching the chosen extension so the notice does not bounce back the next refresh.
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

$app = (string)file_get_contents($root . '/assets/js/app.js');
$security = (string)file_get_contents($root . '/api/lib/security.php');

$check(str_contains($app, 'const OPENED_EXTEND_DAY_OPTIONS = [15, 30, 50, 90];'), 'choices are 15 / 30 / 50 / 90 days');
$check(preg_match('/function bannerExtendOpened\s*\(/', $app) === 1, 'bannerExtendOpened() exists');
$check(preg_match('/async function bannerExtendOpenedPick\s*\(/', $app) === 1, 'bannerExtendOpenedPick() exists');
$check(str_contains($app, "bannerExtendOpened()\">📅 "), 'the opened banner renders the inline button');
$check(str_contains($app, "const extendButton = isMed ? '' :"), 'the button is hidden for medicines');
$check(str_contains($app, 'bannerExtendOpenedPick(${n})'), 'each day choice applies through the picker');
$check(str_contains($app, "_saveToServer('opened_extend_days_pref', n)"), 'the chosen duration is remembered on the server');
$check(str_contains($app, 'srv.opened_extend_days_pref'), 'the remembered duration is read back at boot');
$check(str_contains($app, '_computeExtendedExpiryDate(item, n)'), 'the new expiry date uses the chosen days');
$check(str_contains($app, '_openedSnooze(item, n)'), 'the banner snooze matches the chosen extension window');
$check(str_contains($security, "'opened_extend_days_pref',"), 'opened_extend_days_pref is an allowed client setting');

$required = [
    'banner_opened_action_extend',
    'banner_opened_extend_title',
    'banner_opened_extend_hint',
    'banner_opened_extend_option',
    'banner_opened_extend_last',
];
foreach (['it', 'en', 'de', 'fr', 'es', 'zh', 'pt'] as $lang) {
    $json = json_decode((string)file_get_contents($root . "/translations/{$lang}.json"), true);
    $dash = $json['dashboard'] ?? [];
    foreach ($required as $key) {
        $check(isset($dash[$key]) && is_string($dash[$key]) && $dash[$key] !== '', "{$lang}: dashboard.{$key}");
    }
}

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} opened-extend check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} opened-extend checks passed.\n";
