<?php
/**
 * check-audit-lot.php — guard test for the stocktake «one lot, one row» report.
 *
 *   php scripts/check-audit-lot.php
 *
 * Reported: two lots of the same article on the shelf, «Finito» on one emptied BOTH.
 * The stocktake now sends `inventory_id` with `inventory_use + use_all`; the server
 * honours that pin and leaves the sibling rows alone.
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-audit-lot-' . getmypid();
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
initializeDB($db);
$db->exec("INSERT INTO products (id, name, brand, category, unit, default_quantity) VALUES (1, 'Limone', '', 'frutta', 'pz', 1)");
$db->exec("INSERT INTO inventory (id, product_id, location, quantity, expiry_date) VALUES
    (10, 1, 'dispensa', 3, '2026-12-20'),
    (11, 1, 'dispensa', 2, '2026-12-27')");

$use = static function (int $rowId, string $notes = '') use ($db): array {
    ob_start();
    useFromInventoryCore($db, 1, 0.0, true, 'dispensa', $notes, false, $rowId);
    return json_decode((string)ob_get_clean(), true) ?: [];
};
$res = $use(10);
$check(!empty($res['success']), 'pinned finish succeeds');
$check((int)$db->query('SELECT COUNT(*) FROM inventory WHERE id = 10')->fetchColumn() === 0,
    'the answered lot is emptied');
$check(abs((float)$db->query('SELECT quantity FROM inventory WHERE id = 11')->fetchColumn() - 2.0) < 0.001,
    'the sibling lot keeps its stock');
$check((int)$db->query("SELECT COUNT(*) FROM transactions WHERE product_id = 1 AND type = 'out'")->fetchColumn() === 1,
    'one ledger row is written');

$audit = (string)file_get_contents($root . '/assets/js/audit.js');
$check(str_contains($audit, 'inventory_id: Number(it.id) || 0'), 'the stocktake queue row carries the lot id');
$check(str_contains($audit, 'body.inventory_id = Number(row.inventory_id)'), 'both use and waste send the pin');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} audit lot check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} audit lot checks passed.\n";
