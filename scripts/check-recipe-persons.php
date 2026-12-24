<?php
/**
 * check-recipe-persons.php — «Persone predefinite» reaches every recipe entry point.
 *
 * A household of one cooks for one. Settings → 👥 Persone predefinite writes DEFAULT_PERSONS in
 * .env, but the AI side kept answering "for two": `chat_to_recipe` and the chat prompt fell back
 * to 2, the meal planner filled a missing `persons` with 2, `mealie_probe` probed for 2. The
 * recipe saved with no persons of its own was archived as «2 persone» and its quantities doubled.
 *
 * These cases lock: the configured default is what the helpers answer, a servings number stated
 * in a chat reply still wins, and no entry point hardcodes 2 any more.
 *
 *   php scripts/check-recipe-persons.php
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-recipe-persons-' . getmypid();
@mkdir($tmpDir, 0775, true);
$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=it\nDEMO_MODE=1\nDEFAULT_PERSONS=1\n");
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

// 1. The household default is the number the helpers answer — not a literal 2.
$check(recipeDefaultPersons() === 1, 'recipeDefaultPersons() reads DEFAULT_PERSONS=1');
$check(mealPlannerDefaultPersons() === 1, 'mealPlannerDefaultPersons() reads DEFAULT_PERSONS=1');

// 2. A servings number the chat reply really states wins; a reply that states none keeps the
//    household default instead of the model's habit of two.
$check(recipeServingsStatedInText("## Pasta al pomodoro\n\nIngredienti per 2 persone") === 2, 'states «per 2 persone»');
$check(recipeServingsStatedInText('For 4 people: boil the pasta, add the passata.') === 4, 'states «for 4 people»');
$check(recipeServingsStatedInText('Para 3 personas: hervir la pasta.') === 3, 'states «para 3 personas»');
$check(recipeServingsStatedInText("## Pasta al pomodoro\nIngredienti: pasta, passata, basilico") === null, 'no servings stated → null');
$check(recipeServingsStatedInText('Per 1 persona: 80 g di pasta') === 1, 'states «per 1 persona»');
$check(recipeServingsStatedInText('Per 99 persone') === null, 'absurd count is not trusted');

// 3. The meal planner fills a missing number with the household default.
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

$db->exec("INSERT INTO products (id, name, category, unit) VALUES (1, 'Pasta', 'pasta', 'g')");
$db->exec("INSERT INTO inventory (product_id, location, quantity, expiry_date) VALUES (1, 'dispensa', 500, '2028-01-01')");
// A recipe archived without its own `persons` (the shape the AI used to save).
$recipeJson = json_encode([
    'title' => 'Pasta in bianco',
    'ingredients' => [['name' => 'Pasta', 'qty' => '80 g']],
    'steps' => ['Cuoci la pasta.'],
]);
$db->prepare("INSERT INTO recipes (id, date, meal, recipe_json) VALUES (1, '2026-12-24', 'libero', ?)")->execute([$recipeJson]);

$search = mealPlannerRecipeSearch($db, 'local', 'pasta');
$check((int)($search['recipes'][0]['servings'] ?? 0) === 1, 'planner search answers the household default, not 2');
$detail = mealPlannerRecipeDetail($db, 'local', '1');
$check((int)($detail['recipe']['portions'] ?? 0) === 1, 'planner detail answers the household default, not 2');

$save = mealPlannerEntrySave($db, [
    'date' => '2026-12-14', 'slot' => 'lunch',
    'recipe' => [
        'source' => 'local', 'ref' => '1', 'title' => 'Pasta in bianco',
        'ingredients' => $detail['recipe']['ingredients'], 'steps' => $detail['recipe']['steps'],
    ],
]);
$check((int)($save['entry']['portions'] ?? 0) === 1, 'planner entry saved without portions takes the household default');

// 4. No entry point hardcodes two people any more.
$indexSrc = (string)file_get_contents($root . '/api/index.php');
$plannerSrc = (string)file_get_contents($root . '/api/lib/meal_planner.php');
$mealieSrc = (string)file_get_contents($root . '/api/lib/mealie.php');
$appJsSrc = (string)file_get_contents($root . '/assets/js/app.js');

$check(preg_match('/\$input\s*\[\s*[\'"]persons[\'"]\s*\]\s*\?\?\s*2\b/', $indexSrc) === 0, 'no `$input[persons] ?? 2` left in api/index.php');
$check(preg_match('/\?\?\s*2\s*\)/', $plannerSrc) === 0, 'no `?? 2` servings fallback left in meal_planner.php');
$check(strpos($mealieSrc, 'int $persons = 2') === false, 'mealieProbeCompatible does not default to 2');
$check(strpos($appJsSrc, 'recipe.persons = 2') === false, 'app.js does not default recipe.persons to 2');
// The chat override: the household default wins unless the reply states its own servings.
$check(strpos($indexSrc, 'recipeServingsStatedInText($replyText) ?? $persons') !== false, 'chatToRecipe forces the served persons after parsing');
// The kitchen chat prompt carries the household servings.
$check(strpos($indexSrc, 'HOUSEHOLD SERVINGS') !== false, 'the kitchen chat prompt states the household servings');
$check(strpos($appJsSrc, 'quick_recipe_prompt_one') !== false, 'the quick-recipe prompt follows Settings → Persone predefinite');

echo "check-recipe-persons: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
