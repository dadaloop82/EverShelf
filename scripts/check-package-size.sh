#!/usr/bin/env bash
# Exercise the real add handler in a disposable install. No household DB or settings.
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cp -R "$root/api" "$work/api"
cd "$work"
mkdir data
export EVERSHELF_ENV_FILE="$PWD/.env"
printf 'APP_LANG=en\nSHOPPING_MODE=internal\nPRODUCT_KIND_PREFIX=false\n' > "$EVERSHELF_ENV_FILE"
php <<'PHP'
<?php
define('CRON_MODE', true);
require 'api/index.php';
$db = getDB();
$cases = 0;
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
// stock unit, stored size, count, explicit pack, expected stock or error key
$casesToRun = [
    ['g', 1, 4, [425, 'g'], 1700],
    ['g', 1, 24, [425, 'g'], 10200], // formerly succeeded with just 24 g
    ['g', 250, 2, ['500', 'g'], 1000],
    ['g', 100, 3, [1, 'kg'], 3000],
    ['ml', 1, 6, [330, 'ml'], 1980],
    ['ml', 100, 2, [1.5, 'l'], 3000],
    ['kg', 1, 2, [250, 'g'], 0.5],
    ['g', 425, 4, [], 1700],
    ['g', 425, 4, [null, null], 1700],
    ['conf', 100, 3, [425, 'g'], 3],
    ['g', 1, 0.5, [40, 'g'], 20],
    ['g', 425, 1, [19, 'g'], 19],            // a spice under 20 g is real stock
    ['g', 425, 0.5, [1, 'g'], 'error.quantity_below_min'],   // 0.5 g is under the 1 g floor
    ['g', 425, 1, [425, 'ml'], 'error.unit_mismatch'],
    ['ml', 330, 1, [500, 'g'], 'error.unit_mismatch'],
    ['g', 425, 1, [1, 'unknown'], 'error.invalid_package'],
    ['g', 425, 1, [425, null], 'error.invalid_package'],
    ['g', 425, 1, [null, 'g'], 'error.invalid_package'],
    ['g', 425, 1, [0, 'g'], 'error.invalid_package'],
    ['g', 425, 1, [-5, 'g'], 'error.invalid_package'],
    ['g', 425, 1, ['425g', 'g'], 'error.invalid_package'],
    ['g', 425, 1, ['1e400', 'g'], 'error.invalid_package'],
    ['g', 425, 4, ['1e308', 'g'], 'error.invalid_package'],
    ['g', 425, 1, [1, ['g']], 'error.invalid_package'],
    ['g', 425, 19, [], 19, 'g'],             // a 19 g spice jar is accepted
    ['g', 425, 0.5, [], 'error.quantity_below_min', 'g'],
    ['g', 1, 1700, [null, null], 1700, 'g'],
];
$add = static function (array $body) use ($db): array {
    http_response_code(200);
    ob_start();
    addToInventoryFromInput($db, $body);
    return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
};
foreach ($casesToRun as $case) {
    [$stock, $stored, $qty, $pack, $expected] = $case;
    $unit = $case[5] ?? 'conf';
    $cases++;
    $db->exec('DELETE FROM transactions; DELETE FROM inventory; DELETE FROM products');
    $db->prepare("INSERT INTO products (id,name,unit,default_quantity) VALUES (1,'Fixture',?,?)")
       ->execute([$stock, $stored]);
    $read = static fn() => $db->query('SELECT * FROM products WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $before = $read();
    $body = ['product_id' => 1, 'quantity' => $qty, 'unit' => $unit, 'expiry_date' => '2099-12-31'];
    if ($pack) [$body['package_size'], $body['package_unit']] = $pack;
    $result = $add($body);
    $label = "Case $cases: " . json_encode($body) . " returned " . json_encode($result);
    $rows = $db->query('SELECT quantity FROM inventory')->fetchAll(PDO::FETCH_COLUMN);
    $ledger = $db->query('SELECT quantity FROM transactions')->fetchAll(PDO::FETCH_COLUMN);
    if (is_string($expected)) {
        $check(http_response_code() === ($expected === 'error.unit_mismatch' ? 409 : 400), $label);
        $check(($result['error_key'] ?? '') === $expected, $label);
        $check(!$rows && !$ledger && $before === $read(), $label);
    } else {
        $check(http_response_code() === 200 && $result['success'] && $result['unit'] === $stock, $label);
        $check($result['total_qty'] == $expected && $rows == [$expected] && $ledger == [$expected], $label);
        $check($read()['default_quantity'] == ($pack[0] ?? $stored), $label);
    }
}
// The last fixture already holds 1700 g. Add two different packages, then
// replay the first request after the second has changed the default size.
$purchase = ['product_id' => 1, 'unit' => 'conf', 'quantity' => 2,
    'package_unit' => 'g', 'expiry_date' => '2099-12-31', 'confirm_existing_stock' => 1];
$first = $purchase + ['package_size' => 425, 'client_op_id' => 'purchase-one'];
$second = $purchase + ['package_size' => 500, 'client_op_id' => 'purchase-two'];
$check($add($first)['total_qty'] == 2550, 'wrong stock after first purchase');
$check($add($second)['total_qty'] == 3550, 'wrong stock after changing size');
$check($add($first)['success'], 'replay did not acknowledge the original add');
$check($read()['default_quantity'] == 500, 'replay changed the saved size');
$check($db->query('SELECT SUM(quantity) FROM inventory')->fetchColumn() == 3550, 'duplicate stock');
$check($db->query('SELECT quantity FROM transactions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
    == [1700, 850, 1000], 'duplicate or incorrect ledger');
echo "Passed $cases inventory add cases plus two purchases and a replay.\n";
PHP
