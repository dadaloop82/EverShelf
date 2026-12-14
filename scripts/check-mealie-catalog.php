<?php
/**
 * check-mealie-catalog.php — end-to-end verification for Phases 1–5:
 *   1. Phase 1: per-request memoization in mealieRecipePantryCoverage()
 *   2. Phase 2: sidecar SQLite catalog (data/mealie_index.db), FTS5, duration parser
 *   3. Phase 3: stateless pantry fingerprint, materialized coverage, paginated mealie_catalog
 *   4. Phase 5: tiered missing classification (critical / possible_alt / optional),
 *               Title-Hero guard, baking chemistry safety, and custom overrides
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-catalog-test-' . getmypid();
@mkdir($tmpDir, 0775, true);

$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=en\nDEMO_MODE=1\n");
putenv("EVERSHELF_ENV_FILE={$envFile}");
$_ENV['EVERSHELF_ENV_FILE'] = $envFile;
putenv("EVERSHELF_MEALIE_INDEX_PATH={$tmpDir}/mealie_index.db");
putenv("EVERSHELF_CUSTOM_SUBSTITUTIONS_PATH={$tmpDir}/custom_subs.json");

define('CRON_MODE', true);
require $root . '/api/index.php';
require_once $root . '/api/lib/recipe_catalog.php';

$fail = 0;
$pass = 0;
$check = static function (bool $cond, string $label) use (&$fail, &$pass): void {
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

// ── 1. Duration parser ─────────────────────────────────────────────────────────
$check(mealieIndexParseDurationMinutes('PT25M') === 25, 'ISO PT25M -> 25');
$check(mealieIndexParseDurationMinutes('PT1H30M') === 90, 'ISO PT1H30M -> 90');
$check(mealieIndexParseDurationMinutes('45 min') === 45, 'text 45 min -> 45');
$check(mealieIndexParseDurationMinutes('') === null, 'empty duration -> null');

// ── 2. Phase 1 memoization ─────────────────────────────────────────────────────
$pantry = [
    ['name' => 'Milk', 'quantity' => 1000, 'unit' => 'ml'],
    ['name' => 'Sugar (granulated)', 'quantity' => 500, 'unit' => 'g'],
    ['name' => 'Cooking rice wine', 'quantity' => 400, 'unit' => 'ml'],
];
$pNames = mealieUsablePantryNames($pantry);
$mCache = [];
$rA = ['ingredients' => [['name' => 'milk'], ['name' => 'sugar'], ['name' => 'sake']]];
$rB = ['ingredients' => [['name' => 'milk'], ['name' => 'sugar']]];
$covA = mealieRecipePantryCoverage($rA, $pantry, $pNames, $mCache);
$covB = mealieRecipePantryCoverage($rB, $pantry, $pNames, $mCache);
$check($covA['matched'] === 2 && $covA['missing'] === ['sake'], 'Phase 1 covA exact');
$check($covB['matched'] === 2 && $covB['missing'] === [], 'Phase 1 covB exact');
$check(isset($mCache['milk'], $mCache['sugar'], $mCache['sake']), 'Phase 1 cache populated');

// ── 3. Phase 2 + 3: Sidecar DB, FTS5, pantry fingerprint & catalog queries ─────
$pantryDb = new PDO('sqlite:' . $tmpDir . '/pantry.db');
$pantryDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pantryDb->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, brand TEXT DEFAULT "", category TEXT DEFAULT "", unit TEXT, default_quantity REAL DEFAULT 1, package_unit TEXT DEFAULT "", is_medical INTEGER DEFAULT 0, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$pantryDb->exec('CREATE TABLE inventory (id INTEGER PRIMARY KEY, product_id INTEGER, location TEXT, quantity REAL, expiry_date TEXT, opened_at TEXT, frozen_at TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$pantryDb->exec("INSERT INTO products (id, name, unit) VALUES (1, 'Milk', 'ml'), (2, 'Sugar (granulated)', 'g'), (3, 'Cooking rice wine', 'ml'), (4, 'Haday soy sauce', 'ml'), (5, 'Honey', 'g'), (6, 'Fresh chicken thighs', 'conf')");
$soonDate = date('Y-m-d', strtotime('+2 days'));
$pantryDb->exec("INSERT INTO inventory (id, product_id, location, quantity, expiry_date) VALUES (1, 1, 'Fridge', 1000, '2099-01-01'), (2, 2, 'Pantry', 500, '2099-01-01'), (3, 3, 'Pantry', 400, '2099-01-01'), (4, 4, 'Pantry', 400, '2099-01-01'), (5, 5, 'Pantry', 500, '2099-01-01'), (6, 6, 'Fridge', 4, '{$soonDate}')");

$idx = mealieIndexDb();
$idx->beginTransaction();
mealieIndexUpsertRecipe($idx, [
    'mealie_slug' => 'sweet-milk',
    'mealie_id'   => 'id-1',
    'title'       => 'Warm Sweet Milk',
    'servings'    => 2,
    'total_time'  => 'PT10M',
    'categories'  => ['Drink'],
    'tags'        => ['quick'],
    'ingredients' => [
        ['name' => 'milk', 'qty' => '250', 'unit' => 'ml', 'raw' => '250 ml milk'],
        ['name' => 'sugar', 'qty' => '1', 'unit' => 'tbsp', 'raw' => '1 tbsp sugar'],
    ],
    'steps' => ['Warm milk and stir in sugar.'],
]);
mealieIndexUpsertRecipe($idx, [
    'mealie_slug' => 'teriyaki-chicken',
    'mealie_id'   => 'id-2',
    'title'       => 'Honey Teriyaki Chicken',
    'servings'    => 4,
    'total_time'  => 'PT25M',
    'categories'  => ['Dinner'],
    'tags'        => ['Asian', 'Chicken'],
    'ingredients' => [
        ['name' => 'chicken thighs', 'qty' => '500', 'unit' => 'g', 'raw' => '500 g chicken thighs'],
        ['name' => 'soy sauce', 'qty' => '3', 'unit' => 'tbsp', 'raw' => '3 tbsp soy sauce'],
        ['name' => 'honey', 'qty' => '2', 'unit' => 'tbsp', 'raw' => '2 tbsp honey'],
        ['name' => 'sake', 'qty' => '2', 'unit' => 'tbsp', 'raw' => '2 tbsp sake'],
    ],
    'steps' => ['Sear chicken and glaze.'],
]);
mealieIndexUpsertRecipe($idx, [
    'mealie_slug' => 'parsley-pasta',
    'mealie_id'   => 'id-3',
    'title'       => 'Parsley Garlic Pasta',
    'servings'    => 2,
    'total_time'  => 'PT20M',
    'categories'  => ['Dinner'],
    'tags'        => ['Italian'],
    'ingredients' => [
        ['name' => 'parsley', 'qty' => '1', 'unit' => 'bunch', 'raw' => '1 bunch parsley'],
        ['name' => 'garlic', 'qty' => '3', 'unit' => 'cloves', 'raw' => '3 cloves garlic'],
        ['name' => 'chili flakes', 'qty' => '1', 'unit' => 'tsp', 'raw' => '1 tsp chili flakes (optional)'],
    ],
    'steps' => ['Cook pasta and toss.'],
]);
$idx->commit();

$catAll = recipeCatalogQuery($pantryDb, ['max_missing' => 'any']);
$check($catAll['success'] === true && $catAll['counts']['all'] === 3, 'catalog all count === 3');
$check($catAll['counts']['cookable'] === 1, 'catalog cookable === 1');
$check($catAll['counts']['one_away'] === 1, 'catalog one_away === 1');
$check($catAll['counts']['with_alts'] === 1, 'catalog with_alts === 1 (teriyaki via cooking rice wine)');

$catFts = recipeCatalogQuery($pantryDb, ['q' => 'teriyaki', 'max_missing' => 'any']);
$check($catFts['total'] === 1 && $catFts['recipes'][0]['slug'] === 'teriyaki-chicken', 'FTS5 search finds teriyaki-chicken');

$catAlts = recipeCatalogQuery($pantryDb, ['max_missing' => '0', 'include_alts' => 1]);
$check($catAlts['total'] === 2, 'include_alts=1 surfaces teriyaki-chicken alongside sweet-milk');

// Exact tab filter modes match their tab badge counts
$catOneAway = recipeCatalogQuery($pantryDb, ['filter' => 'one_away']);
$check($catOneAway['total'] === 1 && ($catOneAway['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'filter=one_away returns ONLY 1-missing recipes');
$catWithAlts = recipeCatalogQuery($pantryDb, ['filter' => 'with_alts']);
$check($catWithAlts['total'] === 1 && ($catWithAlts['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'filter=with_alts returns ONLY alt-solvable recipes');
$catTwoAway = recipeCatalogQuery($pantryDb, ['filter' => 'two_away']);
$check($catTwoAway['total'] === 0, 'filter=two_away returns ONLY 2-missing recipes (0 here)');

// Facets & exact tag/category filtering
$check(!empty($catAll['facets']['categories']) && !empty($catAll['facets']['tags']), 'catalog returns categories & tags facets');
$catAsian = recipeCatalogQuery($pantryDb, ['max_missing' => 'any', 'tag' => 'asian']);
$check($catAsian['total'] === 1 && ($catAsian['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'tag=asian filters to teriyaki-chicken');
$catMulti = recipeCatalogQuery($pantryDb, ['max_missing' => 'any', 'tags' => 'asian,chicken']);
$check($catMulti['total'] === 1 && ($catMulti['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'tags=asian,chicken AND-filters cleanly');
$catMultiNone = recipeCatalogQuery($pantryDb, ['max_missing' => 'any', 'tags' => 'asian,italian']);
$check($catMultiNone['total'] === 0, 'tags=asian,italian returns 0 when no recipe has both');
$catDinner = recipeCatalogQuery($pantryDb, ['max_missing' => 'any', 'category' => 'Dinner']);
$check($catDinner['total'] === 2, 'category=Dinner filters cleanly');

// ── 4. Phase 5: Detail tiers, Title-Hero guard, baking safety, custom override ─
$detTeri = recipeCatalogGetDetail($pantryDb, 'teriyaki-chicken');
$sakeRow = array_values(array_filter($detTeri['recipe']['ingredients'], static fn($i) => $i['food_name'] === 'sake'))[0] ?? null;
$check($sakeRow !== null && $sakeRow['tier'] === 'possible_alt', 'sake classified as possible_alt');
$check(($sakeRow['alternative']['product_name'] ?? '') === 'Cooking rice wine', 'sake alt -> Cooking rice wine');

$detParsley = recipeCatalogGetDetail($pantryDb, 'parsley-pasta');
$byName = [];
foreach ($detParsley['recipe']['ingredients'] as $i) $byName[$i['food_name']] = $i;
$check(($byName['parsley']['tier'] ?? '') === 'critical' && ($byName['parsley']['reason'] ?? '') === 'title_hero', 'Title-Hero guard keeps parsley critical in Parsley Garlic Pasta');
$check(($byName['chili flakes']['tier'] ?? '') === 'optional', 'explicit (optional) marker classified as optional');

// Non-title-hero garnish is optional
$stocked = recipeCatalogLoadStockedProducts($pantryDb);
$gTest = recipeClassifyMissingIngredient('Garlic Butter Chicken', 'parsley', '2 tbsp parsley', $stocked);
$check($gTest['tier'] === 'optional' && $gTest['reason'] === 'garnish', 'non-title parsley classified as optional garnish');

// Baking chemistry safety: baking soda must NEVER swap to baking powder
$bakeStock = [10 => ['product_id' => 10, 'name' => 'Baking powder', 'location' => 'Pantry']];
$bakeTest = recipeClassifyMissingIngredient('Chocolate Cake', 'baking soda', '1 tsp baking soda', $bakeStock);
$check($bakeTest['tier'] === 'critical' && $bakeTest['alternative'] === null, 'baking soda never swaps to baking powder');

// Household custom override
file_put_contents($tmpDir . '/custom_subs.json', json_encode(['heavy cream' => [['alt' => 'milk', 'ratio' => '1:1', 'note' => 'household pref']]]));
$customTest = recipeClassifyMissingIngredient('Creamy Soup', 'heavy cream', '1 cup heavy cream', $stocked);
$check($customTest['tier'] === 'possible_alt' && ($customTest['alternative']['product_name'] ?? '') === 'Milk', 'custom_substitutions.json override works');

// Cleanup
array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} Mealie catalog & culinary intelligence checks passed.\n";
