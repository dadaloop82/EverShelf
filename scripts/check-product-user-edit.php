<?php
/**
 * check-product-user-edit.php — guard test for the «brand change is not saved» report (#366).
 *
 *   php scripts/check-product-user-edit.php
 *
 * A catalogue merge keeps the richer value (`pickBetterBrand` / `pickBetterCategory` /
 * `pickBetterNotes`): shortening «Mulino Bianco» to «Barilla» (or picking another category)
 * from the edit sheet was silently dropped. The edit now marks what the household changed
 * (`brand_user_set`, `category_user_set`, `notes_user_set`) and `mergeIncomingProductFields()`
 * honours it, while a scan/import without the flag still keeps the richer value.
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-user-edit-' . getmypid();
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
        return;
    }
    $fail++;
    fwrite(STDERR, "FAIL: {$label}\n");
};

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
initializeDB($db);
migrateDB($db);

$save = static function (array $input) use ($db): array {
    http_response_code(200);
    ob_start();
    saveProductFromInput($db, $input);
    $result = json_decode((string)ob_get_clean(), true);
    return is_array($result) ? $result : [];
};
$row = static function (int $id) use ($db): array {
    $stmt = $db->prepare('SELECT name, brand, category, notes, name_user_set FROM products WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};

// A product the catalogue created (title not locked by the household).
$created = $save([
    'name' => 'Biscotti', 'brand' => 'Mulino Bianco', 'category' => 'snack',
    'notes' => 'nota lunga esistente', 'unit' => 'pz', 'default_quantity' => 1,
]);
$id = (int)($created['id'] ?? 0);
$check($id > 0 && !empty($created['success']), 'the product was created');
$check(($row($id)['brand'] ?? '') === 'Mulino Bianco', 'brand stored on create');

$base = [
    'id' => $id, 'name' => 'Biscotti', 'name_user_set' => 0,
    'unit' => 'pz', 'default_quantity' => 1, 'image_url' => '', 'barcode' => null,
];

// 1. A catalogue-style merge (no flags) still keeps the richer value.
$save(array_merge($base, ['brand' => 'Barilla', 'category' => 'pane', 'notes' => 'breve']));
$r = $row($id);
$check($r['brand'] === 'Mulino Bianco', 'without the flag the longer brand still wins (catalogue merge)');
$check($r['category'] === 'snack', 'without the flag the existing category still wins');
$check($r['notes'] === 'nota lunga esistente', 'without the flag the longer notes still win');

// 2. A deliberate change of the household is saved — shorter text included.
$save(array_merge($base, ['brand' => 'Barilla', 'brand_user_set' => 1]));
$check($row($id)['brand'] === 'Barilla', 'brand_user_set writes a shorter brand');

$save(array_merge($base, ['brand' => 'Barilla', 'category' => 'pane', 'category_user_set' => 1]));
$check($row($id)['category'] === 'pane', 'category_user_set writes the chosen category');

$save(array_merge($base, ['brand' => 'Barilla', 'notes' => 'breve', 'notes_user_set' => 1]));
$check($row($id)['notes'] === 'breve', 'notes_user_set writes a shorter note');

// 3. Clearing the brand on purpose is an answer too.
$save(array_merge($base, ['brand' => '', 'brand_user_set' => 1]));
$check($row($id)['brand'] === '', 'brand_user_set with an empty value clears the brand');

// 4. A name edit keeps forcing the incoming brand (the behaviour it always had).
$save(array_merge($base, ['name' => 'Biscotti al burro', 'name_user_set' => 1, 'brand' => 'Mulino Bianco',
    'category' => 'pane', 'notes' => 'breve']));
$r = $row($id);
$check($r['name'] === 'Biscotti al burro' && $r['brand'] === 'Mulino Bianco', 'a renamed product takes the incoming brand');

// 5. The client marks the change: the edit sheet and the product form send the flags.
$appSrc = (string)file_get_contents($root . '/assets/js/app.js');
$check(str_contains($appSrc, 'brand_user_set: brandChanged ? 1 : 0'), 'edit sheet marks a brand change');
$check(str_contains($appSrc, 'category_user_set: catChanged ? 1 : 0'), 'edit sheet marks a category change');
$check(str_contains($appSrc, 'productData.brand_user_set = 1;'), 'product form marks a brand change');
$check(str_contains($appSrc, 'productData.category_user_set = 1;'), 'product form marks a category change');
$check(str_contains($appSrc, 'productData.notes_user_set = 1;'), 'product form marks a notes change');

@unlink($envFile);
@rmdir($tmpDir);
printf("product user edit: %d checks, %d failed\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
