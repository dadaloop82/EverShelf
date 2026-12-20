<?php
/**
 * check-mealie-catalog.php — verification for the Mealie sidecar catalog:
 *   1. Per-request memoization in mealieRecipePantryCoverage()
 *   2. Sidecar SQLite catalog (data/mealie_index.db), FTS5, facets, duration parser
 *   3. Stateless pantry fingerprint, inverted candidate matcher, materialized scores,
 *      paginated mealie_catalog (exact tab filters, multi-tag AND, FTS), and detail endpoint
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-catalog-test-' . getmypid();
@mkdir($tmpDir, 0775, true);

$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=en\nDEMO_MODE=1\n");
putenv("EVERSHELF_ENV_FILE={$envFile}");
$_ENV['EVERSHELF_ENV_FILE'] = $envFile;
putenv("EVERSHELF_MEALIE_INDEX_PATH={$tmpDir}/mealie_index.db");

define('CRON_MODE', true);
require $root . '/api/index.php';
require_once $root . '/api/lib/recipe_catalog.php';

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

// ── 1. ISO-8601 & text duration parser ───────────────────────────────────────
$check(mealieIndexParseDurationMinutes('PT30M') === 30, 'parse PT30M === 30');
$check(mealieIndexParseDurationMinutes('PT1H15M') === 75, 'parse PT1H15M === 75');
$check(mealieIndexParseDurationMinutes('45 minutes') === 45, 'parse "45 minutes" === 45');
$check(mealieIndexParseDurationMinutes('1 hr 20 min') === 80, 'parse "1 hr 20 min" === 80');
$check(mealieIndexParseDurationMinutes('') === null, 'parse empty === null');

// ── 1b. Unparsed Mealie ingredient lines: the FOOD name, not the measure ────
// Mealie fills `food` only when its own parser recognises the line; a real library left
// 244 ingredients with `food: null`, so «200 ml Latte di Montagna (Mila)» became the name and
// the pantry matcher scored 0 against a shelf that held the product («Manca» where it is not).
$lineCases = [
    '400 g Gnocco' => 'Gnocco',
    '200 ml Latte di Montagna (Mila)' => 'Latte di Montagna (Mila)',
    '1 cucchiaino Olio extra vergine di oliva dalla quercia' => 'Olio extra vergine di oliva dalla quercia',
    '1/4 Aglio rosso (Duoccio)' => 'Aglio rosso (Duoccio)',
    '70-80 g Riso Basmati (Vero Nobile)' => 'Riso Basmati (Vero Nobile)',
    '0.37 conf Ceci (Primia)' => 'Ceci (Primia)',
    '10 g Burro: (fuso) + q.b. per ungere la padella' => 'Burro',
    'Sale marino iodato' => 'Sale marino iodato',
    'Farina 00' => 'Farina 00',
];
foreach ($lineCases as $raw => $want) {
    $got = mealieIngredientLineName($raw);
    $check($got === $want, "ingredient line name: {$raw} → {$got}");
}
$unparsedIng = ['quantity' => null, 'unit' => null, 'food' => null, 'note' => '400 g Gnocco', 'display' => '400 g Gnocco'];
$check(mealieIndexExtractFoodName($unparsedIng) === 'Gnocco', 'index food name cleans an unparsed line');
$normClean = mealieNormalizeRecipe(['name' => 'Test', 'recipeIngredient' => [$unparsedIng]]);
$check(($normClean['ingredients'][0]['name'] ?? '') === 'Gnocco', 'normalizer cleans an unparsed line');
$rawFood = ['food' => ['name' => 'cornstarch'], 'display' => '2 ½ tablespoons cornstarch'];
$check(mealieIndexExtractFoodName($rawFood) === 'cornstarch', 'parsed food name wins over the display line');

// ── 2. Per-request match memoization ─────────────────────────────────────────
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
$check($covA['matched'] === 2 && $covA['missing'] === ['sake'], 'memoized covA exact');
$check($covB['matched'] === 2 && $covB['missing'] === [], 'memoized covB exact');
$check(isset($mCache['milk'], $mCache['sugar'], $mCache['sake']), 'match cache populated');

// ── 3. Sidecar DB, FTS5, facets, materialized scores & catalog queries ───────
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
        ['name' => 'chili flakes', 'qty' => '1', 'unit' => 'tsp', 'raw' => '1 tsp chili flakes'],
    ],
    'steps' => ['Cook pasta and toss.'],
]);
$idx->commit();

$catAll = recipeCatalogQuery($pantryDb, ['filter' => 'all']);
$check($catAll['success'] === true && $catAll['counts']['all'] === 3, 'catalog all count === 3');
$check($catAll['counts']['cookable'] === 1, 'catalog cookable === 1');
$check($catAll['counts']['one_away'] === 1, 'catalog one_away === 1');

$catCook = recipeCatalogQuery($pantryDb, ['filter' => 'cookable']);
$check($catCook['total'] === 1 && ($catCook['recipes'][0]['slug'] ?? '') === 'sweet-milk', 'filter=cookable returns only sweet-milk');

$catOneAway = recipeCatalogQuery($pantryDb, ['filter' => 'one_away']);
$check($catOneAway['total'] === 1 && ($catOneAway['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'filter=one_away returns only teriyaki-chicken');

$catTwoAway = recipeCatalogQuery($pantryDb, ['filter' => 'two_away']);
$check($catTwoAway['total'] === 0, 'filter=two_away returns 0');

$catFts = recipeCatalogQuery($pantryDb, ['q' => 'teriyaki', 'filter' => 'all']);
$check($catFts['total'] === 1 && ($catFts['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'FTS5 search matches teriyaki');

$check(!empty($catAll['facets']['categories']) && !empty($catAll['facets']['tags']), 'catalog returns categories & tags facets');
$catAsian = recipeCatalogQuery($pantryDb, ['filter' => 'all', 'tag' => 'asian']);
$check($catAsian['total'] === 1 && ($catAsian['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'tag=asian filters to teriyaki-chicken');
$catMulti = recipeCatalogQuery($pantryDb, ['filter' => 'all', 'tags' => 'asian,chicken']);
$check($catMulti['total'] === 1 && ($catMulti['recipes'][0]['slug'] ?? '') === 'teriyaki-chicken', 'tags=asian,chicken AND-filters cleanly');
$catMultiNone = recipeCatalogQuery($pantryDb, ['filter' => 'all', 'tags' => 'asian,italian']);
$check($catMultiNone['total'] === 0, 'tags=asian,italian returns 0 when no recipe has both');
$catDinner = recipeCatalogQuery($pantryDb, ['filter' => 'all', 'category' => 'Dinner']);
$check($catDinner['total'] === 2, 'category=Dinner filters cleanly');

$det = recipeCatalogGetDetail($pantryDb, 'teriyaki-chicken');
$check($det['success'] === true && ($det['recipe']['summary']['in_pantry'] ?? 0) === 3, 'detail endpoint returns 3 in_pantry ingredients');

// Cleanup
array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} Mealie sidecar catalog checks passed.\n";
