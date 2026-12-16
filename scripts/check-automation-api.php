<?php
declare(strict_types=1);
/**
 * Unit & SQLite integration tests for write-side batch, events_since, and
 * household recipe_substitutions APIs.
 *
 * Usage: php scripts/check-automation-api.php
 */

if (!function_exists('env')) {
    function env(string $key, $default = null) {
        return $key === 'APP_LANG' ? 'en' : $default;
    }
}
require_once __DIR__ . '/../api/lib/vocabulary.php';
require_once __DIR__ . '/../api/lib/automation_api.php';

function assertSameAuto($expected, $actual, string $msg): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n");
        exit(1);
    }
}

function assertTrueAuto(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmpDir = sys_get_temp_dir() . '/evershelf_auto_api_test_' . uniqid();
mkdir($tmpDir, 0775, true);
$customSubsPath = $tmpDir . '/custom_substitutions.json';
putenv('EVERSHELF_CUSTOM_SUBSTITUTIONS_PATH=' . $customSubsPath);

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("
    CREATE TABLE products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        category TEXT DEFAULT 'altro',
        unit TEXT DEFAULT 'pz',
        default_quantity REAL DEFAULT 1,
        is_medical INTEGER DEFAULT 0
    );
    CREATE TABLE inventory (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        location TEXT NOT NULL DEFAULT 'dispensa',
        quantity REAL NOT NULL DEFAULT 1,
        expiry_date DATE,
        opened_at DATETIME DEFAULT NULL,
        added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        quantity REAL NOT NULL,
        location TEXT NOT NULL DEFAULT 'dispensa',
        notes TEXT DEFAULT '',
        undone INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE shopping_list (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        raw_name TEXT DEFAULT '',
        specification TEXT DEFAULT '',
        sort_order INTEGER DEFAULT 0,
        added_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE UNIQUE INDEX idx_shopping_list_name ON shopping_list(LOWER(name));
");

$db->exec("
    INSERT INTO products (id, name, category, unit) VALUES
        (1, 'Haday soy sauce', 'condimenti', 'ml'),
        (2, 'Baby carrots', 'verdura', 'g');
    INSERT INTO inventory (id, product_id, location, quantity, expiry_date, opened_at) VALUES
        (10, 1, 'dispensa', 1000, '2027-06-01', NULL),
        (11, 2, 'frigo', 200, '2026-12-16', '2026-12-12'),
        (12, 2, 'frigo', 500, '2026-12-25', NULL);
    INSERT INTO shopping_list (name, raw_name, specification) VALUES
        ('Cilantro', 'Cilantro', '1 bunch');
");

// 1. inventoryBatchUse: FEFO by product_id + clamp on over-deduction + invalid skip
$useRes = inventoryBatchUse($db, [
    ['inventory_id' => 10, 'quantity' => 90],
    ['product_id' => 2, 'quantity' => 300], // FEFO picks opened row #11 (200 g) and clamps at 200
    ['inventory_id' => 999, 'quantity' => 1],
], 'Cooked Korean BBQ Pork');
assertSameAuto(true, $useRes['success'], 'inventoryBatchUse succeeds');
assertSameAuto(1, $useRes['counts']['updated'], '1 updated');
assertSameAuto(1, $useRes['counts']['depleted'], '1 depleted');
assertSameAuto(1, $useRes['counts']['skipped'], '1 not_found skipped');
assertSameAuto(910.0, $useRes['results'][0]['remaining'], 'soy sauce remaining 910 ml');
assertSameAuto(11, $useRes['results'][1]['inventory_id'], 'FEFO picked opened carrots row #11');
assertSameAuto(200.0, $useRes['results'][1]['deducted'], 'over-deduction clamped to available 200');
assertSameAuto(0.0, $useRes['results'][1]['remaining'], 'clamped row remaining 0');

// 2. inventoryBatchAdd: merge existing slot + create new product
$addRes = inventoryBatchAdd($db, [
    ['product_id' => 1, 'quantity' => 500, 'location' => 'dispensa', 'expiry_date' => '2027-06-01'],
    ['name' => 'Pork shoulder', 'quantity' => 1227, 'unit' => 'g', 'category' => 'carne', 'location' => 'frigo', 'expiry_date' => '2026-12-17', 'create_if_missing' => true],
    ['name' => 'Unknown item', 'quantity' => 1],
], 'Grocery haul');
assertSameAuto(true, $addRes['success'], 'inventoryBatchAdd succeeds');
assertSameAuto(1, $addRes['counts']['merged'], '1 merged into existing soy sauce slot');
assertSameAuto(1, $addRes['counts']['added'], '1 added as new product');
assertSameAuto(1, $addRes['counts']['skipped'], '1 skipped without create_if_missing');
assertSameAuto(1410.0, $addRes['results'][0]['quantity'], 'soy sauce merged 910 + 500 = 1410');
assertSameAuto('Pork shoulder', $addRes['results'][1]['name'], 'new product created');

// 3. shoppingBatchAdd: deduplicates against existing + within same batch
$shopRes = shoppingBatchAdd($db, [
    ['name' => 'cilantro', 'specification' => '1 bunch'],
    ['name' => 'Asian pear', 'specification' => '1'],
    ['name' => 'Asian pear', 'specification' => '2'],
    'Green onions',
]);
assertSameAuto(true, $shopRes['success'], 'shoppingBatchAdd succeeds');
assertSameAuto(2, $shopRes['added_count'], '2 net-new shopping items added');
assertSameAuto(2, $shopRes['skipped_count'], '2 duplicate items skipped');

// 4. eventsSince: returns recent transactions, inventory changes, and expiring_soon
$evRes = evershelfEventsSince($db, '2020-01-01T00:00:00Z', 5, 50, '2026-12-14');
assertSameAuto(true, $evRes['success'], 'eventsSince succeeds');
assertSameAuto(4, $evRes['counts']['transactions'], '4 transactions recorded (2 out + 2 in)');
assertTrueAuto($evRes['counts']['inventory_changed'] >= 3, 'inventory_changed populated');
assertSameAuto(1, $evRes['counts']['expiring_soon'], 'Pork shoulder expiring 2026-12-17 is in 5-day window');
assertSameAuto('Pork shoulder', $evRes['expiring_soon'][0]['name'], 'expiring_soon item is Pork shoulder');

// 5. recipeSubstitutionsApi: POST save, GET read, POST remove
$subSave = recipeSubstitutionsApi('POST', [
    'ingredient' => 'Asian Pear',
    'alternatives' => [
        ['alt' => 'pineapple', 'ratio' => '1:1', 'note' => 'marinate <= 45 min'],
    ],
]);
assertSameAuto(true, $subSave['success'], 'custom substitution saved');
assertSameAuto('asian pear', $subSave['ingredient'], 'ingredient normalized lowercase');

$subGet = recipeSubstitutionsApi('GET');
assertSameAuto(true, $subGet['success'], 'GET substitutions succeeds');
assertTrueAuto(isset($subGet['custom']['asian pear']), 'custom override persisted');
assertSameAuto('pineapple', $subGet['substitutions']['asian pear'][0]['alt'], 'merged rules include custom override');

$subDel = recipeSubstitutionsApi('POST', ['ingredient' => 'asian pear', 'remove' => true]);
assertSameAuto(true, $subDel['success'], 'custom substitution removed');
assertTrueAuto(!isset($subDel['custom']['asian pear']), 'asian pear removed from custom map');

@unlink($customSubsPath);
@rmdir($tmpDir);

echo "PASS: all batch write, shopping_batch_add, events_since, and recipe_substitutions checks passed.\n";
