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

$db = new class('sqlite::memory:') extends PDO {
    public bool $moveBeforeRetry = false;

    public function exec(string $statement): int|false {
        if ($statement === 'BEGIN IMMEDIATE' && $this->moveBeforeRetry) {
            $this->moveBeforeRetry = false;
            // Simulate another writer committing a merge before our retry gets the lock.
            parent::exec('UPDATE inventory SET product_id = 2 WHERE id = 10');
            throw new PDOException('database is locked');
        }
        return parent::exec($statement);
    }
};
$db->exec('PRAGMA foreign_keys = ON');
initializeDB($db);
$db->exec("INSERT INTO products (id, name, unit, default_quantity) VALUES
    (1, 'A', 'conf', 100), (2, 'B', 'conf', 35);
    INSERT INTO inventory (id, product_id, quantity) VALUES (10, 1, 3)");

$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$update = static function (array $body, int $status) use ($db, $check): void {
    http_response_code(200);
    ob_start();
    updateInventoryFromInput($db, $body);
    $result = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    $check(http_response_code() === $status && $result['success'] === ($status === 200), json_encode($result));
    if ($status === 409) $check($result['error'] === 'inventory_owner_changed', 'wrong conflict');
};
$snapshot = static function () use ($db): array {
    return array_map(static fn($table) => $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC),
        ['inventory', 'products', 'transactions']);
};
$original = $snapshot();
$edit = ['id' => 10, 'unit' => 'conf', 'package_unit' => 'g', 'package_size' => 120];
foreach ([2, '2', '1x', null, true, [1]] as $invalid) {
    $update($edit + ['product_id' => $invalid, 'quantity' => 9, 'expiry_date' => '2031-01-01'], 409);
}
$update(['id' => 999, 'product_id' => 1], 404);
$check($snapshot() === $original, 'rejected edit changed stock, product or ledger');
$update($edit + ['product_id' => '1'], 200);
$update(['id' => 10, 'product_id' => 1, 'vacuum_sealed' => 1], 200);
$update(['id' => 10, 'quantity' => 3, 'vacuum_sealed' => 0], 200);
$before = $snapshot();
$check($before[1][0]['default_quantity'] == 120 && $before[1][1]['default_quantity'] == 35, 'package isolation');
$check($before[0][0]['vacuum_sealed'] == 0, 'legacy update');
$db->moveBeforeRetry = true;
$update($edit + ['product_id' => 1, 'quantity' => 8], 409);
$before[0][0]['product_id'] = 2;
$check($snapshot() === $before, 'retry wrote to a reassigned row');
echo "Inventory ownership checks passed.\n";
PHP
