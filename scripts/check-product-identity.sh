#!/usr/bin/env bash
# The bootstrap can load settings from SQLite. Keep even those incidental reads
# and migrations in a disposable checkout with no household data or credentials.
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cp -R "$root/api" "$work/api"
cd "$work"
mkdir data
export EVERSHELF_ENV_FILE="$PWD/.env"
printf 'APP_LANG=en\nPRODUCT_KIND_PREFIX=false\n' > "$EVERSHELF_ENV_FILE"
php <<'PHP'
<?php
define('CRON_MODE', true);
require_once __DIR__ . '/api/index.php';

$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys = ON');
initializeDB($db);
$save = static function (array $input, int $status = 200) use ($db, $check): array {
    http_response_code(200);
    ob_start();
    saveProductFromInput($db, $input + [
        'name' => 'Marinade', 'name_user_set' => 1, 'brand' => 'Demo',
        'unit' => 'conf', 'package_unit' => 'g', 'category' => 'condimenti',
    ]);
    $result = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    $check(http_response_code() === $status && $result['success'] === ($status === 200), json_encode($result));
    return $result;
};

$can = ['barcode' => '1234567890128', 'default_quantity' => 100];
$packet = ['barcode' => '1234567890135', 'default_quantity' => 35];
$a = $save($can)['id'];
$b = $save($packet)['id'];
$check($a !== $b, 'same-name packages collapsed on create');
foreach ([$a, $b] as $id) {
    $db->prepare('INSERT INTO inventory (product_id) VALUES (?)')->execute([$id]);
    $db->prepare("INSERT INTO transactions(product_id,type,quantity) VALUES (?,'in',1)")->execute([$id]);
}
$check($save(['id' => $a, 'default_quantity' => 120] + $can)['id'] === $a, 'edit redirected');
$check($save(['id' => $b, 'default_quantity' => 40] + $packet)['id'] === $b, 'reverse edit redirected');
$check($save(['id' => $b] + $can, 409)['error'] === 'barcode_already_used', 'claimed another code');
$check($db->query('SELECT default_quantity FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) == [120,40],
    'package sizes crossed');
$stale = loadProductRow($db, $a);
try {
    executeProductUpdate($db, $stale, $a, null);
    throw new RuntimeException('stale barcode snapshot accepted');
} catch (ProductIdentityChanged $e) {
    $check(loadProductRow($db, $a) === $stale, 'stale update changed product');
}
$check($save(['id' => $a, 'name' => 'New label', 'default_quantity' => 120])['id'] === $a, 'rename redirected');
$check(loadProductRow($db, $a)['barcode'] === $can['barcode'], 'omitted barcode was cleared');
$check($save(['id' => $a] + $can)['id'] === $a, 'rename back redirected');
$check($save($packet)['id'] === $b, 'rescan created a duplicate');
$import = inventoryImportUpsertProduct($db, ['name' => 'Marinade', 'brand' => 'Other', 'barcode' => '1234567890142']);
$check(!in_array($import['id'], [$a,$b], true), 'import reused a different code');
$check(findDuplicateProductId($db, 'Marinade', 'Demo', 'opaque-42') === null, 'opaque code ignored');
foreach (['inventory','transactions'] as $table) {
    $check($db->query("SELECT product_id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) === [$a,$b],
        "reassigned $table");
}

foreach ([['012345678905','0012345678905','00012345678905'], ['12345670','0000012345670']] as $forms) {
    foreach ($forms as $form) {
        $check(!array_diff($forms, productBarcodeForms($form)), 'asymmetric padding');
    }
}
$check(!in_array('1234567890128', productBarcodeForms('11234567890128'), true), 'lost packaging indicator');
$check(productBarcodeForms('X-12345670') === ['X-12345670'], 'opaque code normalized');
$alias = $save(['barcode' => '012345678905', 'name' => 'Test pack']);
$check($save(['barcode' => '0012345678905', 'name' => 'Test pack'])['id'] === $alias['id'], 'alias duplicated');
$check(loadProductRow($db, $alias['id'])['barcode'] === '012345678905', 'stored spelling changed');

$db->exec("INSERT INTO products(name) VALUES ('Marinade')");
$seed = (int)$db->lastInsertId();
$check(!consolidateDuplicateProducts($db, $seed)['merged'], 'uncoded seed joined different packages');
$db->exec("INSERT INTO products(name,brand,name_user_set) VALUES
    ('Fixture','A',1), ('Fixture','B',1), ('Fixture','C',1)");
$last = (int)$db->lastInsertId();
$check(findDuplicateProductId($db, 'Fixture', 'D', null) !== null, 'lost uncoded cross-brand matching');
$db->exec("CREATE TRIGGER fail_last BEFORE DELETE ON products
    WHEN (SELECT count(*) FROM products WHERE name='Fixture')=2
    BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
$db->beginTransaction();
try {
    consolidateDuplicateProducts($db, $last);
    throw new RuntimeException('expected a failed move');
} catch (PDOException $e) {
    $check(str_contains($e->getMessage(), 'fixture failure'), $e->getMessage());
}
$check($db->inTransaction() && $db->query("SELECT count(*) FROM products WHERE name='Fixture'")->fetchColumn() == 3,
    'partial group committed or outer transaction lost');
$db->exec('DROP TRIGGER fail_last');
$check(count(consolidateDuplicateProducts($db, $last)['merged_ids']) === 2, 'uncoded consolidation failed');
$db->rollBack();
$db->exec("INSERT INTO products(name, barcode, name_user_set) VALUES
    ('Heavy','A-1',1), ('Heavy',NULL,1)");
$heavy = (int)$db->lastInsertId();
$db->prepare('INSERT INTO inventory (product_id,quantity) VALUES (?,5000)')->execute([$heavy]);
$check(!consolidateDuplicateProducts($db, $heavy)['merged'], 'uncoded stock erased the only barcode');
echo "Product identity checks passed.\n";
PHP

# The standalone maintenance command bypasses the web router.
mkdir scripts
cp "$root/scripts/consolidate-duplicate-products.php" scripts/
php <<'PHP'
<?php
define('CRON_MODE', true);
require 'api/bootstrap.php';
getDB()->exec("INSERT INTO products(name, barcode) VALUES
    ('Same','1234567890128'), ('Same','1234567890135'), ('Same',NULL),
    ('Uncoded',NULL), ('Uncoded',NULL)");
PHP
php scripts/consolidate-duplicate-products.php --no-backup
php <<'PHP'
<?php
define('CRON_MODE', true);
require 'api/bootstrap.php';
$db = getDB();
if ((int)$db->query("SELECT COUNT(*) FROM products WHERE name='Same'")->fetchColumn() !== 3
    || (int)$db->query("SELECT COUNT(*) FROM products WHERE name='Uncoded'")->fetchColumn() !== 1) {
    throw new RuntimeException('Maintenance consolidation disagrees with API');
}
echo "Maintenance checks passed.\n";
PHP
