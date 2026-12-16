<?php
/**
 * EverShelf — Write-Side Batch, Event Delta & Household Substitutions APIs:
 *   1. `POST ?action=inventory_batch_use`  — Atomic batch deduction with FEFO resolution.
 *   2. `POST ?action=inventory_batch_add`  — Atomic batch stock-in (by product_id or name).
 *   3. `POST ?action=shopping_batch_add`   — Deduplicated batch insert into shopping_list.
 *   4. `GET  ?action=events_since`         — Lightweight delta feed for Home Assistant / n8n.
 *   5. `GET/POST ?action=recipe_substitutions` — Read/save household substitution overrides.
 *
 * Pure EverShelf-only layer, zero schema migrations, atomic transactions & file writes.
 */

require_once __DIR__ . '/recipe_substitutions.php';

/**
 * Atomic batch deduction from inventory (`POST ?action=inventory_batch_use`).
 *
 * Each item accepts `{ inventory_id?: int, product_id?: int, quantity: number, notes?: string }`.
 * When `product_id` is given without `inventory_id`, picks FEFO (opened first, earliest expiry).
 *
 * @param list<array<string,mixed>> $items
 * @return array<string,mixed>
 */
function inventoryBatchUse(PDO $db, array $items, string $defaultNotes = ''): array {
    if (!$items) {
        return ['success' => false, 'error' => 'missing_items'];
    }
    $items = array_slice($items, 0, 50);

    $findById = $db->prepare(
        'SELECT i.id, i.product_id, i.quantity, i.location, p.name, p.unit
         FROM inventory i JOIN products p ON p.id = i.product_id
         WHERE i.id = ?'
    );
    $findFefo = $db->prepare(
        "SELECT i.id, i.product_id, i.quantity, i.location, p.name, p.unit
         FROM inventory i JOIN products p ON p.id = i.product_id
         WHERE i.product_id = ? AND i.quantity > 0
         ORDER BY (i.opened_at IS NOT NULL) DESC,
                  (i.expiry_date IS NULL OR TRIM(i.expiry_date) = '') ASC,
                  i.expiry_date ASC,
                  i.id ASC
         LIMIT 1"
    );
    $updInv = $db->prepare('UPDATE inventory SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $insTx  = $db->prepare("INSERT INTO transactions (product_id, type, quantity, location, notes) VALUES (?, 'out', ?, ?, ?)");

    $results = [];
    $counts = ['updated' => 0, 'depleted' => 0, 'skipped' => 0];

    $inTx = !$db->inTransaction();
    if ($inTx) {
        $db->beginTransaction();
    }
    try {
        foreach ($items as $idx => $entry) {
            if (!is_array($entry)) {
                $counts['skipped']++;
                $results[] = ['index' => $idx, 'status' => 'invalid', 'error' => 'not_an_object'];
                continue;
            }
            $invId = (int)($entry['inventory_id'] ?? 0);
            $prodId = (int)($entry['product_id'] ?? 0);
            $reqQty = (float)($entry['quantity'] ?? 0);
            $notes = trim((string)($entry['notes'] ?? $defaultNotes));

            if (($invId <= 0 && $prodId <= 0) || $reqQty <= 0) {
                $counts['skipped']++;
                $results[] = ['index' => $idx, 'status' => 'invalid', 'error' => 'missing_id_or_quantity'];
                continue;
            }

            if ($invId > 0) {
                $findById->execute([$invId]);
                $row = $findById->fetch(PDO::FETCH_ASSOC);
            } else {
                $findFefo->execute([$prodId]);
                $row = $findFefo->fetch(PDO::FETCH_ASSOC);
            }

            if (!$row || (float)$row['quantity'] <= 0) {
                $counts['skipped']++;
                $results[] = [
                    'index'        => $idx,
                    'inventory_id' => $invId ?: null,
                    'product_id'   => $prodId ?: null,
                    'status'       => 'not_found',
                ];
                continue;
            }

            $before = (float)$row['quantity'];
            $deducted = min($before, $reqQty);
            $after = max(0.0, round($before - $deducted, 4));
            $updInv->execute([$after, (int)$row['id']]);
            $insTx->execute([(int)$row['product_id'], $deducted, (string)$row['location'], $notes]);

            $status = $after <= 0.0 ? 'depleted' : 'updated';
            $counts[$status]++;
            $results[] = [
                'index'        => $idx,
                'inventory_id' => (int)$row['id'],
                'product_id'   => (int)$row['product_id'],
                'name'         => (string)$row['name'],
                'unit'         => (string)$row['unit'],
                'deducted'     => $deducted,
                'remaining'    => $after,
                'status'       => $status,
            ];
        }
        if ($inTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($inTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => 'batch_use_failed'];
    }

    return [
        'success' => true,
        'counts'  => $counts,
        'results' => $results,
    ];
}

/**
 * Atomic batch addition to inventory (`POST ?action=inventory_batch_add`).
 *
 * Each item accepts `{ product_id?: int, name?: string, quantity: number,
 * location?: string, expiry_date?: string, unit?: string, category?: string,
 * create_if_missing?: bool, notes?: string }`.
 *
 * @param list<array<string,mixed>> $items
 * @return array<string,mixed>
 */
function inventoryBatchAdd(PDO $db, array $items, string $defaultNotes = ''): array {
    if (!$items) {
        return ['success' => false, 'error' => 'missing_items'];
    }
    $items = array_slice($items, 0, 50);

    $findProdById   = $db->prepare('SELECT id, name, unit FROM products WHERE id = ?');
    $findProdByName = $db->prepare('SELECT id, name, unit FROM products WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
    $insProd        = $db->prepare('INSERT INTO products (name, category, unit, default_quantity) VALUES (?, ?, ?, ?)');
    $findInvSlot    = $db->prepare(
        "SELECT id, quantity FROM inventory
         WHERE product_id = ? AND location = ? AND COALESCE(expiry_date, '') = ?
         LIMIT 1"
    );
    $updInv = $db->prepare('UPDATE inventory SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $insInv = $db->prepare('INSERT INTO inventory (product_id, location, quantity, expiry_date) VALUES (?, ?, ?, ?)');
    $insTx  = $db->prepare("INSERT INTO transactions (product_id, type, quantity, location, notes) VALUES (?, 'in', ?, ?, ?)");

    $results = [];
    $counts = ['added' => 0, 'merged' => 0, 'skipped' => 0];

    $inTx = !$db->inTransaction();
    if ($inTx) {
        $db->beginTransaction();
    }
    try {
        foreach ($items as $idx => $entry) {
            if (!is_array($entry)) {
                $counts['skipped']++;
                $results[] = ['index' => $idx, 'status' => 'invalid', 'error' => 'not_an_object'];
                continue;
            }
            $prodId = (int)($entry['product_id'] ?? 0);
            $name = trim((string)($entry['name'] ?? ''));
            $qty = (float)($entry['quantity'] ?? 0);
            $location = trim((string)($entry['location'] ?? 'dispensa')) ?: 'dispensa';
            $expiry = trim((string)($entry['expiry_date'] ?? ''));
            if ($expiry !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry)) {
                $expiry = '';
            }
            $notes = trim((string)($entry['notes'] ?? $defaultNotes));

            if (($prodId <= 0 && $name === '') || $qty <= 0) {
                $counts['skipped']++;
                $results[] = ['index' => $idx, 'status' => 'invalid', 'error' => 'missing_product_or_quantity'];
                continue;
            }

            $prod = null;
            if ($prodId > 0) {
                $findProdById->execute([$prodId]);
                $prod = $findProdById->fetch(PDO::FETCH_ASSOC);
            } elseif ($name !== '') {
                $findProdByName->execute([$name]);
                $prod = $findProdByName->fetch(PDO::FETCH_ASSOC);
                if (!$prod && !empty($entry['create_if_missing'])) {
                    $unit = trim((string)($entry['unit'] ?? 'pz')) ?: 'pz';
                    $cat  = trim((string)($entry['category'] ?? 'altro')) ?: 'altro';
                    $insProd->execute([$name, $cat, $unit, $qty]);
                    $prod = ['id' => (int)$db->lastInsertId(), 'name' => $name, 'unit' => $unit];
                }
            }

            if (!$prod) {
                $counts['skipped']++;
                $results[] = ['index' => $idx, 'name' => $name, 'status' => 'product_not_found'];
                continue;
            }

            $pid = (int)$prod['id'];
            $findInvSlot->execute([$pid, $location, $expiry]);
            $existing = $findInvSlot->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $newQty = round((float)$existing['quantity'] + $qty, 4);
                $updInv->execute([$newQty, (int)$existing['id']]);
                $invId = (int)$existing['id'];
                $status = 'merged';
            } else {
                $insInv->execute([$pid, $location, $qty, $expiry !== '' ? $expiry : null]);
                $invId = (int)$db->lastInsertId();
                $newQty = $qty;
                $status = 'added';
            }
            $insTx->execute([$pid, $qty, $location, $notes]);
            $counts[$status]++;
            $results[] = [
                'index'        => $idx,
                'inventory_id' => $invId,
                'product_id'   => $pid,
                'name'         => (string)$prod['name'],
                'unit'         => (string)$prod['unit'],
                'location'     => $location,
                'added'        => $qty,
                'quantity'     => $newQty,
                'status'       => $status,
            ];
        }
        if ($inTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($inTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => 'batch_add_failed'];
    }

    return [
        'success' => true,
        'counts'  => $counts,
        'results' => $results,
    ];
}

/**
 * Deduplicated batch insert into `shopping_list` (`POST ?action=shopping_batch_add`).
 *
 * Each item can be a string or `{ name: string, specification?: string, raw_name?: string }`.
 *
 * @param list<mixed> $items
 * @return array<string,mixed>
 */
function shoppingBatchAdd(PDO $db, array $items): array {
    if (!$items) {
        return ['success' => false, 'error' => 'missing_items'];
    }
    $items = array_slice($items, 0, 50);

    $checkStmt = $db->prepare('SELECT 1 FROM shopping_list WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
    $insStmt   = $db->prepare('INSERT OR IGNORE INTO shopping_list (name, raw_name, specification) VALUES (?, ?, ?)');

    $added = [];
    $skipped = [];
    $seenBatch = [];

    $inTx = !$db->inTransaction();
    if ($inTx) {
        $db->beginTransaction();
    }
    try {
        foreach ($items as $entry) {
            if (is_string($entry)) {
                $name = trim($entry);
                $rawName = $name;
                $spec = '';
            } elseif (is_array($entry)) {
                $name = trim((string)($entry['name'] ?? ''));
                $rawName = trim((string)($entry['raw_name'] ?? $name)) ?: $name;
                $spec = trim((string)($entry['specification'] ?? ''));
            } else {
                continue;
            }

            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name, 'UTF-8');
            if (isset($seenBatch[$key])) {
                $skipped[] = $name;
                continue;
            }
            $seenBatch[$key] = true;

            $checkStmt->execute([$name]);
            if ($checkStmt->fetchColumn()) {
                $skipped[] = $name;
                continue;
            }

            $insStmt->execute([$name, $rawName, $spec]);
            $added[] = ['name' => $name, 'specification' => $spec];
        }
        if ($inTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($inTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => 'shopping_batch_add_failed'];
    }

    return [
        'success'          => true,
        'added_count'      => count($added),
        'skipped_count'    => count($skipped),
        'added'            => $added,
        'skipped_existing' => $skipped,
    ];
}

/**
 * Lightweight change & urgency feed for Home Assistant, n8n, or cron automations
 * (`GET ?action=events_since&since=<iso>&expiring_days=5`).
 *
 * @return array<string,mixed>
 */
function evershelfEventsSince(
    PDO $db,
    string $sinceIso = '',
    int $expiringDays = 5,
    int $limit = 100,
    ?string $todayIso = null
): array {
    $expiringDays = max(1, min(30, $expiringDays));
    $limit = max(1, min(200, $limit));
    $nowUtc = gmdate('Y-m-d\TH:i:s\Z');

    // Normalize ISO8601 (`2026-12-14T15:00:00Z`) to SQLite CURRENT_TIMESTAMP format (`YYYY-MM-DD HH:MM:SS`)
    $sinceSql = '';
    $sinceClean = trim($sinceIso);
    if ($sinceClean !== '') {
        $ts = strtotime($sinceClean);
        if ($ts !== false) {
            $sinceSql = gmdate('Y-m-d H:i:s', $ts);
        }
    }
    if ($sinceSql === '') {
        $sinceSql = gmdate('Y-m-d H:i:s', time() - 86400);
    }

    $transactions = [];
    try {
        $st = $db->prepare(
            "SELECT t.id, t.product_id, p.name, p.unit, t.type, t.quantity, t.location, t.notes, t.created_at
             FROM transactions t
             JOIN products p ON p.id = t.product_id
             WHERE COALESCE(t.undone, 0) = 0 AND t.created_at >= ?
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT ?"
        );
        $st->execute([$sinceSql, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $transactions[] = [
                'id'         => (int)$r['id'],
                'product_id' => (int)$r['product_id'],
                'name'       => (string)$r['name'],
                'unit'       => (string)$r['unit'],
                'type'       => (string)$r['type'],
                'quantity'   => (float)$r['quantity'],
                'location'   => (string)$r['location'],
                'notes'      => (string)$r['notes'],
                'created_at' => (string)$r['created_at'],
            ];
        }
    } catch (Throwable $e) { /* minimal DB */ }

    $inventoryChanged = [];
    try {
        $st = $db->prepare(
            "SELECT i.id, i.product_id, p.name, p.unit, i.quantity, i.location, i.expiry_date, i.updated_at
             FROM inventory i
             JOIN products p ON p.id = i.product_id
             WHERE i.updated_at >= ?
             ORDER BY i.updated_at DESC, i.id DESC
             LIMIT ?"
        );
        $st->execute([$sinceSql, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $inventoryChanged[] = [
                'id'          => (int)$r['id'],
                'product_id'  => (int)$r['product_id'],
                'name'        => (string)$r['name'],
                'unit'        => (string)$r['unit'],
                'quantity'    => (float)$r['quantity'],
                'location'    => (string)$r['location'],
                'expiry_date' => (string)($r['expiry_date'] ?? ''),
                'updated_at'  => (string)$r['updated_at'],
            ];
        }
    } catch (Throwable $e) { /* minimal DB */ }

    $base = $todayIso !== null ? new DateTimeImmutable($todayIso) : new DateTimeImmutable('today');
    $cutoff = $base->modify('+' . $expiringDays . ' days')->format('Y-m-d');
    $expiringSoon = [];
    try {
        $st = $db->prepare(
            "SELECT i.id, i.product_id, p.name, p.unit, i.quantity, i.location, i.expiry_date
             FROM inventory i
             JOIN products p ON p.id = i.product_id
             WHERE i.quantity > 0
               AND COALESCE(p.is_medical, 0) = 0
               AND i.expiry_date IS NOT NULL
               AND TRIM(i.expiry_date) != ''
               AND SUBSTR(i.expiry_date, 1, 10) <= ?
             ORDER BY i.expiry_date ASC, p.name ASC
             LIMIT ?"
        );
        $st->execute([$cutoff, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $expiringSoon[] = [
                'id'          => (int)$r['id'],
                'product_id'  => (int)$r['product_id'],
                'name'        => (string)$r['name'],
                'unit'        => (string)$r['unit'],
                'quantity'    => (float)$r['quantity'],
                'location'    => (string)$r['location'],
                'expiry_date' => substr((string)$r['expiry_date'], 0, 10),
            ];
        }
    } catch (Throwable $e) { /* minimal DB */ }

    return [
        'success'           => true,
        'since'             => $sinceSql,
        'server_time'       => $nowUtc,
        'counts'            => [
            'transactions'      => count($transactions),
            'inventory_changed' => count($inventoryChanged),
            'expiring_soon'     => count($expiringSoon),
        ],
        'transactions'      => $transactions,
        'inventory_changed' => $inventoryChanged,
        'expiring_soon'     => $expiringSoon,
    ];
}

/**
 * Read or update household culinary substitutions (`GET/POST ?action=recipe_substitutions`).
 * Persists custom overrides atomically to `recipeCustomSubstitutionsPath()`.
 *
 * @param array<string,mixed> $payload
 * @return array<string,mixed>
 */
function recipeSubstitutionsApi(string $method, array $payload = []): array {
    $path = recipeCustomSubstitutionsPath();
    $custom = [];
    if (is_file($path)) {
        $decoded = json_decode((string)@file_get_contents($path), true);
        if (is_array($decoded)) {
            $custom = $decoded;
        }
    }

    if (strtoupper($method) !== 'POST') {
        $rules = recipeIntelligenceRules();
        return [
            'success'       => true,
            'substitutions' => $rules['substitutions'] ?? [],
            'custom'        => $custom,
        ];
    }

    $ingredient = mb_strtolower(trim((string)($payload['ingredient'] ?? '')), 'UTF-8');
    if ($ingredient === '' || mb_strlen($ingredient, 'UTF-8') > 80) {
        return ['success' => false, 'error' => 'invalid_ingredient'];
    }

    if (!empty($payload['remove'])) {
        unset($custom[$ingredient]);
    } else {
        $rawAlts = $payload['alternatives'] ?? null;
        if (!is_array($rawAlts) || !$rawAlts) {
            return ['success' => false, 'error' => 'missing_alternatives'];
        }
        $normalized = [];
        foreach (array_slice($rawAlts, 0, 10) as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $normalized[] = ['alt' => mb_strtolower(trim($entry), 'UTF-8'), 'ratio' => '1:1', 'note' => ''];
            } elseif (is_array($entry) && trim((string)($entry['alt'] ?? '')) !== '') {
                $normalized[] = [
                    'alt'   => mb_strtolower(trim((string)$entry['alt']), 'UTF-8'),
                    'ratio' => trim((string)($entry['ratio'] ?? '1:1')) ?: '1:1',
                    'note'  => mb_substr(trim((string)($entry['note'] ?? '')), 0, 160, 'UTF-8'),
                ];
            }
        }
        if (!$normalized) {
            return ['success' => false, 'error' => 'invalid_alternatives'];
        }
        $custom[$ingredient] = $normalized;
    }

    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $tmp = $path . '.tmp.' . getmypid() . '.' . uniqid('', true);
    $json = json_encode($custom, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        return ['success' => false, 'error' => 'write_failed'];
    }

    return [
        'success'    => true,
        'ingredient' => $ingredient,
        'custom'     => $custom,
    ];
}
