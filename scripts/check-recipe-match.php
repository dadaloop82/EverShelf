<?php
/**
 * check-recipe-match.php — the recipe ↔ pantry matcher against labelled cases, per language.
 *
 *   php scripts/check-recipe-match.php          every language in scripts/recipe-match-cases.json
 *   php scripts/check-recipe-match.php en it    only these
 *
 * Each case is [ingredient, product, should_match, why]: `recipeScorePantryMatch()` must score
 * at least RECIPE_PANTRY_MIN_MATCH_SCORE exactly when should_match is true. The language rules
 * are data (api/vocab/<lang>.json → recipe_match) and are read once per process, so every
 * language runs in a child process with its own throwaway .env (APP_LANG=<lang>, DEMO_MODE=1:
 * the demo database, never a household's). Exit code: 0 when every case holds, 1 otherwise.
 */

$root  = dirname(__DIR__);
$cases = json_decode((string)file_get_contents(__DIR__ . '/recipe-match-cases.json'), true);
if (!is_array($cases)) {
    fwrite(STDERR, "scripts/recipe-match-cases.json is not valid JSON\n");
    exit(1);
}
$languages = array_values(array_filter(array_keys($cases), static fn($k) => is_array($cases[$k])));

// ── Child: one language ────────────────────────────────────────────────────────────────────
if (($argv[1] ?? '') === '--child') {
    $lang = (string)($argv[2] ?? '');
    $env  = tempnam(sys_get_temp_dir(), 'es-match-');
    file_put_contents($env, "APP_LANG={$lang}\nDEMO_MODE=1\n");
    putenv("EVERSHELF_ENV_FILE={$env}");
    $_ENV['EVERSHELF_ENV_FILE'] = $env;
    define('CRON_MODE', true);
    require $root . '/api/index.php';

    $min = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? (int)RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
    $fail = 0;
    foreach ($cases[$lang] as $case) {
        [$ingredient, $product, $want, $why] = $case + [3 => ''];
        $score = recipeScorePantryMatch((string)$ingredient, (string)$product);
        if (($score >= $min) !== (bool)$want) {
            $fail++;
            printf("  FAIL [%s] %s → %s: score %d, expected %s (%s)\n",
                $lang, $ingredient, $product, $score, $want ? 'a match' : 'no match', $why);
        }
    }
    @unlink($env);
    printf("%s: %d/%d\n", $lang, count($cases[$lang]) - $fail, count($cases[$lang]));
    exit($fail === 0 ? 0 : 1);
}

// ── Parent: every language in its own process ──────────────────────────────────────────────
$wanted = array_slice($argv, 1) ?: $languages;
$failed = [];
foreach ($wanted as $lang) {
    if (!in_array($lang, $languages, true)) {
        fwrite(STDERR, "no cases for language '{$lang}'\n");
        $failed[] = $lang;
        continue;
    }
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($lang), $code);
    if ($code !== 0) {
        $failed[] = $lang;
    }
}
if ($failed) {
    fwrite(STDERR, 'recipe matching: failing language(s): ' . implode(', ', $failed) . "\n");
    exit(1);
}
echo "recipe matching: all cases hold\n";
