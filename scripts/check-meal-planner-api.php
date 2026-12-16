<?php
declare(strict_types=1);
/**
 * Unit & SQLite integration tests for read-only Meal Planner & Ad-Hoc Pantry APIs:
 *   - pantry_check (in_pantry, free_staple, possible_alt, critical)
 *   - mealie_shopping_plan (deduplication, tier escalation, shared pantry, not_found_slugs)
 *   - meal_planner_context (expiring_soon, cookable_recipes, almost_ready_recipes, shopping_list)
 *
 * Usage: php scripts/check-meal-planner-api.php
 */

if (!function_exists('env')) {
    function env(string $key, $default = null) {
        return $key === 'APP_LANG' ? 'en' : $default;
    }
}
require_once __DIR__ . '/../api/lib/vocabulary.php';
require_once __DIR__ . '/../api/lib/recipe_ingredient_name.php';
require_once __DIR__ . '/../api/lib/mealie_index.php';
require_once __DIR__ . '/../api/lib/recipe_substitutions.php';
require_once __DIR__ . '/../api/lib/meal_planner_api.php';

if (!function_exists('recipeFetchPantryItems')) {
    function recipeFetchPantryItems(PDO $db): array {
        return $db->query(
            'SELECT i.id, i.product_id, p.name, p.unit, i.quantity, i.location, i.expiry_date
             FROM inventory i JOIN products p ON p.id = i.product_id
             WHERE i.quantity > 0 AND COALESCE(p.is_medical, 0) = 0'
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}

function assertSameMp($expected, $actual, string $msg): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n");
        exit(1);
    }
}

function assertTrueMp(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmpDir = sys_get_temp_dir() . '/evershelf_meal_planner_test_' . uniqid();
mkdir($tmpDir, 0775, true);
$idxPath = $tmpDir . '/mealie_index.db';
putenv('EVERSHELF_MEALIE_INDEX_PATH=' . $idxPath);

$appDb = new PDO('sqlite::memory:');
$appDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$appDb->exec("
    CREATE TABLE products (
        id INTEGER PRIMARY KEY,
        name TEXT,
        brand TEXT DEFAULT '',
        category TEXT DEFAULT '',
        unit TEXT DEFAULT 'g',
        is_medical INTEGER DEFAULT 0,
        updated_at TEXT DEFAULT ''
    );
    CREATE TABLE inventory (
        id INTEGER PRIMARY KEY,
        product_id INTEGER,
        quantity REAL,
        location TEXT DEFAULT 'dispensa',
        expiry_date TEXT DEFAULT '',
        updated_at TEXT DEFAULT ''
    );
    CREATE TABLE shopping_list (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT,
        raw_name TEXT DEFAULT '',
        specification TEXT DEFAULT '',
        sort_order INTEGER DEFAULT 0,
        added_at TEXT DEFAULT ''
    );
    CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT);
");

$appDb->exec("
    INSERT INTO products (id, name, category, unit) VALUES
        (1, 'Haday soy sauce', 'condimenti', 'ml'),
        (2, 'Red onion', 'verdura', 'pz'),
        (3, 'Baby carrots', 'verdura', 'conf'),
        (4, 'Large eggs', 'latticini', 'pz');
    INSERT INTO inventory (id, product_id, quantity, location, expiry_date) VALUES
        (1, 1, 1000, 'dispensa', '2027-06-01'),
        (2, 2, 2, 'dispensa', '2026-12-20'),
        (3, 3, 1, 'frigo', '2026-12-16'),
        (4, 4, 12, 'frigo', '2026-12-18');
    INSERT INTO shopping_list (name, specification) VALUES
        ('Cilantro', '1 bunch');
");

// 1. pantry_check tests
$emptyCheck = pantryCheckIngredients($appDb, []);
assertSameMp(false, $emptyCheck['success'], 'empty items returns error');

$check = pantryCheckIngredients($appDb, ['soy sauce', 'red onion', 'pork shoulder', 'salt'], 'Korean BBQ Pork');
assertSameMp(true, $check['success'], 'pantry_check succeeds');
assertSameMp(4, $check['summary']['total'], '4 items checked');
assertSameMp(2, $check['summary']['in_pantry'], '2 items in pantry (soy sauce, red onion)');
assertSameMp(1, $check['summary']['critical'], '1 critical missing (pork shoulder)');
assertSameMp('Haday soy sauce', $check['items'][0]['product_name'], 'soy sauce matched Haday soy sauce');
assertSameMp('missing', $check['items'][2]['status'], 'pork shoulder marked missing');

// 2. Seed Mealie sidecar for shopping_plan & meal_planner_context
$idx = mealieIndexDb();
$idx->exec("
    INSERT INTO meta (key, value) VALUES ('last_sync_at', '2026-12-14T15:00:00Z');
    INSERT INTO mealie_recipes (slug, mealie_id, title, description, servings, prep_minutes, total_minutes, image_token, categories_json, tags_json, steps_json, non_staple_count, mealie_updated_at) VALUES
        ('korean-bbq-pork', 'm1', 'Korean BBQ Pork', 'Savory pork', 4, 15, 45, '', '[\"Dinner\"]', '[\"Korean\"]', '[]', 4, '2026-12-14'),
        ('pork-stir-fry', 'm2', 'Pork Stir Fry', 'Quick stir fry', 2, 10, 25, '', '[\"Dinner\"]', '[\"Asian\"]', '[]', 3, '2026-12-14'),
        ('egg-omelette', 'm3', 'Simple Omelette', 'Fast eggs', 1, 5, 10, '', '[\"Breakfast\"]', '[\"Quick\"]', '[]', 1, '2026-12-14');
    INSERT INTO mealie_recipe_ingredients (recipe_slug, position, food_name, food_norm, qty, unit, raw_line, is_free_staple) VALUES
        ('korean-bbq-pork', 1, 'pork shoulder', 'pork shoulder', '1200', 'g', '1.2 kg pork shoulder', 0),
        ('korean-bbq-pork', 2, 'soy sauce', 'soy sauce', '6', 'tbsp', '6 tbsp soy sauce', 0),
        ('korean-bbq-pork', 3, 'onion', 'onion', '1', '', '1 onion', 0),
        ('korean-bbq-pork', 4, 'apple', 'apple', '1', '', '1 apple', 0),
        ('pork-stir-fry', 1, 'pork shoulder', 'pork shoulder', '500', 'g', '500 g pork shoulder', 0),
        ('pork-stir-fry', 2, 'soy sauce', 'soy sauce', '3', 'tbsp', '3 tbsp soy sauce', 0),
        ('pork-stir-fry', 3, 'broccoli', 'broccoli', '200', 'g', '200 g broccoli', 0),
        ('egg-omelette', 1, 'egg', 'egg', '2', '', '2 eggs', 0);
    INSERT INTO pantry_food_matches (food_norm, product_id, product_name, score, expiring_soon) VALUES
        ('soy sauce', 1, 'Haday soy sauce', 100, 0),
        ('onion', 2, 'Red onion', 95, 0),
        ('egg', 4, 'Large eggs', 95, 1);
    INSERT INTO mealie_recipe_scores (recipe_slug, matched_ing, missing_ing, alt_ing, expiring_hits) VALUES
        ('korean-bbq-pork', 2, 2, 0, 0),
        ('pork-stir-fry', 1, 2, 0, 0),
        ('egg-omelette', 1, 0, 0, 1);
    INSERT OR REPLACE INTO meta (key, value) VALUES ('pantry_fingerprint', '" . recipeCatalogPantryFingerprint($appDb, $idx) . "');
");

// 3. mealie_shopping_plan tests
$plan = mealieBuildShoppingPlan($appDb, ['korean-bbq-pork', 'pork-stir-fry', 'missing-slug']);
assertSameMp(true, $plan['success'], 'shopping plan succeeds');
assertSameMp(2, $plan['counts']['recipes'], '2 valid recipes resolved');
assertSameMp(['missing-slug'], $plan['not_found_slugs'], 'unknown slug reported');
assertSameMp(3, $plan['counts']['critical'], '3 unique critical missing items (pork shoulder, apple, broccoli)');
// pork shoulder is needed by 2 recipes so it must sort first
assertSameMp('pork shoulder', $plan['shopping_critical'][0]['food_name'], 'shared missing ingredient sorts first');
assertSameMp(2, $plan['shopping_critical'][0]['recipe_count'], 'pork shoulder deduplicated with recipe_count=2');
// soy sauce is in pantry and used by both recipes
assertSameMp(1, count($plan['in_pantry_shared']), 'soy sauce reported as shared pantry item');
assertSameMp('Haday soy sauce', $plan['in_pantry_shared'][0]['product_name'], 'shared pantry product matches');

// 4. meal_planner_context tests
$ctx = mealPlannerBuildContext($appDb, ['expiring_days' => 5, 'recipe_limit' => 5], '2026-12-14');
assertSameMp(true, $ctx['success'], 'meal_planner_context succeeds');
assertSameMp(4, $ctx['counts']['active_inventory'], 'active_inventory count');
assertSameMp(2, $ctx['counts']['expiring_soon'], '2 items expiring within 5 days (carrots, eggs)');
assertSameMp(1, $ctx['counts']['shopping_list'], '1 shopping list item');
assertSameMp(1, $ctx['counts']['cookable_recipes'], '1 cookable recipe (egg-omelette)');
assertSameMp('egg-omelette', $ctx['cookable_recipes'][0]['slug'], 'cookable recipe is egg-omelette');
assertSameMp('Cilantro', $ctx['shopping_list'][0]['name'], 'shopping list includes Cilantro');

@unlink($idxPath);
@rmdir($tmpDir);

echo "PASS: all pantry_check, mealie_shopping_plan, and meal_planner_context checks passed.\n";
