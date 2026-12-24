<?php
declare(strict_types=1);
/**
 * Unit & SQLite integration tests for Public REST API v1 (Issue #106).
 *
 * Usage: php scripts/check-rest-v1.php
 */

require_once __DIR__ . '/../api/lib/rest_v1.php';

function assertSameV1($expected, $actual, string $msg): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n");
        exit(1);
    }
}

function assertTrueV1(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// 1. Bearer auth checks + localized error messages across all 6 locales
$noKey = restV1CheckAuth('', 'Bearer secret', 'en');
assertSameV1(false, $noKey['ok'], 'empty API_KEY rejects');
assertSameV1(503, $noKey['status'], 'empty API_KEY returns 503');

$badAuth = restV1CheckAuth('super-secret-key', 'Bearer wrong', 'it');
assertSameV1(false, $badAuth['ok'], 'wrong Bearer key rejects');
assertSameV1(401, $badAuth['status'], 'wrong Bearer key returns 401');
assertTrueV1(str_contains($badAuth['body']['message'], 'Bearer'), 'Italian 401 message translated');

$missingAuth = restV1CheckAuth('super-secret-key', '', 'de');
assertSameV1(401, $missingAuth['status'], 'missing header returns 401');
assertTrueV1(str_contains($missingAuth['body']['message'], 'Schlüssel'), 'German 401 message translated');

$okAuth = restV1CheckAuth('super-secret-key', 'Bearer super-secret-key', 'en');
assertSameV1(true, $okAuth['ok'], 'valid Bearer key succeeds');

// Locale resolution check
assertSameV1('fr', restV1ResolveLang(['lang' => 'fr'], 'de-DE', 'en'), 'query lang wins');
assertSameV1('es', restV1ResolveLang([], 'es-MX,en;q=0.8', 'en'), 'Accept-Language resolves');
assertSameV1('zh', restV1ResolveLang([], '', 'zh'), 'default APP_LANG resolves');

// Verify all 6 locales resolve every rest.* key cleanly (no fallback to raw key)
foreach (['en', 'it', 'de', 'es', 'fr', 'zh', 'pt'] as $lc) {
    foreach (['unauthorized', 'api_key_not_configured', 'not_found', 'method_not_allowed', 'invalid_payload', 'missing_fields', 'product_not_found', 'item_not_found', 'no_changes'] as $k) {
        $tr = evershelfTr('rest.' . $k, $lc);
        assertTrueV1($tr !== 'rest.' . $k && $tr !== '', "locale {$lc} has rest.{$k}");
    }
}

// 2. SQLite integration tests for all /api/v1 endpoints
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("
    CREATE TABLE products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        brand TEXT DEFAULT '',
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
        vacuum_sealed INTEGER DEFAULT 0,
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
    INSERT INTO products (id, name, brand, category, unit) VALUES
        (1, 'Haday soy sauce', 'Haday', 'condimenti', 'ml'),
        (2, 'Large eggs', '', 'latticini', 'pz');
    INSERT INTO inventory (id, product_id, location, quantity, expiry_date) VALUES
        (10, 1, 'dispensa', 1000, '2027-06-01'),
        (11, 2, 'frigo', 12, '2026-12-18');
    INSERT INTO shopping_list (name, raw_name, specification) VALUES
        ('Cilantro', 'Cilantro', '1 bunch');
");

// GET /api/v1
$root = restV1Dispatch($db, 'GET', '', [], [], 'en', '2026-12-14');
assertSameV1(200, $root['status'], 'GET /api/v1 returns 200');
assertSameV1('v1', $root['body']['version'], 'version is v1');

// GET /api/v1/inventory
$invAll = restV1Dispatch($db, 'GET', 'inventory', [], [], 'en', '2026-12-14');
assertSameV1(200, $invAll['status'], 'GET /api/v1/inventory returns 200');
assertSameV1(2, $invAll['body']['count'], '2 active items');

$invExp = restV1Dispatch($db, 'GET', 'inventory', ['expiring_within_days' => '5', 'fields' => 'compact'], [], 'en', '2026-12-14');
assertSameV1(1, $invExp['body']['count'], '1 item expiring within 5d');
assertSameV1('Large eggs', $invExp['body']['items'][0]['name'], 'expiring item is Large eggs');
assertTrueV1(!array_key_exists('added_at', $invExp['body']['items'][0]), 'compact omits added_at');

// POST /api/v1/inventory (create new product + slot)
$created = restV1Dispatch($db, 'POST', 'inventory', [], [
    'name'        => 'Pork shoulder',
    'quantity'    => 1227,
    'unit'        => 'g',
    'category'    => 'carne',
    'location'    => 'frigo',
    'expiry_date' => '2026-12-17',
], 'en', '2026-12-14');
assertSameV1(201, $created['status'], 'POST /api/v1/inventory returns 201');
assertSameV1(false, $created['body']['merged'], 'new slot created');
assertSameV1(1227.0, $created['body']['item']['quantity'], 'quantity 1227');
$newInvId = $created['body']['item']['id'];

// PATCH /api/v1/inventory/{id}
$patched = restV1Dispatch($db, 'PATCH', "inventory/{$newInvId}", [], [
    'quantity' => 600,
    'location' => 'freezer',
    'notes'    => 'Used half for Korean BBQ',
], 'en', '2026-12-14');
assertSameV1(200, $patched['status'], 'PATCH /api/v1/inventory/{id} returns 200');
assertSameV1(600.0, $patched['body']['item']['quantity'], 'quantity updated to 600');
assertSameV1('freezer', $patched['body']['item']['location'], 'location updated to freezer');

$patch404 = restV1Dispatch($db, 'PATCH', 'inventory/99999', [], ['quantity' => 1], 'en', '2026-12-14');
assertSameV1(404, $patch404['status'], 'PATCH unknown id returns 404');

$patch400 = restV1Dispatch($db, 'PATCH', "inventory/{$newInvId}", [], [], 'en', '2026-12-14');
assertSameV1(400, $patch400['status'], 'PATCH empty body returns 400');

// GET & POST /api/v1/shopping
$shopGet = restV1Dispatch($db, 'GET', 'shopping', [], [], 'en', '2026-12-14');
assertSameV1(200, $shopGet['status'], 'GET /api/v1/shopping returns 200');
assertSameV1(1, $shopGet['body']['count'], '1 shopping item initially');

$shopPost = restV1Dispatch($db, 'POST', 'shopping', [], ['name' => 'Asian pear', 'specification' => '2'], 'en', '2026-12-14');
assertSameV1(201, $shopPost['status'], 'POST /api/v1/shopping creates item');
assertSameV1(true, $shopPost['body']['created'], 'created=true');

$shopDup = restV1Dispatch($db, 'POST', 'shopping', [], ['name' => 'asian pear'], 'en', '2026-12-14');
assertSameV1(200, $shopDup['status'], 'duplicate shopping item returns 200');
assertSameV1(false, $shopDup['body']['created'], 'created=false on duplicate');

// GET /api/v1/stats
$stats = restV1Dispatch($db, 'GET', 'stats', [], [], 'en', '2026-12-14');
assertSameV1(200, $stats['status'], 'GET /api/v1/stats returns 200');
assertSameV1(3, $stats['body']['active_inventory'], '3 active inventory items');
assertSameV1(2, $stats['body']['expiring_within_7d'], '2 items expiring within 7d');
assertSameV1(2, $stats['body']['shopping_count'], '2 shopping items');
assertSameV1(1, $stats['body']['transactions_30d']['in'], '1 in transaction');
assertSameV1(1, $stats['body']['transactions_30d']['out'], '1 out transaction from PATCH');

// 404 & 405
assertSameV1(404, restV1Dispatch($db, 'GET', 'nope', [], [], 'en')['status'], 'unknown route returns 404');
assertSameV1(405, restV1Dispatch($db, 'DELETE', 'stats', [], [], 'en')['status'], 'unsupported method returns 405');

echo "PASS: all Public REST API v1 auth, i18n, inventory, shopping, and stats checks passed.\n";
