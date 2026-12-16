<?php
/**
 * check-meal-planner.php — guard test for the weekly meal planner (#283).
 *
 *   php scripts/check-meal-planner.php
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-planner-' . getmypid();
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

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("
    CREATE TABLE products (
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, brand TEXT DEFAULT '',
        category TEXT DEFAULT 'altro', unit TEXT DEFAULT 'g', default_quantity REAL DEFAULT 1,
        package_unit TEXT DEFAULT '', is_medical INTEGER DEFAULT 0, shopping_name TEXT DEFAULT ''
    );
    CREATE TABLE inventory (
        id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL,
        location TEXT NOT NULL DEFAULT 'dispensa', quantity REAL NOT NULL DEFAULT 0,
        expiry_date DATE, opened_at DATETIME DEFAULT NULL, vacuum_sealed INTEGER DEFAULT 0
    );
    CREATE TABLE recipes (
        id INTEGER PRIMARY KEY AUTOINCREMENT, date TEXT DEFAULT '', meal TEXT DEFAULT '',
        recipe_json TEXT DEFAULT '{}', created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        is_favorite INTEGER DEFAULT 0, rating INTEGER DEFAULT 0
    );
    CREATE TABLE shopping_list (
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, raw_name TEXT DEFAULT '',
        specification TEXT DEFAULT '', added_at INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0
    );
    CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT, updated_at TEXT);
");
$db->exec("CREATE UNIQUE INDEX idx_shopping_list_name ON shopping_list(lower(name))");
mealPlannerEnsureTables($db);

$db->exec("INSERT INTO products (id, name, category, unit) VALUES (1, 'Pasta', 'pasta', 'g'), (2, 'Passata di pomodoro', 'conserve', 'g')");
$db->exec("INSERT INTO inventory (product_id, location, quantity, expiry_date) VALUES (1, 'dispensa', 500, '2028-01-01')");
$recipeJson = json_encode([
    'title' => 'Pasta al pomodoro',
    'persons' => 2,
    'ingredients' => [['name' => 'Pasta', 'qty' => '200 g'], ['name' => 'Passata di pomodoro', 'qty' => '300 g']],
    'steps' => ['Cuoci la pasta.', 'Aggiungi la passata.'],
]);
$db->prepare("INSERT INTO recipes (id, date, meal, recipe_json) VALUES (1, '2026-12-01', 'pranzo', ?)")->execute([$recipeJson]);

// 1. Week helpers.
$check(mealPlannerWeekStart('2026-12-16') === '2026-12-14', 'Wednesday maps to its Monday');
$days = mealPlannerWeekDates('2026-12-14');
$check(count($days) === 7 && $days[0] === '2026-12-14' && $days[6] === '2026-12-20', 'seven dates from Monday to Sunday');

// 2. Read-only recipe search + detail (local archive).
$search = mealPlannerRecipeSearch($db, 'local', 'pasta');
$check(!empty($search['success']) && count($search['recipes']) === 1 && $search['recipes'][0]['title'] === 'Pasta al pomodoro', 'local recipe search finds the archive recipe');
$detail = mealPlannerRecipeDetail($db, 'local', '1');
$check(!empty($detail['success']) && count($detail['recipe']['ingredients']) === 2 && count($detail['recipe']['steps']) === 2, 'local recipe detail returns ingredients and steps');

// 3. Assign to a cell, verdict partial and weekly missing list.
$save = mealPlannerEntrySave($db, [
    'date' => '2026-12-14', 'slot' => 'lunch',
    'recipe' => [
        'source' => 'local', 'ref' => '1', 'title' => 'Pasta al pomodoro', 'portions' => 2,
        'ingredients' => $detail['recipe']['ingredients'], 'steps' => $detail['recipe']['steps'],
    ],
]);
$check(!empty($save['success']) && ($save['entry']['title'] ?? '') === 'Pasta al pomodoro', 'entry saved in the planner');
$week = mealPlannerWeekPlan($db, '2026-12-14');
$verdict = $week['verdicts']['2026-12-14']['lunch'] ?? [];
$check(($verdict['status'] ?? '') === 'partial', 'verdict is partial when one ingredient is in the pantry and one is missing');
$missingNames = array_column($verdict['missing'] ?? [], 'name');
$check($missingNames === ['Passata di pomodoro'], 'only the missing ingredient is listed');
$missingWeek = mealPlannerWeekMissing($db, '2026-12-14');
$check(count($missingWeek) === 1 && $missingWeek[0]['name'] === 'Passata di pomodoro' && $missingWeek[0]['recipe_count'] === 1, 'weekly missing list deduplicates across meals');

// 4. Add the whole week's missing ingredients to the shopping list (no duplicates on re-run).
$add1 = mealPlannerAddMissingToShopping($db, '2026-12-14');
$check(!empty($add1['success']) && (int)($add1['added'] ?? 0) === 1, 'missing ingredient added to the shopping list');
$rows = $db->query('SELECT name, raw_name FROM shopping_list')->fetchAll(PDO::FETCH_ASSOC);
$rowText = $rows ? ((string)($rows[0]['name'] ?? '') . ' ' . (string)($rows[0]['raw_name'] ?? '')) : '';
$check(count($rows) === 1 && stripos($rowText, 'passata') !== false, 'shopping row holds the missing ingredient');
$add2 = mealPlannerAddMissingToShopping($db, '2026-12-14');
$check((int)($add2['added'] ?? 0) === 0, 'second add adds nothing');
$count = (int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();
$check($count === 1, 'shopping list still has one row');

// 5. Portions edit, move and clear survive a reload.
$entry = $week['entries']['2026-12-14']['lunch'];
mealPlannerEntrySave($db, ['date' => '2026-12-14', 'slot' => 'lunch', 'recipe' => [
    'source' => $entry['source'], 'ref' => $entry['ref'], 'title' => $entry['title'],
    'portions' => 4, 'ingredients' => $entry['ingredients'], 'steps' => $entry['steps'],
]]);
$week2 = mealPlannerWeekPlan($db, '2026-12-14');
$check((int)($week2['entries']['2026-12-14']['lunch']['portions'] ?? 0) === 4, 'portions change is saved');
$move = mealPlannerEntrySave($db, ['date' => '2026-12-15', 'slot' => 'dinner', 'move' => true, 'from_date' => '2026-12-14', 'from_slot' => 'lunch']);
$week3 = mealPlannerWeekPlan($db, '2026-12-14');
$check(!empty($move['success']) && empty($week3['entries']['2026-12-14']['lunch'] ?? null), 'move clears the source cell');
$check(($week3['entries']['2026-12-15']['dinner']['title'] ?? '') === 'Pasta al pomodoro' && (int)($week3['entries']['2026-12-15']['dinner']['portions'] ?? 0) === 4, 'move keeps title and portions in the destination cell');
mealPlannerEntrySave($db, ['date' => '2026-12-15', 'slot' => 'dinner', 'clear' => true]);
$week4 = mealPlannerWeekPlan($db, '2026-12-14');
$check(empty($week4['entries']['2026-12-15']['dinner'] ?? null), 'clear removes the entry');

// 6. Tandoor adapter normalization (pure, no live server needed).
$tandoor = tandoorRecipeNormalize([
    'id' => 77,
    'name' => 'Curry di ceci',
    'servings' => 4,
    'working_time' => 20,
    'waiting_time' => 15,
    'recipe_ingredient' => [
        ['food' => ['name' => 'Ceci'], 'unit' => ['name' => 'g'], 'amount' => 250],
        ['food' => null, 'ingredient' => ['name' => 'Curry'], 'unit' => null, 'amount' => '2 tbsp'],
    ],
    'steps' => [['instruction' => 'Soffriggi le spezie.'], ['description' => 'Aggiungi i ceci.']],
], '77');
$check($tandoor['title'] === 'Curry di ceci' && $tandoor['source'] === 'tandoor' && $tandoor['ref'] === '77', 'Tandoor recipe title/source/ref normalized');
$check(count($tandoor['ingredients']) === 2 && $tandoor['ingredients'][0]['qty'] === '250 g' && $tandoor['ingredients'][1]['qty'] === '2 tbsp', 'Tandoor ingredients and quantities normalized');
$check(count($tandoor['steps']) === 2 && $tandoor['total_minutes'] === 35 && $tandoor['portions'] === 4, 'Tandoor steps, time and servings normalized');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} meal planner check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} meal planner checks passed.\n";

