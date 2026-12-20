<?php
/**
 * EverShelf — Disposable sidecar SQLite catalog for Mealie recipes.
 *
 * Lives in `data/mealie_index.db` (completely separate from `evershelf.db`) so
 * the household's pantry database stays 100% schema-identical to upstream.
 * Mealie remains the single source of truth; deleting `data/mealie_index.db`
 * simply triggers a clean rebuild from `data/mealie_cache.json` or Mealie.
 *
 * Concurrency guarantees:
 *   - WAL journal mode + 5 s busy_timeout (no `database is locked` on reads).
 *   - Non-blocking `flock(LOCK_EX | LOCK_NB)` on `data/mealie_sync.lock` prevents
 *     overlapping syncs (cron + manual Sync button).
 *   - Short transactions (batches of 50 recipes) keep readers unblocked and
 *     prevent half-written recipes from ever being visible.
 *   - Strictly one-way DB rule: this module never writes to `evershelf.db`.
 */

if (!defined('MEALIE_INDEX_SCHEMA_VERSION')) {
    define('MEALIE_INDEX_SCHEMA_VERSION', '3');
}

function mealieIndexPath(): string {
    $override = getenv('EVERSHELF_MEALIE_INDEX_PATH');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $root = defined('EVERSHELF_ROOT') ? EVERSHELF_ROOT : dirname(__DIR__, 2);
    return $root . '/data/mealie_index.db';
}

function mealieIndexLockPath(string $name): string {
    return dirname(mealieIndexPath()) . '/' . $name;
}

/**
 * Open and initialize the disposable sidecar SQLite index.
 * Re-creates tables automatically if the file is missing or schema_version changed.
 */
function mealieIndexDb(): PDO {
    static $conns = [];
    $path = mealieIndexPath();
    if (isset($conns[$path])) {
        return $conns[$path];
    }

    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $openAndPrep = static function (string $dbPath): PDO {
        $p = new PDO('sqlite:' . $dbPath);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $p->exec('PRAGMA journal_mode = WAL');
        $p->exec('PRAGMA synchronous = NORMAL');
        $p->exec('PRAGMA busy_timeout = 5000');
        $p->exec('PRAGMA foreign_keys = ON');
        $p->exec(
            'CREATE TABLE IF NOT EXISTS meta (
                key   TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )'
        );
        return $p;
    };

    try {
        $pdo = $openAndPrep($path);
    } catch (PDOException $e) {
        // Disposable cache: if a power loss ever corrupted mealie_index.db,
        // unlink and recreate cleanly under the index lock.
        $healLock = @fopen(mealieIndexLockPath('mealie_index.lock'), 'c');
        if ($healLock) {
            flock($healLock, LOCK_EX);
        }
        try {
            @unlink($path);
            @unlink($path . '-wal');
            @unlink($path . '-shm');
            $pdo = $openAndPrep($path);
        } finally {
            if ($healLock) {
                flock($healLock, LOCK_UN);
                fclose($healLock);
            }
        }
    }

    $curVer = (string)($pdo->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn() ?: '');
    if ($curVer !== MEALIE_INDEX_SCHEMA_VERSION) {
        // Guard DDL init with a blocking file lock + double-check so two concurrent
        // first requests never race DROP TABLE / CREATE TABLE against each other.
        $ddlLock = @fopen(mealieIndexLockPath('mealie_index.lock'), 'c');
        if ($ddlLock) {
            flock($ddlLock, LOCK_EX);
        }
        try {
            $curVer = (string)($pdo->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn() ?: '');
            if ($curVer !== MEALIE_INDEX_SCHEMA_VERSION) {
                $pdo->exec('BEGIN IMMEDIATE');
                $pdo->exec('DROP TABLE IF EXISTS mealie_recipes_fts');
                $pdo->exec('DROP TABLE IF EXISTS mealie_recipe_scores');
                $pdo->exec('DROP TABLE IF EXISTS mealie_recipe_facets');
                $pdo->exec('DROP TABLE IF EXISTS mealie_recipe_ingredients');
                $pdo->exec('DROP TABLE IF EXISTS mealie_recipes');
                $pdo->exec('DROP TABLE IF EXISTS pantry_food_matches');

                $pdo->exec(
                    'CREATE TABLE mealie_recipes (
                        slug              TEXT PRIMARY KEY,
                        mealie_id         TEXT NOT NULL DEFAULT "",
                        title             TEXT NOT NULL,
                        description       TEXT NOT NULL DEFAULT "",
                        servings          INTEGER NOT NULL DEFAULT 4,
                        prep_minutes      INTEGER,
                        total_minutes     INTEGER,
                        image_token       TEXT NOT NULL DEFAULT "",
                        categories_json   TEXT NOT NULL DEFAULT "[]",
                        tags_json         TEXT NOT NULL DEFAULT "[]",
                        steps_json        TEXT NOT NULL DEFAULT "[]",
                        non_staple_count  INTEGER NOT NULL DEFAULT 0,
                        mealie_updated_at TEXT NOT NULL DEFAULT "",
                        synced_at         DATETIME DEFAULT CURRENT_TIMESTAMP
                    )'
                );
                $pdo->exec('CREATE INDEX idx_mr_total_min ON mealie_recipes(total_minutes)');
                $pdo->exec('CREATE INDEX idx_mr_title ON mealie_recipes(title COLLATE NOCASE)');

                $pdo->exec(
                    'CREATE TABLE mealie_recipe_ingredients (
                        id             INTEGER PRIMARY KEY AUTOINCREMENT,
                        recipe_slug    TEXT NOT NULL REFERENCES mealie_recipes(slug) ON DELETE CASCADE,
                        position       INTEGER NOT NULL,
                        food_name      TEXT NOT NULL,
                        food_norm      TEXT NOT NULL,
                        qty            TEXT NOT NULL DEFAULT "",
                        unit           TEXT NOT NULL DEFAULT "",
                        raw_line       TEXT NOT NULL DEFAULT "",
                        is_free_staple INTEGER NOT NULL DEFAULT 0
                    )'
                );
                $pdo->exec('CREATE INDEX idx_mri_slug ON mealie_recipe_ingredients(recipe_slug)');
                $pdo->exec('CREATE INDEX idx_mri_food ON mealie_recipe_ingredients(food_norm)');

                $pdo->exec(
                    'CREATE TABLE mealie_recipe_facets (
                        recipe_slug TEXT NOT NULL REFERENCES mealie_recipes(slug) ON DELETE CASCADE,
                        kind        TEXT NOT NULL,
                        name        TEXT NOT NULL,
                        name_norm   TEXT NOT NULL,
                        PRIMARY KEY (recipe_slug, kind, name_norm)
                    )'
                );
                $pdo->exec('CREATE INDEX idx_mrf_lookup ON mealie_recipe_facets(kind, name_norm, recipe_slug)');

                $pdo->exec(
                    'CREATE VIRTUAL TABLE mealie_recipes_fts USING fts5(
                        slug UNINDEXED,
                        title,
                        description,
                        tags,
                        ingredients_text
                    )'
                );

                $pdo->exec(
                    'CREATE TABLE pantry_food_matches (
                        food_norm      TEXT PRIMARY KEY,
                        product_id     INTEGER,
                        product_name   TEXT NOT NULL DEFAULT "",
                        score          INTEGER NOT NULL DEFAULT 0,
                        expiring_soon  INTEGER NOT NULL DEFAULT 0,
                        alt_product_id INTEGER,
                        alt_product    TEXT NOT NULL DEFAULT "",
                        alt_ratio      TEXT NOT NULL DEFAULT "",
                        alt_note       TEXT NOT NULL DEFAULT ""
                    )'
                );

                $pdo->exec(
                    'CREATE TABLE mealie_recipe_scores (
                        recipe_slug   TEXT PRIMARY KEY REFERENCES mealie_recipes(slug) ON DELETE CASCADE,
                        matched_ing   INTEGER NOT NULL DEFAULT 0,
                        missing_ing   INTEGER NOT NULL DEFAULT 0,
                        alt_ing       INTEGER NOT NULL DEFAULT 0,
                        expiring_hits INTEGER NOT NULL DEFAULT 0
                    )'
                );
                $pdo->exec('CREATE INDEX idx_mrs_missing ON mealie_recipe_scores(missing_ing, alt_ing, matched_ing)');

                $stmt = $pdo->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)');
                $stmt->execute(['schema_version', MEALIE_INDEX_SCHEMA_VERSION]);
                $pdo->exec('COMMIT');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        } finally {
            if ($ddlLock) {
                flock($ddlLock, LOCK_UN);
                fclose($ddlLock);
            }
        }
    }

    $conns[$path] = $pdo;
    return $pdo;
}

function mealieIndexMetaGet(PDO $idx, string $key, string $default = ''): string {
    $st = $idx->prepare('SELECT value FROM meta WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function mealieIndexMetaSet(PDO $idx, string $key, string $value): void {
    $st = $idx->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)');
    $st->execute([$key, $value]);
}

/**
 * Parse ISO-8601 ("PT1H25M", "PT30M") or free-text ("45 min", "1 hr 15 min") duration into minutes.
 */
function mealieIndexParseDurationMinutes(?string $raw): ?int {
    if ($raw === null) {
        return null;
    }
    $s = trim($raw);
    if ($s === '') {
        return null;
    }
    if (preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/i', $s, $m)) {
        $days = (int)($m[1] ?? 0);
        $hrs  = (int)($m[2] ?? 0);
        $mins = (int)($m[3] ?? 0);
        $secs = (int)($m[4] ?? 0);
        $total = $days * 1440 + $hrs * 60 + $mins + ($secs >= 30 ? 1 : 0);
        return $total > 0 ? $total : null;
    }
    $total = 0;
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:h|hr|hrs|hour|hours|ore|ora|std|heures?)\b/i', $s, $hm)) {
        $total += (int)round((float)str_replace(',', '.', $hm[1]) * 60);
    }
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:m|min|mins|minute|minutes|minuti|minuten)\b/i', $s, $mm)) {
        $total += (int)round((float)str_replace(',', '.', $mm[1]));
    }
    if ($total > 0) {
        return $total;
    }
    if (ctype_digit($s) && (int)$s > 0 && (int)$s <= 1440) {
        return (int)$s;
    }
    return null;
}

/**
 * Extract structured ingredient name (prefers Mealie's food.name when raw data is present).
 */
function mealieIndexExtractFoodName(array $ing): string {
    $food = isset($ing['food']) && is_array($ing['food']) ? trim((string)($ing['food']['name'] ?? '')) : '';
    $name = trim((string)($ing['name'] ?? ''));
    $fallback = $food !== '' ? $food : ($name !== '' ? $name : trim((string)($ing['display'] ?? $ing['raw'] ?? $ing['note'] ?? '')));
    if ($fallback === '') {
        return '';
    }
    // Mealie left the line unparsed (no food): the line still carries the measure
    // («400 g Gnocco», «200 ml Latte di Montagna (Mila)») — the food word is what the
    // pantry matcher and the sheet need (`mealieIngredientLineName()`).
    return function_exists('mealieIngredientLineName') ? mealieIngredientLineName($fallback) : $fallback;
}

/**
 * Extract string labels from Mealie's category/tag arrays.
 * @return list<string>
 */
function mealieIndexExtractLabels($items): array {
    if (!is_array($items)) {
        return [];
    }
    $out = [];
    foreach ($items as $it) {
        $lbl = is_array($it) ? trim((string)($it['name'] ?? $it['slug'] ?? '')) : trim((string)$it);
        if ($lbl !== '') {
            $out[] = $lbl;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Upsert one normalized recipe into `mealie_recipes`, `mealie_recipe_ingredients`,
 * and `mealie_recipes_fts`. Caller owns the transaction.
 */
function mealieIndexUpsertRecipe(PDO $idx, array $recipe, array $raw = []): void {
    $slug = trim((string)($recipe['mealie_slug'] ?? $raw['slug'] ?? $recipe['slug'] ?? ''));
    if ($slug === '') {
        return;
    }
    $mealieId    = trim((string)($recipe['mealie_id'] ?? $raw['id'] ?? ''));
    $title       = trim((string)($recipe['title'] ?? $raw['name'] ?? $slug));
    $description = trim((string)($recipe['description'] ?? $raw['description'] ?? ''));
    $servings    = max(1, (int)($recipe['servings'] ?? $raw['recipeYieldQuantity'] ?? $raw['recipeYield'] ?? 4));
    $prepMin     = mealieIndexParseDurationMinutes((string)($recipe['prep_time'] ?? $raw['prepTime'] ?? ''));
    $totalMin    = mealieIndexParseDurationMinutes((string)($recipe['total_time'] ?? $raw['totalTime'] ?? $raw['performTime'] ?? ''));
    $imageToken  = trim((string)($raw['image'] ?? $recipe['image'] ?? ''));
    $categories  = mealieIndexExtractLabels($raw['recipeCategory'] ?? $recipe['categories'] ?? []);
    $tags        = mealieIndexExtractLabels($raw['tags'] ?? $recipe['tags'] ?? []);
    $updatedAt   = trim((string)($raw['updatedAt'] ?? $recipe['updated_at'] ?? ''));

    $steps = [];
    foreach ($recipe['steps'] ?? ($raw['recipeInstructions'] ?? []) as $st) {
        $txt = is_array($st) ? trim((string)($st['text'] ?? '')) : trim((string)$st);
        if ($txt !== '') {
            $steps[] = $txt;
        }
    }

    // Prefer raw Mealie recipeIngredient[] when available so food.name is always authoritative
    $rawIngs = is_array($raw['recipeIngredient'] ?? null) && !empty($raw['recipeIngredient'])
        ? $raw['recipeIngredient']
        : ($recipe['ingredients'] ?? []);

    $ingRows = [];
    $ingTexts = [];
    $nonStapleCount = 0;
    $pos = 0;
    foreach ($rawIngs as $ing) {
        if (!is_array($ing)) {
            continue;
        }
        $foodName = mealieIndexExtractFoodName($ing);
        if ($foodName === '') {
            continue;
        }
        $foodNorm = mb_strtolower($foodName);
        $isFree = (function_exists('recipeIsFreeStaple') && recipeIsFreeStaple($foodName)) ? 1 : 0;
        if (!$isFree) {
            $nonStapleCount++;
        }
        $qty = '';
        if (isset($ing['quantity']) && $ing['quantity'] !== null && $ing['quantity'] !== '') {
            $qty = (string)$ing['quantity'];
        } elseif (isset($ing['qty']) && $ing['qty'] !== null && $ing['qty'] !== '') {
            $qty = (string)$ing['qty'];
        }
        $unit = '';
        if (isset($ing['unit'])) {
            $unit = is_array($ing['unit']) ? trim((string)($ing['unit']['name'] ?? '')) : trim((string)$ing['unit']);
        }
        $rawLine = trim((string)($ing['display'] ?? $ing['raw'] ?? $ing['note'] ?? $foodName));
        $ingRows[] = [
            $slug, $pos++, $foodName, $foodNorm, $qty, $unit, $rawLine, $isFree,
        ];
        $ingTexts[] = $foodName;
    }

    $upsertRec = $idx->prepare(
        'INSERT INTO mealie_recipes (
            slug, mealie_id, title, description, servings, prep_minutes, total_minutes,
            image_token, categories_json, tags_json, steps_json, non_staple_count,
            mealie_updated_at, synced_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
        ON CONFLICT(slug) DO UPDATE SET
            mealie_id = excluded.mealie_id,
            title = excluded.title,
            description = excluded.description,
            servings = excluded.servings,
            prep_minutes = excluded.prep_minutes,
            total_minutes = excluded.total_minutes,
            image_token = excluded.image_token,
            categories_json = excluded.categories_json,
            tags_json = excluded.tags_json,
            steps_json = excluded.steps_json,
            non_staple_count = excluded.non_staple_count,
            mealie_updated_at = excluded.mealie_updated_at,
            synced_at = CURRENT_TIMESTAMP'
    );
    $upsertRec->execute([
        $slug, $mealieId, $title, $description, $servings, $prepMin, $totalMin,
        $imageToken,
        json_encode($categories, JSON_UNESCAPED_UNICODE),
        json_encode($tags, JSON_UNESCAPED_UNICODE),
        json_encode($steps, JSON_UNESCAPED_UNICODE),
        $nonStapleCount,
        $updatedAt,
    ]);

    $idx->prepare('DELETE FROM mealie_recipe_ingredients WHERE recipe_slug = ?')->execute([$slug]);
    if ($ingRows) {
        $insIng = $idx->prepare(
            'INSERT INTO mealie_recipe_ingredients
                (recipe_slug, position, food_name, food_norm, qty, unit, raw_line, is_free_staple)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($ingRows as $row) {
            $insIng->execute($row);
        }
    }

    $idx->prepare('DELETE FROM mealie_recipe_facets WHERE recipe_slug = ?')->execute([$slug]);
    if ($categories || $tags) {
        $insFacet = $idx->prepare(
            'INSERT OR IGNORE INTO mealie_recipe_facets (recipe_slug, kind, name, name_norm)
             VALUES (?, ?, ?, ?)'
        );
        foreach ($categories as $c) {
            $label = trim((string)$c);
            $norm = mb_strtolower($label, 'UTF-8');
            if ($norm !== '') {
                $insFacet->execute([$slug, 'category', $label, $norm]);
            }
        }
        foreach ($tags as $t) {
            $label = trim((string)$t);
            $norm = mb_strtolower($label, 'UTF-8');
            if ($norm !== '') {
                $insFacet->execute([$slug, 'tag', $label, $norm]);
            }
        }
    }

    $idx->prepare('DELETE FROM mealie_recipes_fts WHERE slug = ?')->execute([$slug]);
    $idx->prepare(
        'INSERT INTO mealie_recipes_fts (slug, title, description, tags, ingredients_text)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([
        $slug,
        $title,
        $description,
        implode(' ', array_merge($categories, $tags)),
        implode(' ', $ingTexts),
    ]);
}

/**
 * One-time zero-network migration from legacy `data/mealie_cache.json`.
 * Commits in batches of 50 recipes so live readers are never blocked.
 */
function mealieIndexImportFromLegacyCache(?string $cachePath = null): array {
    $t0 = microtime(true);
    $path = $cachePath ?? (function_exists('mealieCachePath') ? mealieCachePath() : (dirname(mealieIndexPath()) . '/mealie_cache.json'));
    if (!is_file($path)) {
        return ['success' => false, 'error' => 'legacy_cache_missing', 'imported' => 0];
    }

    $lockFp = @fopen(mealieIndexLockPath('mealie_sync.lock'), 'c');
    if ($lockFp) {
        // Blocking lock for initial legacy import so a second concurrent request
        // waits for the full import instead of querying a half-populated table.
        flock($lockFp, LOCK_EX);
    }

    try {
        $idx = mealieIndexDb();
        if (mealieIndexMetaGet($idx, 'import_complete') === '1'
            && (int)$idx->query('SELECT COUNT(*) FROM mealie_recipes')->fetchColumn() > 0) {
            return ['success' => true, 'already_imported' => true, 'imported' => 0];
        }
        // Large mealie_cache.json files (50-100 MB) need extra decode headroom on first-time migration.
        if (function_exists('ini_set')) {
            @ini_set('memory_limit', '512M');
        }
        $rawJson = @file_get_contents($path);
        $decoded = is_string($rawJson) ? json_decode($rawJson, true) : null;
        unset($rawJson);
        if (!is_array($decoded) || !is_array($decoded['recipes'] ?? null)) {
            return ['success' => false, 'error' => 'invalid_legacy_cache', 'imported' => 0];
        }

        $entries = $decoded['recipes'];
        $imported = 0;
        $batch = 0;
        $idx->beginTransaction();
        foreach ($entries as $slug => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rec = is_array($entry['recipe'] ?? null) ? $entry['recipe'] : $entry;
            $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
            if (empty($rec['mealie_slug']) && is_string($slug)) {
                $rec['mealie_slug'] = $slug;
            }
            mealieIndexUpsertRecipe($idx, $rec, $raw);
            $imported++;
            if (++$batch >= 50) {
                $idx->commit();
                $idx->beginTransaction();
                $batch = 0;
            }
        }
        $syncedAt = (string)($decoded['synced_at'] ?? time());
        mealieIndexMetaSet($idx, 'last_synced_at', $syncedAt);
        mealieIndexMetaSet($idx, 'import_complete', '1');
        mealieIndexMetaSet($idx, 'pantry_fingerprint', '');
        $idx->commit();

        return [
            'success'     => true,
            'imported'    => $imported,
            'duration_ms' => (int)round((microtime(true) - $t0) * 1000),
        ];
    } catch (Throwable $e) {
        if (isset($idx) && $idx->inTransaction()) {
            $idx->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage(), 'imported' => 0];
    } finally {
        if ($lockFp) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }
}

/**
 * Incremental Mealie sync: fetches summary list (slug + updatedAt), only pulls
 * full recipe details for new/changed slugs, and prunes deleted slugs.
 */
function mealieIndexSyncIncremental(bool $force = false): array {
    $t0 = microtime(true);
    if (!function_exists('mealieConfigured') || !mealieConfigured()) {
        return ['success' => false, 'error' => 'mealie_not_configured'];
    }

    $lockFp = @fopen(mealieIndexLockPath('mealie_sync.lock'), 'c');
    if ($lockFp && !flock($lockFp, LOCK_EX | LOCK_NB)) {
        fclose($lockFp);
        return ['success' => true, 'already_running' => true];
    }

    try {
        $idx = mealieIndexDb();
        $existing = [];
        foreach ($idx->query('SELECT slug, mealie_updated_at FROM mealie_recipes') as $row) {
            $existing[(string)$row['slug']] = (string)$row['mealie_updated_at'];
        }

        // 1. Paginate lightweight recipe summaries from Mealie
        $remote = [];
        $page = 1;
        $perPage = 100;
        while ($page <= 200) {
            $res = mealieRequest('GET', "/recipes?perPage={$perPage}&page={$page}");
            if (empty($res['success'])) {
                return ['success' => false, 'error' => $res['error'] ?? 'mealie_unavailable'];
            }
            $items = $res['data']['items'] ?? $res['data'] ?? [];
            if (!is_array($items) || empty($items)) {
                break;
            }
            foreach ($items as $item) {
                $slug = trim((string)($item['slug'] ?? ''));
                if ($slug !== '') {
                    $remote[$slug] = trim((string)($item['updatedAt'] ?? ''));
                }
            }
            $totalPages = (int)($res['data']['total_pages'] ?? 0);
            if ($totalPages > 0 ? $page >= $totalPages : count($items) < $perPage) {
                break;
            }
            $page++;
        }

        // 2. Determine added, updated, deleted
        $toFetch = [];
        $added = 0;
        $updated = 0;
        $unchanged = 0;
        foreach ($remote as $slug => $updatedAt) {
            if (!array_key_exists($slug, $existing)) {
                $toFetch[] = $slug;
                $added++;
            } elseif ($force || $updatedAt === '' || $existing[$slug] !== $updatedAt) {
                $toFetch[] = $slug;
                $updated++;
            } else {
                $unchanged++;
            }
        }
        $toDelete = array_values(array_diff(array_keys($existing), array_keys($remote)));

        // 3. Apply deletions in one transaction
        if ($toDelete) {
            $idx->beginTransaction();
            $delRec = $idx->prepare('DELETE FROM mealie_recipes WHERE slug = ?');
            $delFts = $idx->prepare('DELETE FROM mealie_recipes_fts WHERE slug = ?');
            foreach ($toDelete as $slug) {
                $delRec->execute([$slug]);
                $delFts->execute([$slug]);
            }
            $idx->commit();
        }

        // 4. Fetch & upsert only new/changed slugs in batches of 25
        $fetched = 0;
        $batch = 0;
        if ($toFetch) {
            $idx->beginTransaction();
            foreach ($toFetch as $slug) {
                $detail = mealieRequest('GET', '/recipes/' . rawurlencode($slug));
                if (empty($detail['success']) || !is_array($detail['data'] ?? null)) {
                    continue;
                }
                $raw = $detail['data'];
                $norm = function_exists('mealieNormalizeRecipe') ? mealieNormalizeRecipe($raw) : $raw;
                mealieIndexUpsertRecipe($idx, $norm, $raw);
                $fetched++;
                if (++$batch >= 25) {
                    $idx->commit();
                    $idx->beginTransaction();
                    $batch = 0;
                }
            }
            $idx->commit();
        }

        mealieIndexMetaSet($idx, 'last_synced_at', (string)time());
        mealieIndexMetaSet($idx, 'import_complete', '1');
        if ($fetched > 0 || !empty($toDelete)) {
            mealieIndexMetaSet($idx, 'pantry_fingerprint', '');
        }

        return [
            'success'     => true,
            'count'       => count($remote),
            'total'       => count($remote),
            'added'       => $added,
            'updated'     => $updated,
            'deleted'     => count($toDelete),
            'unchanged'   => $unchanged,
            'duration_ms' => (int)round((microtime(true) - $t0) * 1000),
        ];
    } catch (Throwable $e) {
        if (isset($idx) && $idx->inTransaction()) {
            $idx->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage()];
    } finally {
        if ($lockFp) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }
}

/**
 * Ensure the sidecar SQLite index is ready; auto-imports from legacy
 * `mealie_cache.json` once if the index is currently empty.
 */
function mealieIndexEnsurePopulated(): PDO {
    $idx = mealieIndexDb();
    $count = (int)$idx->query('SELECT COUNT(*) FROM mealie_recipes')->fetchColumn();
    if ($count === 0) {
        mealieIndexImportFromLegacyCache();
    }
    return $idx;
}
