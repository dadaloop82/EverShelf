<?php
/**
 * The household's own photo of a product (#366).
 *
 * `products.image_url` is filled by a catalogue (Open Food Facts), so a home-made jar, a
 * market vegetable or a badly photographed pack had no picture of its own. The photo is
 * stored in the database, in its own table: the backups (local and Google Drive) copy the
 * database file, so they carry the photos too, and a product list never reads the pixels —
 * `image_url` only holds the short URL of `?action=product_photo&k=<key>`.
 *
 * An `<img>` cannot present the API token, so the photo is addressed by an unguessable key
 * instead of the product id. Every upload mints a new key: the response can be cached for
 * ever, and a replaced or removed photo stops answering at its old address.
 */

/** Upper bound of the decoded JPEG. The client sends about 100 kB (800 px side). */
const PRODUCT_PHOTO_MAX_BYTES = 1500000;
/** Longest side the server accepts. */
const PRODUCT_PHOTO_MAX_SIDE = 2000;

/** Create the table when missing (idempotent, called from migrateDB). */
function productPhotoEnsureTable(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS product_photos (
        product_id INTEGER PRIMARY KEY,
        photo_key TEXT NOT NULL UNIQUE,
        jpeg BLOB NOT NULL,
        catalog_url TEXT DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
    )");
}

function productPhotoUrl(string $key): string
{
    return 'api/index.php?action=product_photo&k=' . $key;
}

/** Is this `image_url` a photo of the household (and not a catalogue picture)? */
function productPhotoIsOwnUrl(?string $url): bool
{
    return str_contains((string)$url, 'action=product_photo&k=');
}

/** The JPEG bytes of a `data:image/jpeg;base64,…` URL, or null when it is anything else. */
function productPhotoDecode(string $dataUrl): ?string
{
    $prefix = 'data:image/jpeg;base64,';
    if (!str_starts_with($dataUrl, $prefix)
        || strlen($dataUrl) > strlen($prefix) + (int)ceil(PRODUCT_PHOTO_MAX_BYTES / 3) * 4) {
        return null;
    }
    $jpeg = base64_decode(substr($dataUrl, strlen($prefix)), true);
    if ($jpeg === false || $jpeg === '' || strlen($jpeg) > PRODUCT_PHOTO_MAX_BYTES) {
        return null;
    }
    $info = @getimagesizefromstring($jpeg);
    if (!is_array($info) || $info[2] !== IMAGETYPE_JPEG
        || max($info[0], $info[1]) > PRODUCT_PHOTO_MAX_SIDE) {
        return null;
    }
    return $jpeg;
}

/** Store (or replace) the photo of an existing product. Returns the new `image_url`. */
function productPhotoStore(PDO $db, int $productId, string $jpeg): string
{
    $key = bin2hex(random_bytes(16));
    $url = productPhotoUrl($key);
    $db->beginTransaction();
    try {
        // The catalogue picture is kept aside: removing the own photo brings it back.
        $cur = $db->prepare('SELECT p.image_url, f.catalog_url FROM products p
            LEFT JOIN product_photos f ON f.product_id = p.id WHERE p.id = ?');
        $cur->execute([$productId]);
        $row = $cur->fetch(PDO::FETCH_ASSOC) ?: [];
        $catalogUrl = productPhotoIsOwnUrl($row['image_url'] ?? '')
            ? (string)($row['catalog_url'] ?? '')
            : (string)($row['image_url'] ?? '');
        $ins = $db->prepare('INSERT OR REPLACE INTO product_photos (product_id, photo_key, jpeg, catalog_url)
            VALUES (?, ?, ?, ?)');
        $ins->bindValue(1, $productId, PDO::PARAM_INT);
        $ins->bindValue(2, $key);
        $ins->bindValue(3, $jpeg, PDO::PARAM_LOB);
        $ins->bindValue(4, $catalogUrl);
        $ins->execute();
        $db->prepare('UPDATE products SET image_url = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$url, $productId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return $url;
}

/** Remove the photo; the catalogue picture (if any) comes back. Returns the `image_url`. */
function productPhotoRemove(PDO $db, int $productId): string
{
    $db->beginTransaction();
    try {
        $cur = $db->prepare('SELECT p.image_url, f.catalog_url FROM products p
            LEFT JOIN product_photos f ON f.product_id = p.id WHERE p.id = ?');
        $cur->execute([$productId]);
        $row = $cur->fetch(PDO::FETCH_ASSOC) ?: [];
        $url = (string)($row['image_url'] ?? '');
        if (productPhotoIsOwnUrl($url)) {
            $url = (string)($row['catalog_url'] ?? '');
            $db->prepare('UPDATE products SET image_url = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$url, $productId]);
        }
        $db->prepare('DELETE FROM product_photos WHERE product_id = ?')->execute([$productId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return $url;
}

/**
 * Two rows of one article are being merged: the photo of the row that goes away follows the
 * article, unless the row that stays has its own. Call it BEFORE the row is deleted (the
 * foreign key deletes the photo with it), inside the caller's transaction.
 */
function productPhotoMoveOnMerge(PDO $db, int $keepId, int $dropId): void
{
    $find = $db->prepare('SELECT photo_key FROM product_photos WHERE product_id = ?');
    $find->execute([$dropId]);
    $key = (string)($find->fetchColumn() ?: '');
    $find->closeCursor();
    $find->execute([$keepId]);
    $keepHasPhoto = (bool)$find->fetchColumn();
    $find->closeCursor();
    if ($key === '' || $keepHasPhoto) {
        return;
    }
    $cur = $db->prepare('SELECT image_url FROM products WHERE id = ?');
    $cur->execute([$keepId]);
    $keepUrl = (string)($cur->fetchColumn() ?: '');
    $cur->closeCursor();
    $db->prepare("UPDATE product_photos SET product_id = ?,
        catalog_url = CASE WHEN ? <> '' THEN ? ELSE catalog_url END WHERE product_id = ?")
        ->execute([$keepId, $keepUrl, $keepUrl, $dropId]);
    $db->prepare('UPDATE products SET image_url = ? WHERE id = ?')->execute([productPhotoUrl($key), $keepId]);
}

/** The JPEG behind a key, or null. */
function productPhotoLoad(PDO $db, string $key): ?string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
        return null;
    }
    $stmt = $db->prepare('SELECT jpeg FROM product_photos WHERE photo_key = ?');
    $stmt->execute([$key]);
    $jpeg = $stmt->fetchColumn();
    return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
}
