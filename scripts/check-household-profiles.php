<?php
/**
 * check-household-profiles.php — guard test for household nutrition profiles (#287).
 *
 *   php scripts/check-household-profiles.php
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-household-' . getmypid();
@mkdir($tmpDir, 0775, true);
$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=it\nDEMO_MODE=1\n");
putenv("EVERSHELF_ENV_FILE={$envFile}");
$_ENV['EVERSHELF_ENV_FILE'] = $envFile;

define('CRON_MODE', true);
require $root . '/api/index.php';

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

// 1. Vocabulary + labels exist in all six locales.
$langs = ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt'];
$allergenKeys = householdAllergenKeys();
$dietKeys = householdDietKeys();
$check(count($allergenKeys) === 14, '14 EU allergen keys are declared');
$check(count($dietKeys) === 6, '6 diet keys are declared');
foreach ($langs as $lang) {
    $tr = json_decode((string)file_get_contents($root . "/translations/{$lang}.json"), true);
    $vocab = json_decode((string)file_get_contents($root . "/api/vocab/{$lang}.json"), true);
    $pr = json_decode((string)file_get_contents($root . "/api/prompts/{$lang}.json"), true);
    foreach ($allergenKeys as $key) {
        $check(isset($tr['household']['allergen_' . $key]), "{$lang}: translations.household.allergen_{$key}");
        $check(!empty($vocab['household']['allergens'][$key]), "{$lang}: vocab.household.allergens.{$key}");
        $check(isset($pr['recipe_extra']['household_allergen_' . $key]), "{$lang}: prompts.recipe_extra.household_allergen_{$key}");
    }
    foreach ($dietKeys as $key) {
        $check(isset($tr['household']['diet_' . $key]), "{$lang}: translations.household.diet_{$key}");
        $check(isset($pr['recipe_extra']['household_diet_' . $key]), "{$lang}: prompts.recipe_extra.household_diet_{$key}");
        if ($key !== 'omnivore' && $key !== 'gluten_free') {
            $check(isset($vocab['household']['diet_terms'][$key]), "{$lang}: vocab.household.diet_terms.{$key}");
        }
    }
    $check(isset($tr['household']['error_constraint']), "{$lang}: household.error_constraint exists");
}

// 2. The validator: hard refusal on allergen, diet, avoid and kcal.
$diners = [
    ['id' => 1, 'name' => 'Luca', 'diet' => 'omnivore', 'allergies' => ['milk'], 'avoid' => [], 'kcal_target' => null],
    ['id' => 2, 'name' => 'Anna', 'diet' => 'vegan', 'allergies' => [], 'avoid' => ['funghi'], 'kcal_target' => null],
    ['id' => 3, 'name' => 'Marco', 'diet' => 'gluten_free', 'allergies' => [], 'avoid' => [], 'kcal_target' => 1800],
];

$milkRecipe = [
    'title' => 'Pasta al burro',
    'ingredients' => [['name' => 'Pasta'], ['name' => 'Burro'], ['name' => 'Sale']],
    'steps' => ['Cuoci la pasta e condisci con il burro.'],
    'nutrition' => ['kcal' => 450],
];
$v1 = householdRecipeViolations($milkRecipe, $diners);
$check(in_array('milk', array_column($v1, 'key'), true), 'milk allergen + vegan catch butter');
$check(in_array('gluten_free', array_column($v1, 'key'), true), 'gluten-free diet catches pasta');
$check(count(array_filter($v1, static fn($v) => $v['name'] === 'Luca' && $v['type'] === 'allergen')) === 1, 'allergy reported per member');
$check(count(array_filter($v1, static fn($v) => $v['name'] === 'Anna' && $v['type'] === 'diet')) >= 1, 'vegan diet reported per member');

$safeRecipe = [
    'title' => 'Verdure al vapore',
    'ingredients' => [['name' => 'Zucchine'], ['name' => 'Carote'], ['name' => 'Olio extravergine di oliva']],
    'steps' => ['Cuoci le verdure al vapore e condisci con olio.'],
    'nutrition' => ['kcal' => 320],
];
$check(householdRecipeViolations($safeRecipe, $diners) === [], 'a safe vegetable dish passes every profile');

$avoidRecipe = [
    'title' => 'Funghi trifolati',
    'ingredients' => [['name' => 'Funghi champignon']],
    'steps' => ['Salta i funghi in padella.'],
    'nutrition' => ['kcal' => 200],
];
$check(in_array('avoid', array_column(householdRecipeViolations($avoidRecipe, $diners), 'type'), true), 'disliked ingredient is caught');

$heavyRecipe = [
    'title' => 'Piatto esagerato',
    'ingredients' => [['name' => 'Zucchine']],
    'steps' => ['Prepara.'],
    'nutrition' => ['kcal' => 2400],
];
$check(in_array('kcal', array_column(householdRecipeViolations($heavyRecipe, $diners), 'type'), true), 'a meal above the daily kcal target is caught');

// 3. Prompt block + provenance + localized refusal.
$block = householdPromptBlock($diners, 'it');
$check(str_contains($block, 'Luca') && str_contains($block, 'Anna') && str_contains($block, 'Marco'), 'prompt block names every diner');
$check(str_contains($block, 'Latte'), 'prompt block names the allergen label');
$prov = ['title' => 'Test'];
householdAttachProvenance($prov, $diners);
$check(count($prov['household_profiles'] ?? []) === 3, 'provenance lists the profiles');
$msg = householdViolationMessage($v1, 'it');
$check(stripos($msg, 'Luca') !== false && stripos($msg, 'profili') !== false, 'refusal message is localized and names the profile');

// 4. CRUD on in-memory SQLite.
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
householdEnsureTables($db);
$save = householdMemberSave($db, ['name' => 'Giulia', 'diet' => 'vegetarian', 'allergies' => ['gluten'], 'avoid' => 'funghi, gorgonzola', 'kcal_target' => 2000]);
$check(!empty($save['success']) && (int)($save['member']['id'] ?? 0) > 0, 'member created');
$id = (int)$save['member']['id'];
$list = householdMembersList($db);
$check(count($list) === 1 && $list[0]['diet'] === 'vegetarian' && $list[0]['allergies'] === ['gluten'] && count($list[0]['avoid']) === 2, 'member stored and normalized');
$upd = householdMemberSave($db, ['id' => $id, 'name' => 'Giulia', 'diet' => 'vegan', 'allergies' => []]);
$check(!empty($upd['success']) && ($upd['member']['diet'] ?? '') === 'vegan', 'member updated');
$bad = householdMemberSave($db, ['name' => 'X', 'diet' => 'unknown']);
$check(empty($bad['success']) && ($bad['error_key'] ?? '') === 'household.error_diet', 'invalid diet refused');
$bad2 = householdMemberSave($db, ['name' => 'X', 'allergies' => ['unicorn']]);
$check(empty($bad2['success']) && ($bad2['error_key'] ?? '') === 'household.error_allergen', 'unknown allergen refused');
$del = householdMemberSave($db, ['id' => $id, 'delete' => true]);
$check(!empty($del['success']) && count(householdMembersList($db)) === 0, 'member deleted');
$check(householdResolveDiners($db, null) === [], 'empty household resolves to no diners');
$save2 = householdMemberSave($db, ['name' => 'Giulia', 'diet' => 'vegan']);
$id2 = (int)($save2['member']['id'] ?? 0);
$check(count(householdResolveDiners($db, [$id2])) === 1, 'explicit diner id resolves');
$check(count(householdResolveDiners($db, null)) === 1, 'no explicit diners resolves to everybody');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} household profile check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} household profile checks passed.\n";

