<?php

final class ProductIdentityChanged extends RuntimeException {}

/**
 * Local ownership only. Preserve leading zeros on disk and compare supported
 * padded forms in both directions. Never strip characters from opaque codes.
 */
function productBarcodeForms(string $barcode): array {
    $code = trim($barcode);
    $forms = [$code];
    if (ctype_digit($code) && in_array(strlen($code), [8, 12, 13, 14], true)) {
        $padded = str_pad($code, 14, '0', STR_PAD_LEFT);
        foreach ([14, 13, 12, 8] as $length) {
            // In particular, a non-zero packaging indicator must survive.
            if (substr($padded, 0, 14 - $length) === str_repeat('0', 14 - $length)) {
                $forms[] = substr($padded, -$length);
            }
        }
    }
    return array_values(array_unique($forms));
}

/** An existing barcode owner is evidence. A similar title is only a suggestion. */
function productBarcodeOwner(PDO $db, string $barcode, ?int $excludeId = null): ?int {
    $stmt = $db->prepare('SELECT id FROM products WHERE barcode = ? AND id != ?');
    foreach (productBarcodeForms($barcode) as $form) {
        $stmt->execute([$form, $excludeId ?? 0]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int)$id;
        }
    }
    return null;
}

/**
 * Never delete a stored code through automatic consolidation, even when two
 * legacy rows already own different spellings of the same code. Check the
 * entire group: an uncoded seed must not link two differently coded products.
 */
function productBarcodesConflict(array $rows): bool {
    $known = null;
    foreach ($rows as $row) {
        $code = trim((string)$row['barcode']);
        if ($code === '') continue;
        if ($known !== null && $code !== $known) return true;
        $known = $code;
    }
    return false;
}

/** A high-stock uncoded row can outrank the only coded member. */
function productWouldLoseBarcode(array $rows, int $keepId): bool {
    foreach ($rows as $row) {
        if ((int)$row['id'] !== $keepId && trim((string)$row['barcode']) !== '') {
            return true;
        }
    }
    return false;
}
