<?php
/**
 * EverShelf — Read-only Meal-Planning & Ad-Hoc Pantry Intelligence APIs:
 *   1. `pantry_check`         — Check any ad-hoc list of ingredients against live pantry + substitutions.
 *   2. `mealie_shopping_plan` — Deduplicated shopping gap across multiple Mealie recipe slugs.
 *   3. `meal_planner_context` — One-shot compact snapshot (expiring stock, top recipes, shopping list)
 *                               for local LLMs, MCP bridges, and automations.
 *
 * Pure read/compute layer: zero schema migrations, zero DB writes, 100% EverShelf-only.
 */

require_once __DIR__ . '/recipe_catalog.php';

/**
 * Parse a list of strings from either a JSON array or a comma-separated string.
 *
 * @param mixed $raw
 * @return list<string>
 */
function mealPlannerParseList($raw, int $max = 50): array {
    $parts = is_array($raw) ? $raw : explode(',', (string)$raw);
    $out = [];
    $seen = [];
    foreach ($parts as $p) {
        $clean = trim((string)$p);
        if ($clean === '') {
            continue;
        }
        $key = mb_strtolower($clean, 'UTF-8');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $clean;
        if (count($out) >= $max) {
            break;
        }
    }
    return $out;
}

/**
 * Check an ad-hoc list of ingredient names against EverShelf's live pantry stock
 * and culinary substitution rules (`GET/POST ?action=pantry_check`).
 *
 * @param list<string> $rawItems
 * @return array<string,mixed>
 */
function pantryCheckIngredients(PDO $db, array $rawItems, string $recipeTitle = ''): array {
    $items = mealPlannerParseList($rawItems, 50);
    if (!$items) {
        return ['success' => false, 'error' => 'missing_items'];
    }

    $stocked = recipeCatalogLoadStockedProducts($db);
    $threshold = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? (int)RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
    $rules = function_exists('recipeIntelligenceRules') ? recipeIntelligenceRules() : [];

    $results = [];
    $summary = [
        'total'        => count($items),
        'in_pantry'    => 0,
        'free_staple'  => 0,
        'possible_alt' => 0,
        'optional'     => 0,
        'critical'     => 0,
    ];

    foreach ($items as $raw) {
        $foodName = function_exists('recipeNormalizeIngredientName')
            ? (recipeNormalizeIngredientName($raw) ?: $raw)
            : $raw;
        $foodNorm = function_exists('mealieIndexNormalizeFood')
            ? mealieIndexNormalizeFood($foodName)
            : mb_strtolower(trim($foodName), 'UTF-8');

        $isFree = (function_exists('recipeIsFreeStaple') && recipeIsFreeStaple($foodName))
            || (function_exists('evershelfVocabAllTerms') && in_array($foodNorm, evershelfVocabAllTerms('recipe_free_staples'), true));
        if ($isFree) {
            $summary['free_staple']++;
            $results[] = [
                'query'         => $raw,
                'food_name'     => $foodName,
                'status'        => 'free_staple',
                'tier'          => 'free_staple',
                'in_pantry'     => true,
                'product_id'    => null,
                'product_name'  => '',
                'quantity'      => null,
                'unit'          => '',
                'location'      => '',
                'expiring_soon' => false,
                'alternative'   => null,
                'reason'        => 'free_staple',
            ];
            continue;
        }

        $best = null;
        $bestScore = 0;
        $bestLen = PHP_INT_MAX;
        foreach ($stocked as $meta) {
            $sc = function_exists('recipeScorePantryMatch')
                ? recipeScorePantryMatch($foodName, $meta['name'])
                : ($foodNorm !== '' && str_contains(mb_strtolower($meta['name'], 'UTF-8'), $foodNorm) ? 90 : 0);
            $len = mb_strlen($meta['name'], 'UTF-8');
            if ($sc > $bestScore || ($sc === $bestScore && $sc > 0 && $len < $bestLen)) {
                $bestScore = $sc;
                $bestLen = $len;
                $best = $meta;
            }
        }

        if ($best !== null && $bestScore >= $threshold) {
            $summary['in_pantry']++;
            $results[] = [
                'query'         => $raw,
                'food_name'     => $foodName,
                'status'        => 'in_pantry',
                'tier'          => 'in_pantry',
                'in_pantry'     => true,
                'product_id'    => (int)$best['product_id'],
                'product_name'  => (string)$best['name'],
                'quantity'      => (float)$best['quantity'],
                'unit'          => (string)$best['unit'],
                'location'      => (string)$best['location'],
                'expiring_soon' => (bool)$best['expiring_soon'],
                'alternative'   => null,
                'reason'        => 'matched',
            ];
            continue;
        }

        $classified = function_exists('recipeClassifyMissingIngredient')
            ? recipeClassifyMissingIngredient($recipeTitle, $foodName, $raw, $stocked, $rules)
            : ['tier' => 'critical', 'alternative' => null, 'reason' => 'missing'];
        $tier = (string)($classified['tier'] ?? 'critical');
        $summary[$tier] = ($summary[$tier] ?? 0) + 1;
        $results[] = [
            'query'         => $raw,
            'food_name'     => $foodName,
            'status'        => 'missing',
            'tier'          => $tier,
            'in_pantry'     => false,
            'product_id'    => null,
            'product_name'  => '',
            'quantity'      => null,
            'unit'          => '',
            'location'      => '',
            'expiring_soon' => false,
            'alternative'   => $classified['alternative'] ?? null,
            'reason'        => (string)($classified['reason'] ?? 'missing'),
        ];
    }

    return [
        'success' => true,
        'summary' => $summary,
        'items'   => $results,
    ];
}

/**
 * Aggregate and deduplicate missing ingredients across multiple Mealie recipes
 * against live pantry stock (`GET/POST ?action=mealie_shopping_plan`).
 *
 * @param list<string> $rawSlugs
 * @return array<string,mixed>
 */
function mealieBuildShoppingPlan(PDO $db, array $rawSlugs): array {
    $slugs = mealPlannerParseList($rawSlugs, 20);
    if (!$slugs) {
        return ['success' => false, 'error' => 'missing_slugs'];
    }

    $tierRank = ['critical' => 3, 'possible_alt' => 2, 'optional' => 1];
    $missingMap = [];
    $sharedPantry = [];
    $resolvedRecipes = [];
    $notFound = [];

    foreach ($slugs as $slug) {
        $detail = recipeCatalogGetDetail($db, $slug);
        if (empty($detail['success']) || empty($detail['recipe'])) {
            $notFound[] = $slug;
            continue;
        }
        $rec = $detail['recipe'];
        $title = (string)($rec['title'] ?? $slug);
        $resolvedRecipes[] = [
            'slug'          => (string)$rec['slug'],
            'title'         => $title,
            'servings'      => (int)($rec['servings'] ?? 4),
            'total_minutes' => $rec['total_minutes'] ?? null,
            'summary'       => $rec['summary'] ?? [],
        ];

        foreach ((array)($rec['ingredients'] ?? []) as $ing) {
            $status = (string)($ing['status'] ?? '');
            $foodName = (string)($ing['food_name'] ?? '');
            $foodNorm = function_exists('mealieIndexNormalizeFood')
                ? mealieIndexNormalizeFood($foodName)
                : mb_strtolower(trim($foodName), 'UTF-8');
            if ($foodNorm === '') {
                continue;
            }

            if ($status === 'free_staple') {
                continue;
            }

            if (!empty($ing['in_pantry'])) {
                if (!isset($sharedPantry[$foodNorm])) {
                    $sharedPantry[$foodNorm] = [
                        'food_name'    => $foodName,
                        'product_name' => (string)($ing['product_name'] ?? ''),
                        'stock_qty'    => $ing['stock_qty'] ?? null,
                        'stock_unit'   => (string)($ing['stock_unit'] ?? ''),
                        'location'     => (string)($ing['location'] ?? ''),
                        'recipes'      => [],
                    ];
                }
                if (!in_array($title, $sharedPantry[$foodNorm]['recipes'], true)) {
                    $sharedPantry[$foodNorm]['recipes'][] = $title;
                }
                continue;
            }

            $tier = (string)($ing['tier'] ?? 'critical');
            if (!isset($missingMap[$foodNorm])) {
                $missingMap[$foodNorm] = [
                    'food_name'    => $foodName,
                    'tier'         => $tier,
                    'alternative'  => $ing['alternative'] ?? null,
                    'needed_by'    => [],
                    'recipe_count' => 0,
                ];
            } else {
                // Escalate tier if any recipe considers this ingredient critical
                if (($tierRank[$tier] ?? 0) > ($tierRank[$missingMap[$foodNorm]['tier']] ?? 0)) {
                    $missingMap[$foodNorm]['tier'] = $tier;
                }
                if ($missingMap[$foodNorm]['alternative'] === null && !empty($ing['alternative'])) {
                    $missingMap[$foodNorm]['alternative'] = $ing['alternative'];
                }
            }

            $missingMap[$foodNorm]['needed_by'][] = [
                'slug'     => (string)$rec['slug'],
                'title'    => $title,
                'qty'      => (string)($ing['qty'] ?? ''),
                'unit'     => (string)($ing['unit'] ?? ''),
                'raw_line' => (string)($ing['raw_line'] ?? ''),
            ];
            $missingMap[$foodNorm]['recipe_count'] = count(array_unique(array_column($missingMap[$foodNorm]['needed_by'], 'slug')));
        }
    }

    $critical = [];
    $possibleAlts = [];
    $optional = [];
    foreach ($missingMap as $item) {
        if ($item['tier'] === 'critical') {
            $critical[] = $item;
        } elseif ($item['tier'] === 'possible_alt') {
            $possibleAlts[] = $item;
        } else {
            $optional[] = $item;
        }
    }

    $sortMissing = static function (array $a, array $b): int {
        if ($b['recipe_count'] !== $a['recipe_count']) {
            return $b['recipe_count'] <=> $a['recipe_count'];
        }
        return strcasecmp($a['food_name'], $b['food_name']);
    };
    usort($critical, $sortMissing);
    usort($possibleAlts, $sortMissing);
    usort($optional, $sortMissing);

    $sharedList = array_values(array_filter($sharedPantry, static fn(array $p): bool => count($p['recipes']) >= 2));

    return [
        'success'                => true,
        'recipes'                => $resolvedRecipes,
        'not_found_slugs'        => $notFound,
        'counts'                 => [
            'recipes'       => count($resolvedRecipes),
            'critical'      => count($critical),
            'possible_alts' => count($possibleAlts),
            'optional'      => count($optional),
        ],
        'shopping_critical'      => $critical,
        'shopping_possible_alts' => $possibleAlts,
        'shopping_optional'      => $optional,
        'in_pantry_shared'       => $sharedList,
    ];
}

/**
 * One-shot compact meal-planner snapshot (`GET ?action=meal_planner_context`).
 * Combines expiring inventory, top cookable / 1-away Mealie recipes, and active
 * shopping list items into one small LLM-friendly JSON response.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mealPlannerBuildContext(PDO $db, array $params = [], ?string $todayIso = null): array {
    $expDays = max(1, min(30, (int)($params['expiring_days'] ?? 7)));
    $recipeLimit = max(1, min(20, (int)($params['recipe_limit'] ?? 8)));
    $base = $todayIso !== null ? new DateTimeImmutable($todayIso) : new DateTimeImmutable('today');
    $cutoff = $base->modify('+' . $expDays . ' days')->format('Y-m-d');

    $activeCount = 0;
    $expiringSoon = [];
    try {
        $activeCount = (int)$db->query('SELECT COUNT(*) FROM inventory WHERE quantity > 0')->fetchColumn();
        $st = $db->prepare(
            "SELECT i.id, i.product_id, p.name, p.category, i.quantity, p.unit, i.location, i.expiry_date
             FROM inventory i
             JOIN products p ON i.product_id = p.id
             WHERE i.quantity > 0
               AND COALESCE(p.is_medical, 0) = 0
               AND i.expiry_date IS NOT NULL
               AND TRIM(i.expiry_date) != ''
               AND SUBSTR(i.expiry_date, 1, 10) <= ?
             ORDER BY i.expiry_date ASC, p.name ASC
             LIMIT 30"
        );
        $st->execute([$cutoff]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $expiringSoon[] = [
                'id'          => (int)$r['id'],
                'product_id'  => (int)$r['product_id'],
                'name'        => (string)$r['name'],
                'category'    => (string)($r['category'] ?? ''),
                'quantity'    => (float)$r['quantity'],
                'unit'        => (string)($r['unit'] ?? ''),
                'location'    => (string)($r['location'] ?? ''),
                'expiry_date' => substr((string)$r['expiry_date'], 0, 10),
            ];
        }
    } catch (Throwable $e) { /* minimal schema fallback */ }

    $shopping = [];
    try {
        $sRows = $db->query(
            'SELECT rowid AS id, name, specification FROM shopping_list ORDER BY sort_order ASC, added_at ASC LIMIT 50'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sRows as $sr) {
            $shopping[] = [
                'id'            => (int)$sr['id'],
                'name'          => (string)($sr['name'] ?? ''),
                'specification' => (string)($sr['specification'] ?? ''),
            ];
        }
    } catch (Throwable $e) { /* shopping_list optional in minimal test DBs */ }

    $compactRecipe = static function (array $r): array {
        return [
            'slug'            => (string)($r['slug'] ?? ''),
            'title'           => (string)($r['title'] ?? ''),
            'total_minutes'   => $r['total_minutes'] ?? null,
            'tags'            => (array)($r['tags'] ?? []),
            'coverage_pct'    => (int)($r['coverage_pct'] ?? 0),
            'missing_count'   => (int)($r['missing_count'] ?? 0),
            'expiring_hits'   => (int)($r['expiring_hits'] ?? 0),
            'missing_preview' => (array)($r['missing_preview'] ?? []),
        ];
    };

    $common = [
        'include_facets' => '0',
        'expiring_first' => '1',
        'per_page'       => $recipeLimit,
    ];
    foreach (['tags', 'tag', 'category', 'max_time'] as $passthrough) {
        if (isset($params[$passthrough]) && trim((string)$params[$passthrough]) !== '') {
            $common[$passthrough] = (string)$params[$passthrough];
        }
    }

    $cookable = [];
    $almostReady = [];
    $recipeCounts = ['cookable' => 0, 'one_away' => 0, 'all' => 0];
    try {
        $cRes = recipeCatalogQuery($db, array_merge($common, ['filter' => 'cookable']));
        $cookable = array_map($compactRecipe, (array)($cRes['recipes'] ?? []));
        $recipeCounts = [
            'all'      => (int)($cRes['counts']['all'] ?? 0),
            'cookable' => (int)($cRes['counts']['cookable'] ?? 0),
            'one_away' => (int)($cRes['counts']['one_away'] ?? 0),
        ];

        $oRes = recipeCatalogQuery($db, array_merge($common, ['filter' => 'one_away']));
        $almostReady = array_map($compactRecipe, (array)($oRes['recipes'] ?? []));
    } catch (Throwable $e) { /* Mealie index not configured */ }

    return [
        'success'              => true,
        'as_of'                => $base->format('Y-m-d'),
        'expiring_window_days' => $expDays,
        'counts'               => [
            'active_inventory' => $activeCount,
            'expiring_soon'    => count($expiringSoon),
            'shopping_list'    => count($shopping),
            'cookable_recipes' => $recipeCounts['cookable'],
            'one_away_recipes' => $recipeCounts['one_away'],
        ],
        'expiring_soon'        => $expiringSoon,
        'cookable_recipes'     => $cookable,
        'almost_ready_recipes' => $almostReady,
        'shopping_list'        => $shopping,
    ];
}
