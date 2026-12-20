<?php
/**
 * EverShelf — Phase 3: Materialized Pantry Coverage, Paginated Recipe Catalog API,
 * Detail Enrichment (with Phase 5 tiers), and Atomic Thumbnail Proxy.
 *
 * Concurrency & upgrade guarantees:
 *   - Stateless pantry fingerprint on `evershelf.db` (zero schema changes).
 *   - Fingerprint is captured BEFORE reading pantry rows (prevents stale stamps).
 *   - Double-checked `flock(LOCK_EX)` on `data/mealie_index.lock` prevents
 *     thundering-herd rebuilds on `pantry_food_matches`.
 *   - Strict one-way DB rule: all `evershelf.db` reads complete before any
 *     write transaction on `data/mealie_index.db`.
 *   - `mealie_image` uses atomic temp-file + `rename()` so concurrent fetches
 *     never produce truncated/corrupt WebP cache files.
 */

require_once __DIR__ . '/mealie_index.php';
if (is_file(__DIR__ . '/recipe_substitutions.php')) {
    require_once __DIR__ . '/recipe_substitutions.php';
}

/**
 * Stateless pantry fingerprint (1 ms read-only query on evershelf.db).
 * Changes whenever stock quantities, product names, or app language change.
 */
function recipeCatalogPantryFingerprint(PDO $db, ?PDO $idx = null): string {
    $invRow = $db->query(
        "SELECT COUNT(*) AS c, COALESCE(MAX(updated_at), '') AS m, COALESCE(ROUND(SUM(quantity), 2), 0) AS s
         FROM inventory WHERE quantity > 0"
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $prodRow = $db->query(
        "SELECT COUNT(*) AS c, COALESCE(MAX(updated_at), '') AS m FROM products"
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $lang = function_exists('env') ? strtolower(trim((string)env('APP_LANG', 'it'))) : 'en';
    $customSubMtime = (function_exists('recipeCustomSubstitutionsPath') && is_file(recipeCustomSubstitutionsPath()))
        ? (string)filemtime(recipeCustomSubstitutionsPath()) : '0';
    $recipeStamp = '';
    if ($idx !== null) {
        $rc = (int)$idx->query('SELECT COUNT(*) FROM mealie_recipes')->fetchColumn();
        $ls = mealieIndexMetaGet($idx, 'last_synced_at', '0');
        $recipeStamp = $rc . ':' . $ls;
    }

    return implode('|', [
        $lang,
        (string)($invRow['c'] ?? 0),
        (string)($invRow['m'] ?? ''),
        (string)($invRow['s'] ?? 0),
        (string)($prodRow['c'] ?? 0),
        (string)($prodRow['m'] ?? ''),
        $customSubMtime,
        $recipeStamp,
    ]);
}

/**
 * Load deduplicated, non-depleted stocked products from `evershelf.db` (read-only).
 * Returns map keyed by product_id with name, location, total quantity, unit, and expiring_soon flag.
 *
 * @return array<int,array{product_id:int,name:string,location:string,quantity:float,unit:string,expiring_soon:int}>
 */
function recipeCatalogLoadStockedProducts(PDO $db): array {
    $hasHelper = function_exists('recipeFetchPantryItems');
    $items = $hasHelper ? recipeFetchPantryItems($db) : [];
    if (!$hasHelper) {
        // A caller that loaded this lib without api/index.php (a CLI script, a cron) has no
        // recipeFetchPantryItems(): reading an empty pantry there wrote an EMPTY
        // pantry_food_matches and stamped the fingerprint, so every ingredient stopped
        // matching («In dispensa (0)»). Ask the same rows directly instead.
        try {
            $items = $db->query(
                'SELECT p.id AS product_id, p.name, p.brand, p.category, i.quantity, p.unit,
                        p.default_quantity, p.package_unit, i.location, i.expiry_date, i.opened_at
                 FROM inventory i JOIN products p ON p.id = i.product_id
                 WHERE i.quantity > 0'
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
    $soonCutoff = date('Y-m-d', strtotime('+5 days'));
    $byPid = [];
    foreach ($items as $it) {
        if ((float)($it['quantity'] ?? 0) <= 0) {
            continue;
        }
        if (function_exists('isInventoryDepletedForRecipe') && isInventoryDepletedForRecipe($it)) {
            continue;
        }
        $pid = (int)($it['product_id'] ?? 0);
        $name = trim((string)($it['name'] ?? ''));
        if ($pid <= 0 || $name === '') {
            continue;
        }
        $exp = trim((string)($it['expiry_date'] ?? ''));
        $isSoon = ($exp !== '' && $exp <= $soonCutoff) ? 1 : 0;
        if (!isset($byPid[$pid])) {
            $byPid[$pid] = [
                'product_id'    => $pid,
                'name'          => $name,
                'location'      => (string)($it['location'] ?? ''),
                'quantity'      => (float)$it['quantity'],
                'unit'          => (string)($it['unit'] ?? ''),
                'expiring_soon' => $isSoon,
            ];
        } else {
            $byPid[$pid]['quantity'] += (float)$it['quantity'];
            if ($isSoon) {
                $byPid[$pid]['expiring_soon'] = 1;
            }
        }
    }
    return $byPid;
}

/**
 * Ensure `pantry_food_matches` in `data/mealie_index.db` matches the current pantry.
 * Uses double-checked `flock(LOCK_EX)` and pre-read fingerprint capture.
 */
function recipeCatalogEnsureMatchesFresh(PDO $db, PDO $idx): void {
    $liveFp = recipeCatalogPantryFingerprint($db, $idx);
    if (mealieIndexMetaGet($idx, 'pantry_fingerprint') === $liveFp) {
        return;
    }

    $lockFp = @fopen(mealieIndexLockPath('mealie_index.lock'), 'c');
    if ($lockFp) {
        flock($lockFp, LOCK_EX);
    }
    try {
        // Double-check after acquiring lock: another request may have already rebuilt it.
        $liveFp = recipeCatalogPantryFingerprint($db, $idx);
        if (mealieIndexMetaGet($idx, 'pantry_fingerprint') === $liveFp) {
            return;
        }

        // One-way cross-DB rule: finish ALL reads on evershelf.db before writing mealie_index.db.
        $stocked = recipeCatalogLoadStockedProducts($db);
        $threshold = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? (int)RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
        $rules = function_exists('recipeIntelligenceRules') ? recipeIntelligenceRules() : [];

        // Build a 3-char prefix + synonym inverted index over stocked products so we only
        // score candidate products that share a token/stem/synonym (15x faster, 100% parity).
        $synMap = function_exists('vocabMap') ? vocabMap('synonyms') : [];
        $extractKeys = static function (string $text) use ($synMap): array {
            $clean = function_exists('vocabFold')
                ? vocabFold(mb_strtolower($text, 'UTF-8'))
                : mb_strtolower($text, 'UTF-8');
            $toks = preg_split('/[^\p{L}\p{N}]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $keys = [];
            foreach ($toks as $tk) {
                if (mb_strlen($tk, 'UTF-8') < 2) continue;
                $keys[mb_substr($tk, 0, 3, 'UTF-8')] = true;
                if (isset($synMap[$tk]) && is_array($synMap[$tk])) {
                    foreach ($synMap[$tk] as $sy) {
                        $sClean = mb_strtolower((string)$sy, 'UTF-8');
                        foreach (preg_split('/[^\p{L}\p{N}]+/u', $sClean, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $st) {
                            if (mb_strlen($st, 'UTF-8') >= 2) {
                                $keys[mb_substr($st, 0, 3, 'UTF-8')] = true;
                            }
                        }
                    }
                }
            }
            return array_keys($keys);
        };

        $byPrefix = [];
        foreach ($stocked as $pid => $meta) {
            foreach ($extractKeys($meta['name']) as $k) {
                $byPrefix[$k][$pid] = true;
            }
        }

        // ONE row per food_norm: the same normalized name can be spelled two ways in the
        // library («q.b. sale e pepe» / «q.b. Sale e pepe»), and `pantry_food_matches.food_norm`
        // is UNIQUE — the DISTINCT pair inserted the same norm twice and the whole catalogue
        // answered 500 on its next refresh after a sync.
        $foods = $idx->query(
            'SELECT food_norm, MIN(food_name) AS food_name FROM mealie_recipe_ingredients
             WHERE is_free_staple = 0 GROUP BY food_norm'
        )->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($foods as $f) {
            $foodNorm = (string)$f['food_norm'];
            $foodName = (string)$f['food_name'];
            $best = null;
            $bestScore = 0;
            $bestLen = PHP_INT_MAX;

            $candPids = [];
            foreach ($extractKeys($foodName) as $k) {
                if (isset($byPrefix[$k])) {
                    foreach ($byPrefix[$k] as $pid => $_) {
                        $candPids[$pid] = true;
                    }
                }
            }

            foreach ($candPids as $pid => $_) {
                $meta = $stocked[$pid];
                $sc = function_exists('recipeScorePantryMatch')
                    ? recipeScorePantryMatch($foodName, $meta['name'])
                    : (str_contains(mb_strtolower($meta['name']), $foodNorm) ? 90 : 0);
                $len = mb_strlen($meta['name'], 'UTF-8');
                if ($sc > $bestScore || ($sc === $bestScore && $sc > 0 && $len < $bestLen)) {
                    $bestScore = $sc;
                    $bestLen = $len;
                    $best = $meta;
                }
            }

            if ($best !== null && $bestScore >= $threshold) {
                $rows[] = [
                    $foodNorm,
                    $best['product_id'],
                    $best['name'],
                    $bestScore,
                    $best['expiring_soon'],
                    null, '', '', '',
                ];
            } else {
                // Phase 5: check if a pantry-verified possible alternative exists
                $alt = function_exists('recipeFindPossibleAlternative')
                    ? recipeFindPossibleAlternative($foodName, $stocked, $rules)
                    : null;
                $rows[] = [
                    $foodNorm,
                    null,
                    '',
                    0,
                    0,
                    $alt ? $alt['product_id'] : null,
                    $alt ? $alt['product_name'] : '',
                    $alt ? $alt['ratio'] : '',
                    $alt ? $alt['note'] : '',
                ];
            }
        }

        $idx->beginTransaction();
        $idx->exec('DELETE FROM pantry_food_matches');
        if ($rows) {
            $ins = $idx->prepare(
                'INSERT OR REPLACE INTO pantry_food_matches
                    (food_norm, product_id, product_name, score, expiring_soon,
                     alt_product_id, alt_product, alt_ratio, alt_note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($rows as $r) {
                $ins->execute($r);
            }
        }
        // Materialize per-recipe coverage once per pantry change so catalog queries run in <1 ms
        $idx->exec('DELETE FROM mealie_recipe_scores');
        $idx->exec(
            'INSERT INTO mealie_recipe_scores (recipe_slug, matched_ing, missing_ing, alt_ing, expiring_hits)
             SELECT
                 r.slug,
                 SUM(CASE WHEN i.is_free_staple = 0 AND m.product_id IS NOT NULL THEN 1 ELSE 0 END),
                 SUM(CASE WHEN i.is_free_staple = 0 AND m.product_id IS NULL THEN 1 ELSE 0 END),
                 SUM(CASE WHEN i.is_free_staple = 0 AND m.product_id IS NULL AND m.alt_product_id IS NOT NULL THEN 1 ELSE 0 END),
                 SUM(CASE WHEN i.is_free_staple = 0 AND m.expiring_soon = 1 THEN 1 ELSE 0 END)
             FROM mealie_recipes r
             LEFT JOIN mealie_recipe_ingredients i ON i.recipe_slug = r.slug
             LEFT JOIN pantry_food_matches m ON m.food_norm = i.food_norm
             WHERE r.non_staple_count > 0
             GROUP BY r.slug'
        );
        // Stamp with the PRE-READ fingerprint so any concurrent pantry edit refreshes next time.
        mealieIndexMetaSet($idx, 'pantry_fingerprint', $liveFp);
        $idx->commit();
    } catch (Throwable $e) {
        if ($idx->inTransaction()) {
            $idx->rollBack();
        }
        throw $e;
    } finally {
        if ($lockFp) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }
}

/** Build a safe FTS5 prefix query from free user text. */
function recipeCatalogBuildFtsQuery(string $raw): string {
    $tokens = preg_split('/[^\p{L}\p{N}]+/u', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $parts = [];
    foreach ($tokens as $tok) {
        if (mb_strlen($tok, 'UTF-8') < 2) {
            continue;
        }
        $parts[] = '"' . str_replace('"', '""', $tok) . '"*';
    }
    return implode(' AND ', $parts);
}

/**
 * Collect categories and tags across indexed recipes via the indexed `mealie_recipe_facets`
 * table, cached in `meta` per sync stamp so repeated browse/search requests do 0 extra work.
 *
 * @return array{categories:array<int,array{name:string,count:int}>,tags:array<int,array{name:string,count:int}>}
 */
function recipeCatalogBuildFacets(PDO $idx): array {
    $rc = (int)$idx->query('SELECT COUNT(*) FROM mealie_recipes WHERE non_staple_count > 0')->fetchColumn();
    $ls = mealieIndexMetaGet($idx, 'last_synced_at', '0');
    $stamp = $rc . ':' . $ls;

    if (mealieIndexMetaGet($idx, 'facets_cache_stamp') === $stamp) {
        $cached = json_decode(mealieIndexMetaGet($idx, 'facets_cache_json', ''), true);
        if (is_array($cached) && isset($cached['categories'], $cached['tags'])) {
            return $cached;
        }
    }

    $stmt = $idx->query(
        'SELECT f.kind, MIN(f.name) AS name, COUNT(DISTINCT f.recipe_slug) AS cnt
         FROM mealie_recipe_facets f
         JOIN mealie_recipes r ON r.slug = f.recipe_slug
         WHERE r.non_staple_count > 0
         GROUP BY f.kind, f.name_norm
         ORDER BY cnt DESC, name COLLATE NOCASE ASC'
    );
    $categories = [];
    $tags = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $entry = ['name' => (string)$row['name'], 'count' => (int)$row['cnt']];
        if ($row['kind'] === 'category' && count($categories) < 200) {
            $categories[] = $entry;
        } elseif ($row['kind'] === 'tag' && count($tags) < 500) {
            $tags[] = $entry;
        }
    }
    $facets = ['categories' => $categories, 'tags' => $tags];
    try {
        mealieIndexMetaSet($idx, 'facets_cache_stamp', $stamp);
        mealieIndexMetaSet($idx, 'facets_cache_json', json_encode($facets, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        // Non-fatal if read-only or busy; return computed facets directly.
    }
    return $facets;
}

/**
 * Parse a comma-separated query parameter into deduplicated, lowercased items.
 *
 * @return list<string>
 */
function recipeCatalogParseCsvParam(array $params, string $key, int $max = 12): array {
    $raw = trim((string)($params[$key] ?? ''));
    if ($raw === '' || strtolower($raw) === 'all') {
        return [];
    }
    $out = [];
    foreach (explode(',', $raw) as $part) {
        $clean = mb_strtolower(trim($part), 'UTF-8');
        if ($clean !== '' && !in_array($clean, $out, true)) {
            $out[] = $clean;
            if (count($out) >= $max) {
                break;
            }
        }
    }
    return $out;
}

/**
 * Prepare normalized `extra_ingredients` tokens for in-memory hypothetical matching.
 *
 * @param list<string> $rawTerms
 * @return list<array{raw:string,norm:string,tokens:list<string>}>
 */
function recipeCatalogPrepareExtraIngredients(array $rawTerms): array {
    $prepared = [];
    foreach ($rawTerms as $term) {
        $norm = function_exists('mealieIndexNormalizeFood')
            ? mealieIndexNormalizeFood($term)
            : mb_strtolower(trim($term), 'UTF-8');
        if ($norm === '') {
            continue;
        }
        $tokens = function_exists('recipeMatchTokens') ? recipeMatchTokens($norm) : preg_split('/\s+/u', $norm, -1, PREG_SPLIT_NO_EMPTY);
        $prepared[] = [
            'raw'    => $term,
            'norm'   => $norm,
            'tokens' => is_array($tokens) ? $tokens : [],
        ];
    }
    return $prepared;
}

/**
 * Return the matched hypothetical ingredient label if `$foodNorm` / `$foodName`
 * is satisfied by any entry in `$extraTerms`, or null otherwise.
 */
function recipeCatalogMatchExtraIngredient(string $foodNorm, string $foodName, array $extraTerms): ?string {
    if (!$extraTerms) {
        return null;
    }
    $fnNorm = mb_strtolower(trim($foodNorm), 'UTF-8');
    $fnRaw = mb_strtolower(trim($foodName), 'UTF-8');
    $ingTokens = null;

    foreach ($extraTerms as $term) {
        $tn = $term['norm'];
        if ($tn === '') {
            continue;
        }
        if ($fnNorm === $tn || $fnRaw === $tn) {
            return $term['raw'];
        }
        if (mb_strlen($tn, 'UTF-8') >= 4 && ($fnNorm !== '' && (str_contains($fnNorm, $tn) || str_contains($tn, $fnNorm)))) {
            return $term['raw'];
        }
        if ($fnRaw !== '' && mb_strlen($tn, 'UTF-8') >= 4 && (str_contains($fnRaw, $tn) || str_contains($tn, $fnRaw))) {
            return $term['raw'];
        }
        if (function_exists('recipeMatchTokens') && function_exists('recipeTokensMatch') && !empty($term['tokens'])) {
            if ($ingTokens === null) {
                $ingTokens = recipeMatchTokens($fnNorm !== '' ? $fnNorm : $fnRaw);
            }
            if (!empty($ingTokens)) {
                $allMatched = true;
                foreach ($term['tokens'] as $tt) {
                    $ttStr = (string)$tt;
                    $foundTok = false;
                    foreach ($ingTokens as $it) {
                        if (recipeTokensMatch((string)$it, $ttStr)) {
                            $foundTok = true;
                            break;
                        }
                    }
                    if (!$foundTok) {
                        $allMatched = false;
                        break;
                    }
                }
                if ($allMatched) {
                    return $term['raw'];
                }
            }
        }
    }
    return null;
}

/**
 * Paginated, filterable, coverage-sorted Mealie recipe catalog (`GET ?action=mealie_catalog`).
 */
function recipeCatalogQuery(PDO $db, array $params = []): array {
    $t0 = microtime(true);
    $idx = mealieIndexEnsurePopulated();
    recipeCatalogEnsureMatchesFresh($db, $idx);

    $q                = trim((string)($params['q'] ?? ''));
    $filterMode       = strtolower(trim((string)($params['filter'] ?? '')));
    $maxMissingRaw    = strtolower(trim((string)($params['max_missing'] ?? 'any')));
    $includeAlts      = !empty($params['include_alts']);
    $expiringFirst    = !empty($params['expiring_first']);
    $maxTime          = (int)($params['max_time'] ?? 0);
    $category         = trim((string)($params['category'] ?? ''));
    $tagParamKey      = isset($params['tags']) ? 'tags' : 'tag';
    $tagsFilter       = recipeCatalogParseCsvParam($params, $tagParamKey, 8);
    $tagMode          = strtolower(trim((string)($params['tag_mode'] ?? 'all'))) === 'any' ? 'any' : 'all';
    $excludeTags      = recipeCatalogParseCsvParam($params, 'exclude_tags', 8);
    $ingredientFilter = recipeCatalogParseCsvParam($params, 'ingredient', 6);
    $extraRaw         = recipeCatalogParseCsvParam($params, 'extra_ingredients', 12);
    $extraPrepared    = recipeCatalogPrepareExtraIngredients($extraRaw);
    $includeAllMissing = strtolower(trim((string)($params['include_missing'] ?? ''))) === 'all';
    $sort             = strtolower(trim((string)($params['sort'] ?? 'missing')));
    $page             = max(1, (int)($params['page'] ?? 1));
    $perPageRaw       = isset($params['per_page']) ? (int)$params['per_page'] : (isset($params['limit']) ? (int)$params['limit'] : 24);
    $perPage          = max(1, min(60, $perPageRaw));
    $offset           = ($page - 1) * $perPage;

    $where = ['r.non_staple_count > 0'];
    $bind = [];

    $ftsQuery = $q !== '' ? recipeCatalogBuildFtsQuery($q) : '';
    if ($ftsQuery !== '') {
        $where[] = 'r.slug IN (SELECT slug FROM mealie_recipes_fts WHERE mealie_recipes_fts MATCH ?)';
        $bind[] = $ftsQuery;
    }
    if ($maxTime > 0) {
        $where[] = 'r.total_minutes IS NOT NULL AND r.total_minutes > 0 AND r.total_minutes <= ?';
        $bind[] = $maxTime;
    }
    if ($category !== '' && strtolower($category) !== 'all') {
        $where[] = "r.slug IN (SELECT recipe_slug FROM mealie_recipe_facets WHERE kind = 'category' AND name_norm = ?)";
        $bind[] = mb_strtolower($category, 'UTF-8');
    }
    if ($tagsFilter) {
        if ($tagMode === 'any' && count($tagsFilter) > 1) {
            $ph = implode(',', array_fill(0, count($tagsFilter), '?'));
            $where[] = "r.slug IN (SELECT recipe_slug FROM mealie_recipe_facets WHERE kind = 'tag' AND name_norm IN ({$ph}))";
            foreach ($tagsFilter as $tf) {
                $bind[] = $tf;
            }
        } else {
            foreach ($tagsFilter as $tf) {
                $where[] = "r.slug IN (SELECT recipe_slug FROM mealie_recipe_facets WHERE kind = 'tag' AND name_norm = ?)";
                $bind[] = $tf;
            }
        }
    }
    if ($excludeTags) {
        $ph = implode(',', array_fill(0, count($excludeTags), '?'));
        $where[] = "r.slug NOT IN (SELECT recipe_slug FROM mealie_recipe_facets WHERE kind = 'tag' AND name_norm IN ({$ph}))";
        foreach ($excludeTags as $et) {
            $bind[] = $et;
        }
    }
    foreach ($ingredientFilter as $ing) {
        $like = '%' . $ing . '%';
        $where[] = 'r.slug IN (SELECT recipe_slug FROM mealie_recipe_ingredients WHERE food_norm LIKE ? OR LOWER(food_name) LIKE ?)';
        $bind[] = $like;
        $bind[] = $like;
    }
    $whereSql = implode(' AND ', $where);

    // Read directly from materialized `mealie_recipe_scores` (zero 17k-row ingredient joins per click).
    $cteSql = "
        WITH scored AS (
            SELECT
                r.slug,
                r.mealie_id,
                r.title,
                r.servings,
                r.total_minutes,
                r.image_token,
                r.categories_json,
                r.tags_json,
                r.steps_json,
                CASE WHEN r.steps_json LIKE '%support markdown syntax%' OR r.steps_json LIKE '%demo.mealie.io%' THEN 1 ELSE 0 END AS is_placeholder,
                r.non_staple_count AS total_ing,
                COALESCE(s.matched_ing, 0) AS matched_ing,
                COALESCE(s.missing_ing, r.non_staple_count) AS missing_ing,
                COALESCE(s.alt_ing, 0) AS alt_ing,
                COALESCE(s.expiring_hits, 0) AS expiring_hits
            FROM mealie_recipes r
            LEFT JOIN mealie_recipe_scores s ON s.recipe_slug = r.slug
            WHERE {$whereSql}
        )
    ";

    if ($extraPrepared) {
        // Hypothetical / on-the-counter ingredients overlay: score filtered candidates in memory
        // without mutating SQLite.
        $allStmt = $idx->prepare($cteSql . ' SELECT * FROM scored');
        $allStmt->execute($bind);
        $allRows = $allStmt->fetchAll(PDO::FETCH_ASSOC);

        $extraCoveredCount = [];
        if ($allRows) {
            $candSlugs = array_map(static fn($r) => (string)$r['slug'], $allRows);
            foreach (array_chunk($candSlugs, 250) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $eStmt = $idx->prepare(
                    "SELECT i.recipe_slug, i.food_norm, i.food_name
                     FROM mealie_recipe_ingredients i
                     LEFT JOIN pantry_food_matches m ON m.food_norm = i.food_norm
                     WHERE i.recipe_slug IN ({$ph}) AND i.is_free_staple = 0 AND m.product_id IS NULL"
                );
                $eStmt->execute($chunk);
                foreach ($eStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    if (recipeCatalogMatchExtraIngredient((string)$mr['food_norm'], (string)$mr['food_name'], $extraPrepared) !== null) {
                        $s = (string)$mr['recipe_slug'];
                        $extraCoveredCount[$s] = ($extraCoveredCount[$s] ?? 0) + 1;
                    }
                }
            }
        }

        $cntRow = ['all_cnt' => 0, 'cookable_cnt' => 0, 'one_away_cnt' => 0, 'two_away_cnt' => 0, 'with_alts_cnt' => 0];
        $filteredRows = [];
        $mmLimit = ($maxMissingRaw !== '' && $maxMissingRaw !== 'any' && ctype_digit($maxMissingRaw)) ? (int)$maxMissingRaw : null;

        foreach ($allRows as $r) {
            $slug = (string)$r['slug'];
            $cov = (int)($extraCoveredCount[$slug] ?? 0);
            $origMiss = (int)$r['missing_ing'];
            $newMiss = max(0, $origMiss - $cov);
            $newMatched = min((int)$r['total_ing'], (int)$r['matched_ing'] + ($origMiss - $newMiss));
            $newAlt = min((int)$r['alt_ing'], $newMiss);
            $r['matched_ing'] = $newMatched;
            $r['missing_ing'] = $newMiss;
            $r['alt_ing'] = $newAlt;

            $cntRow['all_cnt']++;
            if ($newMiss === 0) $cntRow['cookable_cnt']++;
            elseif ($newMiss === 1) $cntRow['one_away_cnt']++;
            elseif ($newMiss === 2) $cntRow['two_away_cnt']++;
            if ($newMiss > 0 && ($newMiss - $newAlt) === 0) $cntRow['with_alts_cnt']++;

            $keep = true;
            if ($filterMode === 'cookable') $keep = ($newMiss === 0);
            elseif ($filterMode === 'with_alts') $keep = ($newMiss > 0 && ($newMiss - $newAlt) === 0);
            elseif ($filterMode === 'one_away') $keep = ($newMiss === 1);
            elseif ($filterMode === 'two_away') $keep = ($newMiss === 2);
            elseif ($filterMode !== 'all' && $mmLimit !== null) {
                $eff = $includeAlts ? ($newMiss - $newAlt) : $newMiss;
                $keep = ($eff <= $mmLimit);
            }
            if ($keep) {
                $filteredRows[] = $r;
            }
        }

        usort($filteredRows, static function (array $a, array $b) use ($sort, $includeAlts, $expiringFirst): int {
            if ($expiringFirst) {
                $ea = (int)$a['expiring_hits'];
                $eb = (int)$b['expiring_hits'];
                if (($eb > 0) !== ($ea > 0)) return ($eb > 0) <=> ($ea > 0);
                if ($eb !== $ea) return $eb <=> $ea;
            }
            $effA = $includeAlts ? ((int)$a['missing_ing'] - (int)$a['alt_ing']) : (int)$a['missing_ing'];
            $effB = $includeAlts ? ((int)$b['missing_ing'] - (int)$b['alt_ing']) : (int)$b['missing_ing'];
            switch ($sort) {
                case 'title':
                    return strcasecmp((string)$a['title'], (string)$b['title']);
                case 'time':
                    $na = $a['total_minutes'] === null ? 1 : 0;
                    $nb = $b['total_minutes'] === null ? 1 : 0;
                    if ($na !== $nb) return $na <=> $nb;
                    if ((int)$a['total_minutes'] !== (int)$b['total_minutes']) return (int)$a['total_minutes'] <=> (int)$b['total_minutes'];
                    return $effA <=> $effB;
                case 'coverage':
                    $ca = (int)$a['matched_ing'] / max(1, (int)$a['total_ing']);
                    $cb = (int)$b['matched_ing'] / max(1, (int)$b['total_ing']);
                    if ($cb !== $ca) return $cb <=> $ca;
                    return $effA <=> $effB;
                case 'expiring':
                    if ((int)$b['expiring_hits'] !== (int)$a['expiring_hits']) return (int)$b['expiring_hits'] <=> (int)$a['expiring_hits'];
                    return $effA <=> $effB;
                default:
                    if ($effA !== $effB) return $effA <=> $effB;
                    if ((int)$b['matched_ing'] !== (int)$a['matched_ing']) return (int)$b['matched_ing'] <=> (int)$a['matched_ing'];
                    return strcasecmp((string)$a['title'], (string)$b['title']);
            }
        });

        $filteredTotal = count($filteredRows);
        $rows = array_slice($filteredRows, $offset, $perPage);
    } else {
        // Tab counts (always reflect current search/category/time filter)
        $countStmt = $idx->prepare(
            $cteSql . "
            SELECT
                COUNT(*) AS all_cnt,
                SUM(CASE WHEN missing_ing = 0 THEN 1 ELSE 0 END) AS cookable_cnt,
                SUM(CASE WHEN missing_ing = 1 THEN 1 ELSE 0 END) AS one_away_cnt,
                SUM(CASE WHEN missing_ing = 2 THEN 1 ELSE 0 END) AS two_away_cnt,
                SUM(CASE WHEN missing_ing > 0 AND (missing_ing - alt_ing) = 0 THEN 1 ELSE 0 END) AS with_alts_cnt
            FROM scored"
        );
        $countStmt->execute($bind);
        $cntRow = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $filterCond = '1=1';
        if ($filterMode === 'cookable') {
            $filterCond = 'missing_ing = 0';
        } elseif ($filterMode === 'with_alts') {
            $filterCond = 'missing_ing > 0 AND (missing_ing - alt_ing) = 0';
        } elseif ($filterMode === 'one_away') {
            $filterCond = 'missing_ing = 1';
        } elseif ($filterMode === 'two_away') {
            $filterCond = 'missing_ing = 2';
        } elseif ($filterMode === 'all') {
            $filterCond = '1=1';
        } elseif ($maxMissingRaw !== '' && $maxMissingRaw !== 'any' && ctype_digit($maxMissingRaw)) {
            $mm = (int)$maxMissingRaw;
            $filterCond = $includeAlts
                ? '(missing_ing - alt_ing) <= ' . $mm
                : 'missing_ing <= ' . $mm;
        }

        $filteredTotalStmt = $idx->prepare($cteSql . " SELECT COUNT(*) FROM scored WHERE {$filterCond}");
        $filteredTotalStmt->execute($bind);
        $filteredTotal = (int)$filteredTotalStmt->fetchColumn();

        $effectiveMiss = $includeAlts ? '(missing_ing - alt_ing)' : 'missing_ing';
        // Mealie's empty template stubs go last in every order: a placeholder with «1 Cup Flour»
        // is not a dish to cook, and it crowded the top of «Tutte» (missing = 1 of 1).
        $orderParts = ['is_placeholder ASC'];
        if ($expiringFirst) {
            $orderParts[] = '(expiring_hits > 0) DESC';
            $orderParts[] = 'expiring_hits DESC';
        }
        switch ($sort) {
            case 'title':
                $orderParts[] = 'title COLLATE NOCASE ASC';
                break;
            case 'time':
                $orderParts[] = '(total_minutes IS NULL) ASC';
                $orderParts[] = 'total_minutes ASC';
                $orderParts[] = "{$effectiveMiss} ASC";
                break;
            case 'coverage':
                $orderParts[] = '(CAST(matched_ing AS REAL) / MAX(1, total_ing)) DESC';
                $orderParts[] = "{$effectiveMiss} ASC";
                break;
            case 'expiring':
                $orderParts[] = 'expiring_hits DESC';
                $orderParts[] = "{$effectiveMiss} ASC";
                break;
            default: // 'missing'
                $orderParts[] = "{$effectiveMiss} ASC";
                $orderParts[] = 'matched_ing DESC';
                $orderParts[] = 'title COLLATE NOCASE ASC';
                break;
        }
        $orderSql = implode(', ', $orderParts);

        $rowsStmt = $idx->prepare(
            $cteSql . "
            SELECT * FROM scored
            WHERE {$filterCond}
            ORDER BY {$orderSql}
            LIMIT ? OFFSET ?"
        );
        $rowsStmt->execute(array_merge($bind, [$perPage, $offset]));
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Attach missing ingredient names per page card (1 batched query)
    $slugs = array_map(static fn($r) => (string)$r['slug'], $rows);
    $missingBySlug = [];
    if ($slugs) {
        $ph = implode(',', array_fill(0, count($slugs), '?'));
        $mStmt = $idx->prepare(
            "SELECT i.recipe_slug, i.food_norm, i.food_name
             FROM mealie_recipe_ingredients i
             LEFT JOIN pantry_food_matches m ON m.food_norm = i.food_norm
             WHERE i.recipe_slug IN ({$ph}) AND i.is_free_staple = 0 AND m.product_id IS NULL
             ORDER BY i.position ASC"
        );
        $mStmt->execute($slugs);
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            if ($extraPrepared && recipeCatalogMatchExtraIngredient((string)$mr['food_norm'], (string)$mr['food_name'], $extraPrepared) !== null) {
                continue;
            }
            $s = (string)$mr['recipe_slug'];
            if ($includeAllMissing || !isset($missingBySlug[$s]) || count($missingBySlug[$s]) < 3) {
                $missingBySlug[$s][] = (string)$mr['food_name'];
            }
        }
    }

    $recipes = [];
    foreach ($rows as $r) {
        $totalIng = (int)$r['total_ing'];
        $matchedIng = (int)$r['matched_ing'];
        $recipes[] = [
            'slug'            => (string)$r['slug'],
            'mealie_id'       => (string)$r['mealie_id'],
            'title'           => (string)$r['title'],
            'servings'        => (int)$r['servings'],
            'total_minutes'   => $r['total_minutes'] !== null ? (int)$r['total_minutes'] : null,
            'image_token'     => (string)$r['image_token'],
            'has_image'       => trim((string)$r['image_token']) !== '' && trim((string)$r['mealie_id']) !== '',
            'categories'      => json_decode((string)$r['categories_json'], true) ?: [],
            'tags'            => json_decode((string)$r['tags_json'], true) ?: [],
            'matched'         => $matchedIng,
            'total'           => $totalIng,
            'missing_count'   => (int)$r['missing_ing'],
            'possible_alts'   => (int)$r['alt_ing'],
            'coverage_pct'    => $totalIng > 0 ? (int)round(100 * $matchedIng / $totalIng) : 0,
            'expiring_hits'   => (int)$r['expiring_hits'],
            'missing_preview' => $missingBySlug[(string)$r['slug']] ?? [],
            'placeholder'     => ((int)($r['is_placeholder'] ?? 0)) === 1,
        ];
    }

    $includeFacets = !isset($params['include_facets']) || (string)$params['include_facets'] !== '0';

    $out = [
        'success'     => true,
        'total'       => $filteredTotal,
        'page'        => $page,
        'per_page'    => $perPage,
        'counts'      => [
            'all'       => (int)($cntRow['all_cnt'] ?? 0),
            'cookable'  => (int)($cntRow['cookable_cnt'] ?? 0),
            'one_away'  => (int)($cntRow['one_away_cnt'] ?? 0),
            'two_away'  => (int)($cntRow['two_away_cnt'] ?? 0),
            'with_alts' => (int)($cntRow['with_alts_cnt'] ?? 0),
        ],
        'recipes'     => $recipes,
        'duration_ms' => (int)round((microtime(true) - $t0) * 1000),
        // When the index last talked to Mealie: the client asks a background sync if it is old.
        'synced_at'   => (int)mealieIndexMetaGet($idx, 'last_synced_at', '0'),
    ];
    if ($includeFacets) {
        $out['facets'] = recipeCatalogBuildFacets($idx);
    }
    return $out;
}

/**
 * Is this still Mealie's default «new recipe» template?
 *
 * Mealie seeds a fresh recipe with one placeholder step («Recipe steps as well as other fields
 * in the recipe page support markdown syntax… [My Link](https://demo.mealie.io)») and one
 * ingredient «1 Cup Flour». A library can hold dozens of those stubs (42 of 89 in a real one):
 * the catalogue showed them as dishes with «Manca: 1 Cup Flour» and the sheet pretended to cook
 * them. Detected from the steps, so the sheet can say what it is and the list can badge it.
 */
function recipeCatalogStepsLookPlaceholder(string $stepsJson): bool {
    $steps = json_decode($stepsJson, true);
    if (!is_array($steps) || !$steps) {
        return false;
    }
    $text = '';
    foreach ($steps as $step) {
        $text .= (is_array($step) ? (string)($step['text'] ?? '') : (string)$step) . "
";
    }
    return $text !== '' && (bool)preg_match('/support\s+markdown\s+syntax|demo\.mealie\.io/i', $text);
}

/**
 * Full recipe detail with live pantry status and Phase 5 tiered missing classification
 * (`GET ?action=mealie_recipe&slug=...`).
 */
function recipeCatalogGetDetail(PDO $db, string $slug, array $params = []): array {
    $slug = trim($slug);
    if ($slug === '') {
        return ['success' => false, 'error' => 'missing_slug'];
    }
    $idx = mealieIndexEnsurePopulated();
    recipeCatalogEnsureMatchesFresh($db, $idx);

    $st = $idx->prepare('SELECT * FROM mealie_recipes WHERE slug = ?');
    $st->execute([$slug]);
    $rec = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rec) {
        return ['success' => false, 'error' => 'recipe_not_found'];
    }

    $stocked = recipeCatalogLoadStockedProducts($db);
    $rules = function_exists('recipeIntelligenceRules') ? recipeIntelligenceRules() : [];
    $extraPrepared = recipeCatalogPrepareExtraIngredients(recipeCatalogParseCsvParam($params, 'extra_ingredients', 12));

    $iStmt = $idx->prepare(
        'SELECT i.*, m.product_id, m.product_name, m.score, m.expiring_soon
         FROM mealie_recipe_ingredients i
         LEFT JOIN pantry_food_matches m ON m.food_norm = i.food_norm
         WHERE i.recipe_slug = ?
         ORDER BY i.position ASC'
    );
    $iStmt->execute([$slug]);
    $ingRows = $iStmt->fetchAll(PDO::FETCH_ASSOC);

    $ingredients = [];
    $summary = ['in_pantry' => 0, 'critical' => 0, 'possible_alt' => 0, 'optional' => 0, 'free_staple' => 0];
    $title = (string)$rec['title'];

    foreach ($ingRows as $ir) {
        $isFree = !empty($ir['is_free_staple']);
        $pid = $ir['product_id'] !== null ? (int)$ir['product_id'] : null;
        $stockMeta = ($pid !== null && isset($stocked[$pid])) ? $stocked[$pid] : null;

        if ($isFree) {
            $summary['free_staple']++;
            $ingredients[] = [
                'food_name'      => (string)$ir['food_name'],
                'qty'            => (string)$ir['qty'],
                'unit'           => (string)$ir['unit'],
                'raw_line'       => (string)$ir['raw_line'],
                'status'         => 'free_staple',
                'tier'           => 'free_staple',
                'in_pantry'      => true,
                'product_id'     => null,
                'product_name'   => '',
                'location'       => '',
                'stock_qty'      => null,
                'stock_unit'     => '',
                'expiring_soon'  => false,
                'alternative'    => null,
                'reason'         => 'free_staple',
            ];
            continue;
        }

        if ($stockMeta !== null) {
            $summary['in_pantry']++;
            $ingredients[] = [
                'food_name'      => (string)$ir['food_name'],
                'qty'            => (string)$ir['qty'],
                'unit'           => (string)$ir['unit'],
                'raw_line'       => (string)$ir['raw_line'],
                'status'         => 'in_pantry',
                'tier'           => 'in_pantry',
                'in_pantry'      => true,
                'product_id'     => $pid,
                'product_name'   => $stockMeta['name'],
                'location'       => $stockMeta['location'],
                'stock_qty'      => $stockMeta['quantity'],
                'stock_unit'     => $stockMeta['unit'],
                'expiring_soon'  => (bool)$stockMeta['expiring_soon'],
                'alternative'    => null,
                'reason'         => 'matched',
            ];
            continue;
        }

        if ($extraPrepared) {
            $matchedExtra = recipeCatalogMatchExtraIngredient((string)($ir['food_norm'] ?? ''), (string)$ir['food_name'], $extraPrepared);
            if ($matchedExtra !== null) {
                $summary['in_pantry']++;
                $summary['extra_ingredient'] = ($summary['extra_ingredient'] ?? 0) + 1;
                $ingredients[] = [
                    'food_name'      => (string)$ir['food_name'],
                    'qty'            => (string)$ir['qty'],
                    'unit'           => (string)$ir['unit'],
                    'raw_line'       => (string)$ir['raw_line'],
                    'status'         => 'extra_ingredient',
                    'tier'           => 'in_pantry',
                    'in_pantry'      => true,
                    'product_id'     => null,
                    'product_name'   => $matchedExtra,
                    'location'       => '',
                    'stock_qty'      => null,
                    'stock_unit'     => '',
                    'expiring_soon'  => false,
                    'alternative'    => null,
                    'reason'         => 'extra_ingredient',
                ];
                continue;
            }
        }

        $classified = function_exists('recipeClassifyMissingIngredient')
            ? recipeClassifyMissingIngredient(
                $title,
                (string)$ir['food_name'],
                (string)$ir['raw_line'],
                $stocked,
                $rules
            )
            : ['tier' => 'critical', 'alternative' => null, 'reason' => 'missing'];
        $tier = $classified['tier'];
        $summary[$tier] = ($summary[$tier] ?? 0) + 1;
        $ingredients[] = [
            'food_name'      => (string)$ir['food_name'],
            'qty'            => (string)$ir['qty'],
            'unit'           => (string)$ir['unit'],
            'raw_line'       => (string)$ir['raw_line'],
            'status'         => 'missing',
            'tier'           => $tier,
            'in_pantry'      => false,
            'product_id'     => null,
            'product_name'   => '',
            'location'       => '',
            'stock_qty'      => null,
            'stock_unit'     => '',
            'expiring_soon'  => false,
            'alternative'    => $classified['alternative'],
            'reason'         => $classified['reason'],
        ];
    }

    return [
        'success' => true,
        'recipe'  => [
            'slug'          => (string)$rec['slug'],
            'mealie_id'     => (string)$rec['mealie_id'],
            'title'         => $title,
            'description'   => (string)$rec['description'],
            'servings'      => (int)$rec['servings'],
            'prep_minutes'  => $rec['prep_minutes'] !== null ? (int)$rec['prep_minutes'] : null,
            'total_minutes' => $rec['total_minutes'] !== null ? (int)$rec['total_minutes'] : null,
            'image_token'   => (string)$rec['image_token'],
            'has_image'     => trim((string)$rec['image_token']) !== '' && trim((string)$rec['mealie_id']) !== '',
            'categories'    => json_decode((string)$rec['categories_json'], true) ?: [],
            'tags'          => json_decode((string)$rec['tags_json'], true) ?: [],
            'steps'         => json_decode((string)$rec['steps_json'], true) ?: [],
            'placeholder'   => recipeCatalogStepsLookPlaceholder((string)$rec['steps_json']),
            'ingredients'   => $ingredients,
            'summary'       => $summary,
        ],
    ];
}

/**
 * Atomic, disk-cached WebP thumbnail proxy (`GET ?action=mealie_image&id=...&size=tiny|full&v=...`).
 * Writes to a unique temp file and atomically renames to prevent corrupted cache files under concurrency.
 */
function recipeCatalogFetchAndCacheImage(string $mealieId, string $size = 'tiny', string $version = ''): ?string {
    $mealieId = trim($mealieId);
    if ($mealieId === '' || !preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $mealieId)) {
        return null;
    }
    $size = $size === 'full' ? 'full' : 'tiny';
    $version = preg_replace('/[^a-zA-Z0-9_-]/', '', $version);
    $variant = $size === 'full' ? 'min-original.webp' : 'tiny-original.webp';

    $cacheDir = dirname(mealieIndexPath()) . '/mealie_thumbs';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $fileKey = $mealieId . '_' . $size . ($version !== '' ? '_' . $version : '') . '.webp';
    $finalPath = $cacheDir . '/' . $fileKey;

    if (is_file($finalPath) && filesize($finalPath) > 0) {
        return $finalPath;
    }

    if (!function_exists('mealieBaseUrl') || mealieBaseUrl() === '') {
        return null;
    }
    $url = rtrim(mealieBaseUrl(), '/') . '/api/media/recipes/' . rawurlencode($mealieId) . '/images/' . $variant;
    if ($version !== '') {
        $url .= '?version=' . rawurlencode($version);
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'timeout'       => 2,
            'ignore_errors' => true,
            'header'        => "Accept: image/webp,image/*;q=0.8\r\n",
        ],
    ]);
    $bytes = @file_get_contents($url, false, $ctx);
    if (!is_string($bytes) || strlen($bytes) < 64) {
        return null;
    }
    $isImage = false;
    foreach (($http_response_header ?? []) as $hdr) {
        if (stripos($hdr, 'content-type:') === 0 && stripos($hdr, 'image/') !== false) {
            $isImage = true;
            break;
        }
    }
    if (!$isImage) {
        return null;
    }

    $tmpPath = $cacheDir . '/.tmp_' . getmypid() . '_' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmpPath, $bytes) === false) {
        @unlink($tmpPath);
        return null;
    }
    if (!@rename($tmpPath, $finalPath)) {
        @unlink($tmpPath);
        return is_file($finalPath) ? $finalPath : null;
    }
    return $finalPath;
}
