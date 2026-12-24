<?php
/**
 * EverShelf — Public Versioned REST API v1 (`api/lib/rest_v1.php`, Issue #106).
 *
 * Pure, testable router + Bearer auth for `/api/v1/*`:
 *   - GET   /api/v1/inventory
 *   - POST  /api/v1/inventory
 *   - PATCH /api/v1/inventory/{id}
 *   - GET   /api/v1/shopping
 *   - POST  /api/v1/shopping
 *   - GET   /api/v1/stats
 *
 * Authentication:
 *   Dedicated `API_KEY` in `.env` (separate from `SETTINGS_TOKEN` / `API_TOKEN`),
 *   validated via `Authorization: Bearer <key>` using constant-time `hash_equals()`.
 *   If `API_KEY` is not configured, returns 503 (never fails open).
 *
 * Error messages are localized via `evershelfTr()` across all 6 supported locales.
 */

require_once __DIR__ . '/i18n.php';

/**
 * Resolve preferred 2-letter locale from query param, Accept-Language header, or APP_LANG.
 */
function restV1ResolveLang(array $query = [], string $acceptLanguage = '', string $defaultLang = 'en'): string {
    $supported = ['en', 'it', 'de', 'es', 'fr', 'zh', 'pt'];
    $cand = strtolower(trim((string)($query['lang'] ?? '')));
    if (in_array($cand, $supported, true)) {
        return $cand;
    }
    if ($acceptLanguage !== '') {
        foreach (explode(',', $acceptLanguage) as $part) {
            $code = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
            if (in_array($code, $supported, true)) {
                return $code;
            }
        }
    }
    $def = strtolower(substr(trim($defaultLang), 0, 2));
    return in_array($def, $supported, true) ? $def : 'en';
}

/**
 * Extract the Bearer token from an Authorization header string.
 */
function restV1ExtractBearerToken(string $authHeader): string {
    if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $authHeader, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Validate Bearer authentication against the configured `API_KEY`.
 *
 * @return array{ok:bool,status:int,body?:array<string,mixed>}
 */
function restV1CheckAuth(string $configuredKey, string $authHeader, string $lang = 'en'): array {
    $configuredKey = trim($configuredKey);
    if ($configuredKey === '') {
        return [
            'ok'     => false,
            'status' => 503,
            'body'   => [
                'error'   => 'api_key_not_configured',
                'message' => evershelfTr('rest.api_key_not_configured', $lang),
            ],
        ];
    }
    $token = restV1ExtractBearerToken($authHeader);
    if ($token === '' || !hash_equals($configuredKey, $token)) {
        return [
            'ok'     => false,
            'status' => 401,
            'body'   => [
                'error'   => 'unauthorized',
                'message' => evershelfTr('rest.unauthorized', $lang),
            ],
        ];
    }
    return ['ok' => true, 'status' => 200];
}

/**
 * Build a standardized JSON error response envelope.
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1Error(int $status, string $code, string $lang, array $args = []): array {
    return [
        'status' => $status,
        'body'   => [
            'error'   => $code,
            'message' => evershelfTr('rest.' . $code, $lang, $args),
        ],
    ];
}

/**
 * Dispatch an already-authenticated `/api/v1/*` request.
 *
 * @param array<string,mixed> $query
 * @param array<string,mixed> $body
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1Dispatch(
    PDO $db,
    string $method,
    string $path,
    array $query = [],
    array $body = [],
    string $lang = 'en',
    ?string $todayIso = null
): array {
    $method = strtoupper(trim($method));
    $cleanPath = trim($path, "/ \t\n\r\0\x0B");

    // Root discovery (`GET /api/v1`)
    if ($cleanPath === '') {
        if ($method !== 'GET') {
            return restV1Error(405, 'method_not_allowed', $lang);
        }
        return [
            'status' => 200,
            'body'   => [
                'version'   => 'v1',
                'auth'      => 'Authorization: Bearer <API_KEY>',
                'spec'      => '/docs/openapi.yaml',
                'endpoints' => [
                    'GET /api/v1/inventory',
                    'POST /api/v1/inventory',
                    'PATCH /api/v1/inventory/{id}',
                    'GET /api/v1/shopping',
                    'POST /api/v1/shopping',
                    'GET /api/v1/stats',
                ],
            ],
        ];
    }

    // /api/v1/inventory
    if ($cleanPath === 'inventory') {
        if ($method === 'GET') {
            return restV1ListInventory($db, $query, $todayIso);
        }
        if ($method === 'POST') {
            return restV1AddInventory($db, $body, $lang);
        }
        return restV1Error(405, 'method_not_allowed', $lang);
    }

    // /api/v1/inventory/{id}
    if (preg_match('#^inventory/(\d+)$#', $cleanPath, $m)) {
        $invId = (int)$m[1];
        if ($method === 'PATCH') {
            return restV1PatchInventory($db, $invId, $body, $lang);
        }
        if ($method === 'GET') {
            return restV1GetInventoryItem($db, $invId, $lang);
        }
        return restV1Error(405, 'method_not_allowed', $lang);
    }

    // /api/v1/shopping
    if ($cleanPath === 'shopping') {
        if ($method === 'GET') {
            return restV1ListShopping($db);
        }
        if ($method === 'POST') {
            return restV1AddShopping($db, $body, $lang);
        }
        return restV1Error(405, 'method_not_allowed', $lang);
    }

    // /api/v1/stats
    if ($cleanPath === 'stats') {
        if ($method === 'GET') {
            return restV1GetStats($db, $todayIso);
        }
        return restV1Error(405, 'method_not_allowed', $lang);
    }

    return restV1Error(404, 'not_found', $lang);
}

/**
 * `GET /api/v1/inventory`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1ListInventory(PDO $db, array $query, ?string $todayIso = null): array {
    $location = trim((string)($query['location'] ?? ''));
    $category = mb_strtolower(trim((string)($query['category'] ?? '')), 'UTF-8');
    $q = mb_strtolower(trim((string)($query['q'] ?? '')), 'UTF-8');
    $expDaysRaw = trim((string)($query['expiring_within_days'] ?? ''));
    $expCutoff = null;
    if ($expDaysRaw !== '' && is_numeric($expDaysRaw) && (int)$expDaysRaw >= 0) {
        $base = $todayIso !== null ? new DateTimeImmutable($todayIso) : new DateTimeImmutable('today');
        $expCutoff = $base->modify('+' . (int)$expDaysRaw . ' days')->format('Y-m-d');
    }
    $compact = strtolower(trim((string)($query['fields'] ?? ''))) === 'compact';

    $sql = "
        SELECT i.id, i.product_id, p.name, p.brand, p.category, i.quantity, p.unit,
               i.location, i.expiry_date, i.opened_at, COALESCE(i.vacuum_sealed, 0) AS vacuum_sealed,
               i.added_at, i.updated_at
        FROM inventory i
        JOIN products p ON p.id = i.product_id
        WHERE i.quantity > 0
    ";
    $bind = [];
    if ($location !== '') {
        $sql .= ' AND i.location = ?';
        $bind[] = $location;
    }
    $sql .= ' ORDER BY p.name ASC, i.id ASC';

    $st = $db->prepare($sql);
    $st->execute($bind);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    foreach ($rows as $r) {
        if ($category !== '' && $category !== 'all') {
            if (mb_strtolower(trim((string)($r['category'] ?? '')), 'UTF-8') !== $category) {
                continue;
            }
        }
        if ($q !== '') {
            $hay = mb_strtolower(
                implode(' ', [(string)$r['name'], (string)($r['brand'] ?? ''), (string)($r['category'] ?? ''), (string)($r['location'] ?? '')]),
                'UTF-8'
            );
            if (!str_contains($hay, $q)) {
                continue;
            }
        }
        if ($expCutoff !== null) {
            $exp = substr(trim((string)($r['expiry_date'] ?? '')), 0, 10);
            if ($exp === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) || $exp > $expCutoff) {
                continue;
            }
        }

        $entry = [
            'id'          => (int)$r['id'],
            'product_id'  => (int)$r['product_id'],
            'name'        => (string)$r['name'],
            'brand'       => (string)($r['brand'] ?? ''),
            'category'    => (string)($r['category'] ?? ''),
            'quantity'    => (float)$r['quantity'],
            'unit'        => (string)($r['unit'] ?? ''),
            'location'    => (string)($r['location'] ?? ''),
            'expiry_date' => $r['expiry_date'] !== null ? (string)$r['expiry_date'] : null,
            'opened_at'   => $r['opened_at'] !== null ? (string)$r['opened_at'] : null,
        ];
        if (!$compact) {
            $entry['vacuum_sealed'] = (bool)$r['vacuum_sealed'];
            $entry['added_at'] = $r['added_at'] !== null ? (string)$r['added_at'] : null;
            $entry['updated_at'] = $r['updated_at'] !== null ? (string)$r['updated_at'] : null;
        }
        $items[] = $entry;
    }

    return [
        'status' => 200,
        'body'   => [
            'count' => count($items),
            'items' => $items,
        ],
    ];
}

/**
 * `GET /api/v1/inventory/{id}`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1GetInventoryItem(PDO $db, int $invId, string $lang): array {
    $st = $db->prepare(
        'SELECT i.id, i.product_id, p.name, p.brand, p.category, i.quantity, p.unit,
                i.location, i.expiry_date, i.opened_at, COALESCE(i.vacuum_sealed, 0) AS vacuum_sealed,
                i.added_at, i.updated_at
         FROM inventory i JOIN products p ON p.id = i.product_id
         WHERE i.id = ?'
    );
    $st->execute([$invId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return restV1Error(404, 'item_not_found', $lang);
    }
    return [
        'status' => 200,
        'body'   => [
            'item' => [
                'id'            => (int)$r['id'],
                'product_id'    => (int)$r['product_id'],
                'name'          => (string)$r['name'],
                'brand'         => (string)($r['brand'] ?? ''),
                'category'      => (string)($r['category'] ?? ''),
                'quantity'      => (float)$r['quantity'],
                'unit'          => (string)($r['unit'] ?? ''),
                'location'      => (string)($r['location'] ?? ''),
                'expiry_date'   => $r['expiry_date'] !== null ? (string)$r['expiry_date'] : null,
                'opened_at'     => $r['opened_at'] !== null ? (string)$r['opened_at'] : null,
                'vacuum_sealed' => (bool)$r['vacuum_sealed'],
                'added_at'      => $r['added_at'] !== null ? (string)$r['added_at'] : null,
                'updated_at'    => $r['updated_at'] !== null ? (string)$r['updated_at'] : null,
            ],
        ],
    ];
}

/**
 * `POST /api/v1/inventory`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1AddInventory(PDO $db, array $body, string $lang): array {
    $productId = (int)($body['product_id'] ?? 0);
    $name = trim((string)($body['name'] ?? ''));
    $qty = isset($body['quantity']) ? (float)$body['quantity'] : 1.0;
    $location = trim((string)($body['location'] ?? 'dispensa')) ?: 'dispensa';
    $expiry = trim((string)($body['expiry_date'] ?? ''));
    if ($expiry !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry)) {
        return restV1Error(400, 'invalid_payload', $lang);
    }
    $notes = trim((string)($body['notes'] ?? ''));

    if (($productId <= 0 && $name === '') || $qty <= 0) {
        return restV1Error(400, 'missing_fields', $lang);
    }

    $prod = null;
    if ($productId > 0) {
        $st = $db->prepare('SELECT id, name, unit FROM products WHERE id = ?');
        $st->execute([$productId]);
        $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } else {
        $st = $db->prepare('SELECT id, name, unit FROM products WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
        $st->execute([$name]);
        $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$prod) {
            $unit = trim((string)($body['unit'] ?? 'pz')) ?: 'pz';
            $cat = trim((string)($body['category'] ?? 'altro')) ?: 'altro';
            $brand = trim((string)($body['brand'] ?? ''));
            $ins = $db->prepare('INSERT INTO products (name, brand, category, unit, default_quantity) VALUES (?, ?, ?, ?, ?)');
            $ins->execute([$name, $brand, $cat, $unit, $qty]);
            $prod = ['id' => (int)$db->lastInsertId(), 'name' => $name, 'unit' => $unit];
        }
    }

    if (!$prod) {
        return restV1Error(404, 'product_not_found', $lang);
    }

    $pid = (int)$prod['id'];
    $slotStmt = $db->prepare(
        "SELECT id, quantity FROM inventory
         WHERE product_id = ? AND location = ? AND COALESCE(expiry_date, '') = ?
         LIMIT 1"
    );
    $slotStmt->execute([$pid, $location, $expiry]);
    $existing = $slotStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $newQty = round((float)$existing['quantity'] + $qty, 4);
        $db->prepare('UPDATE inventory SET quantity = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$newQty, (int)$existing['id']]);
        $invId = (int)$existing['id'];
        $merged = true;
    } else {
        $db->prepare('INSERT INTO inventory (product_id, location, quantity, expiry_date) VALUES (?, ?, ?, ?)')
            ->execute([$pid, $location, $qty, $expiry !== '' ? $expiry : null]);
        $invId = (int)$db->lastInsertId();
        $newQty = $qty;
        $merged = false;
    }

    try {
        $db->prepare("INSERT INTO transactions (product_id, type, quantity, location, notes) VALUES (?, 'in', ?, ?, ?)")
            ->execute([$pid, $qty, $location, $notes]);
    } catch (Throwable $e) { /* minimal schema */ }

    return [
        'status' => 201,
        'body'   => [
            'merged' => $merged,
            'item'   => [
                'id'          => $invId,
                'product_id'  => $pid,
                'name'        => (string)$prod['name'],
                'unit'        => (string)$prod['unit'],
                'quantity'    => $newQty,
                'location'    => $location,
                'expiry_date' => $expiry !== '' ? $expiry : null,
            ],
        ],
    ];
}

/**
 * `PATCH /api/v1/inventory/{id}`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1PatchInventory(PDO $db, int $invId, array $body, string $lang): array {
    $st = $db->prepare(
        'SELECT i.id, i.product_id, i.quantity, i.location, i.expiry_date, i.opened_at,
                COALESCE(i.vacuum_sealed, 0) AS vacuum_sealed, p.name, p.unit
         FROM inventory i JOIN products p ON p.id = i.product_id
         WHERE i.id = ?'
    );
    $st->execute([$invId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return restV1Error(404, 'item_not_found', $lang);
    }

    $sets = [];
    $bind = [];
    $qtyBefore = (float)$row['quantity'];
    $qtyAfter = $qtyBefore;
    $newLoc = (string)$row['location'];

    if (array_key_exists('quantity', $body)) {
        if (!is_numeric($body['quantity']) || (float)$body['quantity'] < 0) {
            return restV1Error(400, 'invalid_payload', $lang);
        }
        $qtyAfter = round((float)$body['quantity'], 4);
        $sets[] = 'quantity = ?';
        $bind[] = $qtyAfter;
    }
    if (array_key_exists('location', $body)) {
        $loc = trim((string)$body['location']);
        if ($loc === '') {
            return restV1Error(400, 'invalid_payload', $lang);
        }
        $newLoc = $loc;
        $sets[] = 'location = ?';
        $bind[] = $loc;
    }
    if (array_key_exists('expiry_date', $body)) {
        $exp = $body['expiry_date'] === null ? '' : trim((string)$body['expiry_date']);
        if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
            return restV1Error(400, 'invalid_payload', $lang);
        }
        $sets[] = 'expiry_date = ?';
        $bind[] = $exp !== '' ? $exp : null;
    }
    if (array_key_exists('vacuum_sealed', $body)) {
        $sets[] = 'vacuum_sealed = ?';
        $bind[] = !empty($body['vacuum_sealed']) ? 1 : 0;
    }
    if (array_key_exists('opened_at', $body)) {
        $opened = $body['opened_at'] === null ? null : trim((string)$body['opened_at']);
        $sets[] = 'opened_at = ?';
        $bind[] = ($opened !== null && $opened !== '') ? $opened : null;
    }

    if (!$sets) {
        return restV1Error(400, 'no_changes', $lang);
    }

    $sets[] = 'updated_at = CURRENT_TIMESTAMP';
    $bind[] = $invId;
    $db->prepare('UPDATE inventory SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($bind);

    $delta = round($qtyAfter - $qtyBefore, 4);
    if ($delta != 0.0) {
        try {
            $txType = $delta > 0 ? 'in' : 'out';
            $notes = trim((string)($body['notes'] ?? ''));
            $db->prepare('INSERT INTO transactions (product_id, type, quantity, location, notes) VALUES (?, ?, ?, ?, ?)')
                ->execute([(int)$row['product_id'], $txType, abs($delta), $newLoc, $notes]);
        } catch (Throwable $e) { /* minimal schema */ }
    }

    return restV1GetInventoryItem($db, $invId, $lang);
}

/**
 * `GET /api/v1/shopping`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1ListShopping(PDO $db): array {
    $rows = [];
    try {
        $st = $db->query('SELECT rowid AS id, name, raw_name, specification, added_at FROM shopping_list ORDER BY sort_order ASC, added_at ASC');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id'            => (int)$r['id'],
                'name'          => (string)($r['name'] ?? ''),
                'raw_name'      => (string)($r['raw_name'] ?? ''),
                'specification' => (string)($r['specification'] ?? ''),
                'added_at'      => $r['added_at'] !== null ? (string)$r['added_at'] : null,
            ];
        }
    } catch (Throwable $e) { /* optional table */ }

    return [
        'status' => 200,
        'body'   => [
            'count' => count($rows),
            'items' => $rows,
        ],
    ];
}

/**
 * `POST /api/v1/shopping`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1AddShopping(PDO $db, array $body, string $lang): array {
    $name = trim((string)($body['name'] ?? ''));
    if ($name === '') {
        return restV1Error(400, 'missing_fields', $lang);
    }
    $rawName = trim((string)($body['raw_name'] ?? $name)) ?: $name;
    $spec = trim((string)($body['specification'] ?? ''));

    $chk = $db->prepare('SELECT rowid AS id FROM shopping_list WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
    $chk->execute([$name]);
    $existingId = $chk->fetchColumn();
    if ($existingId !== false) {
        return [
            'status' => 200,
            'body'   => [
                'created' => false,
                'item'    => ['id' => (int)$existingId, 'name' => $name, 'specification' => $spec],
            ],
        ];
    }

    $db->prepare('INSERT OR IGNORE INTO shopping_list (name, raw_name, specification) VALUES (?, ?, ?)')
        ->execute([$name, $rawName, $spec]);

    return [
        'status' => 201,
        'body'   => [
            'created' => true,
            'item'    => [
                'id'            => (int)$db->lastInsertId(),
                'name'          => $name,
                'specification' => $spec,
            ],
        ],
    ];
}

/**
 * `GET /api/v1/stats`
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function restV1GetStats(PDO $db, ?string $todayIso = null): array {
    $base = $todayIso !== null ? new DateTimeImmutable($todayIso) : new DateTimeImmutable('today');
    $today = $base->format('Y-m-d');
    $soon7 = $base->modify('+7 days')->format('Y-m-d');

    $totalProducts = (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn();
    $activeRows = (int)$db->query('SELECT COUNT(*) FROM inventory WHERE quantity > 0')->fetchColumn();

    $byLocation = [];
    foreach ($db->query('SELECT location, COUNT(*) AS cnt FROM inventory WHERE quantity > 0 GROUP BY location ORDER BY cnt DESC')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $byLocation[(string)$r['location']] = (int)$r['cnt'];
    }

    $expStmt = $db->prepare(
        "SELECT
            SUM(CASE WHEN SUBSTR(expiry_date, 1, 10) < ? THEN 1 ELSE 0 END) AS expired,
            SUM(CASE WHEN SUBSTR(expiry_date, 1, 10) >= ? AND SUBSTR(expiry_date, 1, 10) <= ? THEN 1 ELSE 0 END) AS expiring_7d
         FROM inventory
         WHERE quantity > 0 AND expiry_date IS NOT NULL AND TRIM(expiry_date) != ''"
    );
    $expStmt->execute([$today, $today, $soon7]);
    $expRow = $expStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $shoppingCount = 0;
    try {
        $shoppingCount = (int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();
    } catch (Throwable $e) { /* optional */ }

    $txCounts = ['in' => 0, 'out' => 0, 'waste' => 0];
    try {
        $since30 = $base->modify('-30 days')->format('Y-m-d') . ' 00:00:00';
        $txStmt = $db->prepare(
            'SELECT type, COUNT(*) AS cnt FROM transactions
             WHERE COALESCE(undone, 0) = 0 AND created_at >= ?
             GROUP BY type'
        );
        $txStmt->execute([$since30]);
        foreach ($txStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
            $t = (string)$tr['type'];
            if (array_key_exists($t, $txCounts)) {
                $txCounts[$t] = (int)$tr['cnt'];
            }
        }
    } catch (Throwable $e) { /* optional */ }

    return [
        'status' => 200,
        'body'   => [
            'as_of'             => $today,
            'total_products'    => $totalProducts,
            'active_inventory'  => $activeRows,
            'expired'           => (int)($expRow['expired'] ?? 0),
            'expiring_within_7d'=> (int)($expRow['expiring_7d'] ?? 0),
            'shopping_count'    => $shoppingCount,
            'by_location'       => $byLocation,
            'transactions_30d'  => $txCounts,
        ],
    ];
}
