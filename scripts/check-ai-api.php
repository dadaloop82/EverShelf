<?php
declare(strict_types=1);
/**
 * Unit & SQLite integration tests for AI-friendly EverShelf API upgrades:
 *   - api_manifest + inventoryFilterAndProject (q, category, expiring_within_days, compact)
 *   - mealie_catalog (ingredient, tags + tag_mode, exclude_tags, extra_ingredients, include_missing=all, limit)
 *   - mealie_recipe (extra_ingredients hypothetical overlay)
 *   - en.json recipe_intelligence substitutions (starch, garlic)
 *
 * Usage: php scripts/check-ai-api.php
 */

require_once __DIR__ . '/../api/lib/api_manifest.php';
require_once __DIR__ . '/../api/lib/recipe_ingredient_name.php';
require_once __DIR__ . '/../api/lib/mealie_index.php';
require_once __DIR__ . '/../api/lib/recipe_substitutions.php';
require_once __DIR__ . '/../api/lib/recipe_catalog.php';

function assertSameVal($expected, $actual, string $msg): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n");
        exit(1);
    }
}

function assertTrueVal(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// 1. API manifest check
$manifest = evershelfBuildApiManifest();
assertSameVal(true, $manifest['success'], 'manifest success');
assertTrueVal(isset($manifest['actions']['mealie_catalog']['params']['extra_ingredients']), 'manifest documents extra_ingredients');
assertTrueVal(isset($manifest['actions']['inventory_list']['params']['fields']), 'manifest documents inventory compact fields');

// 2. inventoryFilterAndProject checks
$sampleInv = [
    ['id' => 1, 'product_id' => 10, 'name' => 'Haday soy sauce', 'brand' => 'Haday', 'category' => 'condimenti', 'quantity' => 1900, 'unit' => 'ml', 'location' => 'dispensa', 'expiry_date' => '2026-12-20', 'opened_at' => null, 'extra_blob' => 'heavy'],
    ['id' => 2, 'product_id' => 11, 'name' => 'Large eggs', 'brand' => '', 'category' => 'latticini', 'quantity' => 12, 'unit' => 'pz', 'location' => 'frigo', 'expiry_date' => '2026-12-16', 'opened_at' => null, 'extra_blob' => 'heavy'],
    ['id' => 3, 'product_id' => 12, 'name' => 'Cornstarch', 'brand' => '', 'category' => 'cereali', 'quantity' => 500, 'unit' => 'g', 'location' => 'dispensa', 'expiry_date' => '2028-01-01', 'opened_at' => null, 'extra_blob' => 'heavy'],
];

// Default no-op preserves full rows
assertSameVal($sampleInv, inventoryFilterAndProject($sampleInv, [], '2026-12-14'), 'empty params return rows unchanged');

// Substring q + compact projection
$qRes = inventoryFilterAndProject($sampleInv, ['q' => 'soy', 'fields' => 'compact'], '2026-12-14');
assertSameVal(1, count($qRes), 'q=soy matches 1 row');
assertSameVal('Haday soy sauce', $qRes[0]['name'], 'q=soy returns soy sauce');
assertTrueVal(!array_key_exists('extra_blob', $qRes[0]), 'compact drops non-essential fields');

// Expiring within 3 days
$expRes = inventoryFilterAndProject($sampleInv, ['expiring_within_days' => '3'], '2026-12-14');
assertSameVal(1, count($expRes), 'expiring_within_days=3 matches eggs only');
assertSameVal('Large eggs', $expRes[0]['name'], 'expiring row is Large eggs');

// Category filter (case-insensitive)
$catRes = inventoryFilterAndProject($sampleInv, ['category' => 'CEREALI'], '2026-12-14');
assertSameVal(1, count($catRes), 'category filter matches cereali');

// 3. en.json recipe_intelligence additions
$enVocab = json_decode((string)file_get_contents(__DIR__ . '/../api/vocab/en.json'), true);
assertTrueVal(is_array($enVocab), 'en.json must be valid JSON');
$subs = $enVocab['recipe_intelligence']['substitutions'] ?? [];
assertTrueVal(isset($subs['starch']), 'en.json has starch substitutions');
assertSameVal('cornstarch', $subs['starch'][0]['alt'], 'starch -> cornstarch');
assertTrueVal(isset($subs['garlic']), 'en.json has garlic substitutions');

// 4. SQLite integration tests for recipeCatalogQuery + recipeCatalogGetDetail
$tmpDir = sys_get_temp_dir() . '/evershelf_ai_api_test_' . uniqid();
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
    CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT);
");
$appDb->exec("
    INSERT INTO products (id, name, unit) VALUES
        (1, 'Haday soy sauce', 'ml'),
        (2, 'Red onion', 'pz'),
        (3, 'Sugar, dark brown', 'g'),
        (4, 'Large eggs', 'pz');
    INSERT INTO inventory (id, product_id, quantity, location) VALUES
        (1, 1, 1000, 'dispensa'),
        (2, 2, 2, 'dispensa'),
        (3, 3, 500, 'dispensa'),
        (4, 4, 12, 'frigo');
");

$idx = mealieIndexDb();
$idx->exec("
    INSERT INTO meta (key, value) VALUES ('last_sync_at', '2026-12-14T15:00:00Z');
    INSERT INTO mealie_recipes (slug, mealie_id, title, description, servings, prep_minutes, total_minutes, image_token, categories_json, tags_json, steps_json, non_staple_count, mealie_updated_at) VALUES
        ('korean-bbq-pork', 'm1', 'Korean BBQ Pork', 'Savory grilled pork', 4, 15, 45, '', '[\"Dinner\"]', '[\"Korean\",\"High Protein\"]', '[]', 5, '2026-12-14'),
        ('bacon-eggs', 'm2', 'Bacon and Eggs', 'Morning plate', 2, 5, 15, '', '[\"Breakfast\"]', '[\"Breakfast\",\"High Protein\"]', '[]', 2, '2026-12-14'),
        ('sweet-sour-pork', 'm3', 'Sweet and Sour Pork', 'Crispy pork', 3, 15, 35, '', '[\"Dinner\"]', '[\"Chinese\"]', '[]', 4, '2026-12-14');
    INSERT INTO mealie_recipe_facets (recipe_slug, kind, name, name_norm) VALUES
        ('korean-bbq-pork', 'tag', 'Korean', 'korean'),
        ('korean-bbq-pork', 'tag', 'High Protein', 'high protein'),
        ('bacon-eggs', 'tag', 'Breakfast', 'breakfast'),
        ('bacon-eggs', 'tag', 'High Protein', 'high protein'),
        ('sweet-sour-pork', 'tag', 'Chinese', 'chinese');
    INSERT INTO mealie_recipe_ingredients (recipe_slug, position, food_name, food_norm, qty, unit, raw_line, is_free_staple) VALUES
        ('korean-bbq-pork', 1, 'pork shoulder', 'pork shoulder', '1200', 'g', '1.2 kg pork shoulder', 0),
        ('korean-bbq-pork', 2, 'soy sauce', 'soy sauce', '6', 'tbsp', '6 tbsp soy sauce', 0),
        ('korean-bbq-pork', 3, 'onion', 'onion', '1', '', '1 onion', 0),
        ('korean-bbq-pork', 4, 'dark brown sugar', 'dark brown sugar', '3', 'tbsp', '3 tbsp dark brown sugar', 0),
        ('korean-bbq-pork', 5, 'apple', 'apple', '1', '', '1 apple', 0),
        ('bacon-eggs', 1, 'egg', 'egg', '2', '', '2 eggs', 0),
        ('bacon-eggs', 2, 'bacon', 'bacon', '100', 'g', '100 g bacon', 0),
        ('sweet-sour-pork', 1, 'pork', 'pork', '400', 'g', '400 g pork', 0),
        ('sweet-sour-pork', 2, 'egg', 'egg', '1', '', '1 egg', 0),
        ('sweet-sour-pork', 3, 'soy sauce', 'soy sauce', '10', 'g', '10 g soy sauce', 0),
        ('sweet-sour-pork', 4, 'vinegar', 'vinegar', '10', 'ml', '10 ml vinegar', 0);
");
// Seed pantry_food_matches + scores directly so tests don't depend on external matcher globals
$idx->exec("
    INSERT INTO pantry_food_matches (food_norm, product_id, product_name, score, expiring_soon) VALUES
        ('soy sauce', 1, 'Haday soy sauce', 100, 0),
        ('onion', 2, 'Red onion', 95, 0),
        ('dark brown sugar', 3, 'Sugar, dark brown', 100, 0),
        ('egg', 4, 'Large eggs', 95, 0);
    INSERT INTO mealie_recipe_scores (recipe_slug, matched_ing, missing_ing, alt_ing, expiring_hits) VALUES
        ('korean-bbq-pork', 3, 2, 0, 0),
        ('bacon-eggs', 1, 1, 0, 0),
        ('sweet-sour-pork', 2, 2, 0, 0);
    INSERT OR REPLACE INTO meta (key, value) VALUES ('pantry_fingerprint', '" . recipeCatalogPantryFingerprint($appDb, $idx) . "');
");

// 4a. Strict ingredient filter
$ingOnly = recipeCatalogQuery($appDb, ['ingredient' => 'pork', 'include_facets' => '0']);
assertSameVal(2, $ingOnly['total'], 'ingredient=pork returns only the 2 pork recipes');

// 4b. exclude_tags
$noBreakfast = recipeCatalogQuery($appDb, ['exclude_tags' => 'Breakfast', 'include_facets' => '0']);
assertSameVal(2, $noBreakfast['total'], 'exclude_tags=Breakfast drops bacon-eggs');

// 4c. tag_mode=any
$anyAsian = recipeCatalogQuery($appDb, ['tags' => 'Korean,Chinese', 'tag_mode' => 'any', 'include_facets' => '0']);
assertSameVal(2, $anyAsian['total'], 'tags=Korean,Chinese&tag_mode=any returns both');
$allAsian = recipeCatalogQuery($appDb, ['tags' => 'Korean,Chinese', 'tag_mode' => 'all', 'include_facets' => '0']);
assertSameVal(0, $allAsian['total'], 'tags=Korean,Chinese&tag_mode=all returns 0');

// 4d. extra_ingredients hypothetical overlay in mealie_catalog
$withPork = recipeCatalogQuery($appDb, [
    'ingredient' => 'pork',
    'extra_ingredients' => 'pork shoulder,apple',
    'include_facets' => '0',
    'include_missing' => 'all',
]);
assertSameVal(1, $withPork['counts']['cookable'], 'korean-bbq-pork becomes cookable with extra_ingredients');
assertSameVal('korean-bbq-pork', $withPork['recipes'][0]['slug'], 'cookable recipe sorts first');
assertSameVal(0, $withPork['recipes'][0]['missing_count'], 'missing_count drops to 0');
assertSameVal([], $withPork['recipes'][0]['missing_preview'], 'missing_preview is empty when all covered');

// 4e. extra_ingredients hypothetical overlay in mealie_recipe detail
$detail = recipeCatalogGetDetail($appDb, 'korean-bbq-pork', ['extra_ingredients' => 'pork shoulder']);
assertSameVal(true, $detail['success'], 'mealie_recipe succeeds');
$porkLine = $detail['recipe']['ingredients'][0];
assertSameVal('extra_ingredient', $porkLine['status'], 'pork shoulder marked as extra_ingredient');
assertSameVal(true, $porkLine['in_pantry'], 'pork shoulder treated as available');
assertSameVal(1, $detail['recipe']['summary']['extra_ingredient'], 'summary counts extra_ingredient');

// 4f. limit alias for per_page
$limited = recipeCatalogQuery($appDb, ['limit' => '1', 'include_facets' => '0']);
assertSameVal(1, count($limited['recipes']), 'limit=1 respected as alias for per_page');

@unlink($idxPath);
@rmdir($tmpDir);

echo "PASS: all AI-friendly API manifest, inventory filter, Mealie catalog, and substitution checks passed.\n";
