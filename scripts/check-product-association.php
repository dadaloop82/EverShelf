<?php
/**
 * check-product-association.php — guard test for the «Pomodori» confusion report.
 *
 *   php scripts/check-product-association.php
 *
 * Locks: a loose produce row never reuses a packaged jar (category OR packaging evidence),
 * a name-only match on product_save asks first instead of silently merging, «Crea nuovo»
 * creates a separate row that the consolidator keeps apart, and the clients use the
 * confirmation helper.
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-product-assoc-' . getmypid();
@mkdir($tmpDir, 0775, true);
$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=it\nPRODUCT_KIND_PREFIX=false\n");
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

$jar = [
    'id' => 1, 'name' => 'Pomodori', 'brand' => '', 'category' => 'altro',
    'unit' => 'pz', 'default_quantity' => 1, 'package_unit' => '', 'barcode' => null,
];
$check(productRowClashesWithLooseProduce('Pomodori', $jar) === null,
    'an unbranded, uncoded fresh-looking row may be reused');
$check(productRowClashesWithLooseProduce('Pomodori', array_merge($jar, ['brand' => 'Mutti'])) === 'packaged',
    'a branded row is a package, not loose produce');
$check(productRowClashesWithLooseProduce('Pomodori', array_merge($jar, ['barcode' => '800001'])) === 'packaged',
    'a barcode is packaging evidence');
$check(productRowClashesWithLooseProduce('Pomodori', array_merge($jar, ['unit' => 'g'])) === 'packaged',
    'a g/ml/conf row is a package');
$check(productRowClashesWithLooseProduce('Pomodori', array_merge($jar, ['category' => 'conserve'])) === 'conserve',
    'a known conserve category still clashes');

// An ambiguous same-name row (no brand/code/weight, category altro): product_save asks first.
$db->exec("INSERT INTO products (id, name, brand, category, unit, default_quantity) VALUES (1, 'Pomodori', '', 'altro', 'pz', 1)");
$check(findDuplicateProductId($db, 'Pomodori', '', null) === 1,
    'the ambiguous name-only match is what product_save would have reused');

$callSave = static function (array $input) use ($db): array {
    http_response_code(200);
    ob_start();
    saveProductFromInput($db, $input);
    $out = json_decode((string)ob_get_clean(), true);
    return [http_response_code(), is_array($out) ? $out : []];
};
$fresh = [
    'name' => 'Pomodori', 'brand' => '', 'category' => 'verdura', 'unit' => 'pz',
    'default_quantity' => 1, 'name_user_set' => 1,
];
[$status, $answer] = $callSave($fresh);
$check($status === 409 && !empty($answer['needs_association']) && (int)($answer['existing']['id'] ?? 0) === 1,
    'a name-only create asks first and names the existing row');
$check($answer['existing']['name'] === 'Pomodori', 'the prompt carries the existing product');
$check((int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn() === 1,
    'the unanswered prompt wrote nothing');

[$status, $answer] = $callSave($fresh + ['force_new' => 1]);
$newId = (int)($answer['id'] ?? 0);
$check($status === 200 && $answer['success'] === true && $newId > 0 && $newId !== 1,
    '«Crea nuovo» creates a separate row');
$check((int)$db->query('SELECT no_merge FROM products WHERE id = ' . $newId)->fetchColumn() === 1,
    'the explicit new row is marked no_merge');
$check(!consolidateDuplicateProducts($db, $newId)['merged'],
    'the consolidator never merges a no_merge row into the jar');
$check(!consolidateDuplicateProducts($db, 1)['merged'],
    'the consolidator never merges the jar into a no_merge row');
$check((int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn() === 2,
    'both articles survive');

// A branded jar is not even offered: findDuplicateProductId declines it and product_save creates new.
$db->exec("DELETE FROM products WHERE id = {$newId}");
$db->exec("UPDATE products SET brand = 'Mutti' WHERE id = 1");
$check(findDuplicateProductId($db, 'Pomodori', '', null) === null,
    'a branded jar cannot swallow the fresh row');
[$status, $answer] = $callSave($fresh);
$check($status === 200 && $answer['success'] === true && (int)($answer['id'] ?? 0) !== 1,
    'the fresh produce becomes its own row without a prompt');

// Clients must ask/route through the confirmation and the stocktake must pin its lot.
$app = (string)file_get_contents($root . '/assets/js/app.js');
$audit = (string)file_get_contents($root . '/assets/js/audit.js');
$check(str_contains($app, 'function _askProductAssociation('), 'client association dialog exists');
$check(str_contains($app, 'async function _saveNewProductAwaitingChoice('), 'client save helper exists');
$check(str_contains($app, '_saveNewProductAwaitingChoice('), 'create paths use the helper');
$check(str_contains($app, 'function _shelfyShowAddChoices('), 'SHELFY asks which product');
$check(str_contains($app, 'function _shelfyAddChooseNew('), 'SHELFY can create a new product');
$check(str_contains($audit, 'inventory_id: Number(it.id) || 0'), 'stocktake pins the lot row');
$check(str_contains($audit, 'body.inventory_id = Number(row.inventory_id)'), 'stocktake sends the pin');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} product association check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} product association checks passed.\n";
