<?php
/**
 * check-product-photo.php — guard test for the household's own product photo (#366).
 *
 *   php scripts/check-product-photo.php
 *
 * The photo lives in `product_photos`, `products.image_url` holds its URL. Locked here: only a
 * JPEG of a sane size is stored, a scan never replaces the photo, removing it brings the
 * catalogue picture back, a merge keeps it, a deleted product takes it along, and the public
 * read action answers to the random key only.
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-product-photo-' . getmypid();
@mkdir($tmpDir, 0775, true);
$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=it\nPRODUCT_KIND_PREFIX=false\nAPI_TOKEN=check-token\n");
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
$db->exec('PRAGMA foreign_keys=ON');
initializeDB($db);
migrateDB($db);

$image = static function (int $w, int $h, string $format = 'jpeg'): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, $w % 255, $h % 255, 90));
    ob_start();
    $format === 'jpeg' ? imagejpeg($im) : imagepng($im);
    return (string)ob_get_clean();
};
$dataUrl = static fn(string $bytes, string $mime = 'image/jpeg'): string
    => "data:{$mime};base64," . base64_encode($bytes);
$add = static function (string $name, string $imageUrl = '') use ($db): int {
    $db->prepare('INSERT INTO products (name, image_url) VALUES (?, ?)')->execute([$name, $imageUrl]);
    return (int)$db->lastInsertId();
};
$imageUrl = static function (int $id) use ($db): string {
    $stmt = $db->prepare('SELECT image_url FROM products WHERE id = ?');
    $stmt->execute([$id]);
    return (string)$stmt->fetchColumn();
};
$key = static fn(string $url): string => substr($url, (int)strrpos($url, '=') + 1);
$count = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM product_photos')->fetchColumn();

$off = 'https://images.openfoodfacts.org/images/products/800/050/031/0427/front_it.200.jpg';
$jpeg = $image(80, 60);

// 1. What is accepted.
$check(productPhotoDecode($dataUrl($jpeg)) === $jpeg, 'a JPEG is accepted');
$check(productPhotoDecode($dataUrl($image(80, 60, 'png'), 'image/png')) === null, 'a PNG is refused');
$check(productPhotoDecode($dataUrl($image(80, 60, 'png'))) === null, 'a PNG called JPEG is refused');
$check(productPhotoDecode($dataUrl('<svg onload="alert(1)"/>')) === null, 'a text called JPEG is refused');
$check(productPhotoDecode('data:image/jpeg;base64,@@@') === null, 'broken base64 is refused');
$check(productPhotoDecode('') === null, 'nothing is refused');
$check(productPhotoDecode($dataUrl($image(PRODUCT_PHOTO_MAX_SIDE + 1, 10))) === null, 'too many pixels are refused');
$check(productPhotoDecode($dataUrl($jpeg . str_repeat('x', PRODUCT_PHOTO_MAX_BYTES))) === null, 'too many bytes are refused');

// 2. Store, read, replace.
$id = $add('Marmellata', $off);
$first = productPhotoStore($db, $id, $jpeg);
$check($imageUrl($id) === $first && productPhotoIsOwnUrl($first), 'the product points at its photo');
$check(productPhotoLoad($db, $key($first)) === $jpeg, 'the key reads the same bytes back');
$check(productPhotoLoad($db, (string)$id) === null, 'the product id is not a key');
$check(productPhotoLoad($db, str_repeat('0', 32)) === null, 'an unknown key reads nothing');
$second = productPhotoStore($db, $id, $image(60, 80));
$check($second !== $first && productPhotoLoad($db, $key($first)) === null, 'a replaced photo leaves its old address');
$check($count() === 1, 'one photo per product');

// 3. A scan or a form save does not trade it for a catalogue picture, however long its URL.
$existing = loadProductRow($db, $id);
$merged = mergeIncomingProductFields($existing, ['name' => 'Marmellata', 'image_url' => $off . '?' . str_repeat('x', 80)], null);
$check($merged['image_url'] === $second, 'a scan keeps the photo');
$merged = mergeIncomingProductFields($existing, ['name' => 'Marmellata', 'image_url' => ''], null);
$check($merged['image_url'] === $second, 'a form without a picture keeps the photo');

// 4. Removing it brings the catalogue picture back, also after a replacement.
$check(productPhotoRemove($db, $id) === $off && $imageUrl($id) === $off, 'the catalogue picture comes back');
$check($count() === 0 && productPhotoLoad($db, $key($second)) === null, 'the photo is gone');
$check(productPhotoRemove($db, $id) === $off, 'removing nothing leaves the catalogue picture');

// 5. A merge keeps the photo of the row that goes away...
$keep = $add('Olio', $off);
$drop = $add('Olio');
$url = productPhotoStore($db, $drop, $jpeg);
mergeProducts($db, $keep, $drop);
$check($imageUrl($keep) === $url && productPhotoLoad($db, $key($url)) === $jpeg, 'the photo follows the article');
$check(productPhotoRemove($db, $keep) === $off, 'with the catalogue picture of the row that stays');
// ...unless the row that stays has its own.
$url = productPhotoStore($db, $keep, $jpeg);
$drop = $add('Olio');
productPhotoStore($db, $drop, $image(60, 80));
mergeProducts($db, $keep, $drop);
$check($imageUrl($keep) === $url && $count() === 1, 'the photo of the row that stays wins');

// 6. A deleted product takes its photo along.
$db->prepare('DELETE FROM products WHERE id = ?')->execute([$keep]);
$check($count() === 0, 'a deleted product leaves no photo behind');

// 7. The doors: reading needs only the key, writing needs the household's token, a demo never writes.
$check(!evershelfActionNeedsAuth('product_photo', 'GET'), 'an <img> can read the photo');
$check(evershelfActionNeedsAuth('product_photo_set', 'POST'), 'setting a photo needs the token');
$check(evershelfActionNeedsAuth('product_photo_remove', 'POST'), 'removing a photo needs the token');
$check(!in_array('product_photo_set', evershelfDemoReadOnlyActions(), true)
    && !in_array('product_photo_remove', evershelfDemoReadOnlyActions(), true), 'a demo cannot write photos');

@unlink($envFile);
@rmdir($tmpDir);
printf("product photo: %d checks, %d failed\n", $pass + $fail, $fail);
exit($fail === 0 ? 0 : 1);
