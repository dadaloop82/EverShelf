<?php
/**
 * check-product-movements.php — guard test for the per-article movements panel (#283 follow-up).
 *
 *   php scripts/check-product-movements.php
 *
 * Locks: the product-filtered ledger read, the range selection ("da qui in poi": active,
 * non-bring rows with id >= chosen, newest first) and the undo application in newest-first
 * order so the stock walks back to the state before the chosen movement.
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-movements-' . getmypid();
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
        unit TEXT DEFAULT 'g', default_quantity REAL DEFAULT 1, package_unit TEXT DEFAULT ''
    );
    CREATE TABLE inventory (
        id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL,
        location TEXT NOT NULL DEFAULT 'dispensa', quantity REAL NOT NULL DEFAULT 0,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL, type TEXT NOT NULL,
        quantity REAL NOT NULL, location TEXT NOT NULL DEFAULT 'dispensa',
        notes TEXT DEFAULT '', undone INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
");
$db->exec("INSERT INTO products (id, name) VALUES (1, 'Pasta'), (2, 'Riso')");
$db->exec("INSERT INTO inventory (id, product_id, location, quantity) VALUES (1, 1, 'dispensa', 160), (2, 2, 'dispensa', 500)");
$db->exec("
    INSERT INTO transactions (id, product_id, type, quantity, location, notes, created_at) VALUES
      (1, 1, 'in',  50, 'dispensa', 'spesa', datetime('now','-3 hours')),
      (2, 1, 'out', 20, 'dispensa', 'uso', datetime('now','-2 hours')),
      (3, 1, 'in',  30, 'dispensa', 'spesa', datetime('now','-1 hours')),
      (4, 1, 'bring','5', 'dispensa', 'lista', datetime('now','-30 minutes')),
      (5, 2, 'out', 10, 'dispensa', 'uso', datetime('now','-10 minutes'))
");

// 1. Product filtered ledger read.
$_GET = ['product_id' => '1', 'limit' => '100', 'offset' => '0'];
ob_start();
listTransactions($db);
$out = json_decode((string)ob_get_clean(), true);
$ids = array_map('intval', array_column($out['transactions'] ?? [], 'id'));
sort($ids);
$check($ids === [1, 2, 3, 4], 'transactions_list?product_id returns only that product rows');

// 2. Range selection: active, non-bring, id >= chosen, newest first.
$rows = undoTransactionsFromRows($db, 1, 2);
$rangeIds = array_map('intval', array_column($rows, 'id'));
$check($rangeIds === [3, 2], 'range from tx 2 selects tx 3 then tx 2 (newest first, bring and older excluded)');
$check(undoTransactionsFromRows($db, 1, 4) === [], 'a bring-only tail has nothing to undo');

// 3. Applying the range newest-first restores the stock before the chosen movement.
$db->beginTransaction();
foreach ($rows as $row) {
    undoTransactionApplyOne($db, $row);
}
$db->commit();
$q = (float)$db->query('SELECT quantity FROM inventory WHERE product_id = 1 AND location = \'dispensa\'')->fetchColumn();
$check(abs($q - 150.0) < 0.001, 'stock after range undo is 150 (100 + earlier in 50)');
$undoneIds = array_map('intval', $db->query('SELECT id FROM transactions WHERE product_id = 1 AND undone = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$check($undoneIds === [2, 3], 'the two selected rows are marked undone');
$check((int)$db->query('SELECT undone FROM transactions WHERE id = 1')->fetchColumn() === 0, 'older movement before the chosen point stays active');
$check((int)$db->query('SELECT quantity FROM inventory WHERE product_id = 2')->fetchColumn() === 500, 'another product is untouched');

// 4. An already undone row is a no-op (move siblings / repeats).
$st = $db->prepare('SELECT * FROM transactions WHERE id = 2');
$st->execute();
$already = $st->fetch(PDO::FETCH_ASSOC);
$check(undoTransactionApplyOne($db, $already) === false, 'already undone row is skipped');
$q2 = (float)$db->query('SELECT quantity FROM inventory WHERE product_id = 1 AND location = \'dispensa\'')->fetchColumn();
$check(abs($q2 - 150.0) < 0.001, 'skipping an undone row does not move stock again');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} movement check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} product movement checks passed.\n";
