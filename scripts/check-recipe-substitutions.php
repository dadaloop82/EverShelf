<?php
/**
 * check-recipe-substitutions.php — verification for tiered missing ingredient
 * classification, Title-Hero guard, baking chemistry safety, and custom overrides.
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-sub-test-' . getmypid();
@mkdir($tmpDir, 0775, true);

$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=en\nDEMO_MODE=1\n");
putenv("EVERSHELF_ENV_FILE={$envFile}");
$_ENV['EVERSHELF_ENV_FILE'] = $envFile;
putenv("EVERSHELF_CUSTOM_SUBSTITUTIONS_PATH={$tmpDir}/custom_subs.json");

define('CRON_MODE', true);
require $root . '/api/index.php';
require_once $root . '/api/lib/recipe_substitutions.php';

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

$stocked = [
    1 => ['product_id' => 1, 'name' => 'Milk', 'location' => 'Fridge'],
    3 => ['product_id' => 3, 'name' => 'Cooking rice wine', 'location' => 'Pantry'],
];

// 1. Pantry-verified possible alternative
$sake = recipeClassifyMissingIngredient('Honey Teriyaki Chicken', 'sake', '2 tbsp sake', $stocked);
$check($sake['tier'] === 'possible_alt' && ($sake['alternative']['product_name'] ?? '') === 'Cooking rice wine', 'sake -> Cooking rice wine possible_alt');

// 2. Title-Hero guard keeps hero herb critical
$hero = recipeClassifyMissingIngredient('Parsley Garlic Pasta', 'parsley', '1 bunch parsley', $stocked);
$check($hero['tier'] === 'critical' && $hero['reason'] === 'title_hero', 'Title-Hero guard keeps parsley critical in Parsley Garlic Pasta');

// 3. Explicit (optional) marker classified as optional
$opt = recipeClassifyMissingIngredient('Parsley Garlic Pasta', 'chili flakes', '1 tsp chili flakes (optional)', $stocked);
$check($opt['tier'] === 'optional', 'explicit (optional) marker classified as optional');

// 4. Non-title garnish classified as optional
$garn = recipeClassifyMissingIngredient('Garlic Butter Chicken', 'parsley', '2 tbsp parsley', $stocked);
$check($garn['tier'] === 'optional' && $garn['reason'] === 'garnish', 'non-title parsley classified as optional garnish');

// 5. Baking chemistry safety: baking soda never swaps to baking powder
$bakeStock = [10 => ['product_id' => 10, 'name' => 'Baking powder', 'location' => 'Pantry']];
$bake = recipeClassifyMissingIngredient('Chocolate Cake', 'baking soda', '1 tsp baking soda', $bakeStock);
$check($bake['tier'] === 'critical' && $bake['alternative'] === null, 'baking soda never swaps to baking powder');

// 6. Household custom override
file_put_contents($tmpDir . '/custom_subs.json', json_encode(['heavy cream' => [['alt' => 'milk', 'ratio' => '1:1', 'note' => 'household pref']]]));
$custom = recipeClassifyMissingIngredient('Creamy Soup', 'heavy cream', '1 cup heavy cream', $stocked);
$check($custom['tier'] === 'possible_alt' && ($custom['alternative']['product_name'] ?? '') === 'Milk', 'custom_substitutions.json override works');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} culinary substitution checks passed.\n";
