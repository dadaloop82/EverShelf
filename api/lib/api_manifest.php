<?php
/**
 * EverShelf — Self-describing API manifest (`GET ?action=api_manifest`) and
 * compact/filtered inventory projection helpers for AI assistants, MCP bridges,
 * and local automations.
 *
 * Pure, read-only, zero side effects.
 */

/**
 * Apply optional AI-friendly filters (`q`, `category`, `expiring_within_days`)
 * and projection (`fields=compact`) to already-loaded inventory rows.
 *
 * Leaving all params empty returns `$rows` unchanged (100% backwards-compatible).
 *
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed>       $params
 * @return list<array<string,mixed>>
 */
function inventoryFilterAndProject(array $rows, array $params, ?string $todayIso = null): array {
    $q = mb_strtolower(trim((string)($params['q'] ?? '')), 'UTF-8');
    $category = mb_strtolower(trim((string)($params['category'] ?? '')), 'UTF-8');
    $expDaysRaw = trim((string)($params['expiring_within_days'] ?? ''));
    $expCutoff = null;
    if ($expDaysRaw !== '' && is_numeric($expDaysRaw) && (int)$expDaysRaw >= 0) {
        $base = $todayIso !== null ? new DateTimeImmutable($todayIso) : new DateTimeImmutable('today');
        $expCutoff = $base->modify('+' . (int)$expDaysRaw . ' days')->format('Y-m-d');
    }
    $compact = strtolower(trim((string)($params['fields'] ?? ''))) === 'compact';

    if ($q === '' && $category === '' && $expCutoff === null && !$compact) {
        return $rows;
    }

    $out = [];
    foreach ($rows as $row) {
        if ($category !== '' && $category !== 'all') {
            $rowCat = mb_strtolower(trim((string)($row['category'] ?? '')), 'UTF-8');
            if ($rowCat !== $category) {
                continue;
            }
        }
        if ($q !== '') {
            $hay = mb_strtolower(
                implode(' ', [
                    (string)($row['name'] ?? ''),
                    (string)($row['display_name'] ?? ''),
                    (string)($row['brand'] ?? ''),
                    (string)($row['category'] ?? ''),
                    (string)($row['location'] ?? ''),
                ]),
                'UTF-8'
            );
            if (!str_contains($hay, $q)) {
                continue;
            }
        }
        if ($expCutoff !== null) {
            $exp = substr(trim((string)($row['expiry_date'] ?? '')), 0, 10);
            if ($exp === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) || $exp > $expCutoff) {
                continue;
            }
        }

        if ($compact) {
            $out[] = [
                'id'           => isset($row['id']) ? (int)$row['id'] : null,
                'product_id'   => isset($row['product_id']) ? (int)$row['product_id'] : null,
                'name'         => (string)($row['name'] ?? ''),
                'brand'        => (string)($row['brand'] ?? ''),
                'category'     => (string)($row['category'] ?? ''),
                'quantity'     => isset($row['quantity']) ? (float)$row['quantity'] : 0.0,
                'unit'         => (string)($row['unit'] ?? ''),
                'location'     => (string)($row['location'] ?? ''),
                'expiry_date'  => (string)($row['expiry_date'] ?? ''),
                'opened_at'    => $row['opened_at'] ?? null,
            ];
        } else {
            $out[] = $row;
        }
    }

    return $out;
}

/**
 * Lightweight, machine-readable manifest of EverShelf's AI-relevant read & query
 * actions so local LLMs, MCP servers, and automations can discover exact action
 * names, headers, and query parameters without guesswork.
 *
 * @return array<string,mixed>
 */
function evershelfBuildApiManifest(): array {
    return [
        'success' => true,
        'schema_version' => 1,
        'endpoint' => '/api/index.php?action=<action>',
        'auth' => [
            'headers' => ['X-API-Token', 'X-EverShelf-Request: 1'],
            'note'    => 'Pass API_TOKEN in X-API-Token when API authentication is enabled.',
        ],
        'actions' => [
            'api_manifest' => [
                'method' => 'GET',
                'description' => 'Returns this machine-readable API manifest.',
                'params' => [],
            ],
            'inventory_list' => [
                'method' => 'GET',
                'description' => 'List active pantry/fridge/freezer inventory with optional filters and compact projection.',
                'params' => [
                    'q'                    => 'Case-insensitive substring filter across name, brand, category, and location.',
                    'location'             => 'Exact location key filter (e.g. frigo, freezer, dispensa).',
                    'category'             => 'Exact category filter (case-insensitive).',
                    'expiring_within_days' => 'Non-negative integer; returns items with expiry_date <= today + N days.',
                    'fields'               => 'Set to "compact" for minimal AI-friendly rows (~75% smaller payload).',
                    'include_depleted'     => '1 to include low-residual rows (<=0.5 g / <=0.5 ml).',
                    'for_recipe'           => '1 to exclude medical items and include residual recipe stock.',
                ],
            ],
            'inventory_summary' => [
                'method' => 'GET',
                'description' => 'High-level counts by location and expiry urgency.',
                'params' => [],
            ],
            'mealie_catalog' => [
                'method' => 'GET',
                'description' => 'Paginated, pantry-scored Mealie recipe catalog from the local SQLite sidecar.',
                'params' => [
                    'q'                 => 'Full-text search query across recipe title, tags, categories, and ingredients.',
                    'ingredient'        => 'Comma-separated strict ingredient filter (AND-ed against recipe ingredients).',
                    'extra_ingredients' => 'Comma-separated hypothetical/on-the-counter ingredients merged in-memory for scoring.',
                    'tags'              => 'Comma-separated tag filter (up to 8). Alias: tag.',
                    'tag_mode'          => '"all" (default, AND) or "any" (OR) when multiple tags are given.',
                    'exclude_tags'      => 'Comma-separated tags to exclude (e.g. Breakfast,Dessert).',
                    'category'          => 'Single category facet filter.',
                    'filter'            => 'cookable | one_away | two_away | with_alts | all.',
                    'max_missing'       => 'Integer cap on missing ingredients (or "any").',
                    'include_alts'      => '1 to count pantry-verified possible alternatives toward missing count.',
                    'expiring_first'    => '1 to prioritize recipes using expiring-soon inventory.',
                    'max_time'          => 'Maximum total_minutes filter.',
                    'include_missing'   => 'Set to "all" to return every missing ingredient in missing_preview instead of top 3.',
                    'include_facets'    => '0 to omit facets payload for smaller responses.',
                    'sort'              => 'missing (default) | coverage | time | expiring | title.',
                    'page'              => 'Page number (default 1).',
                    'per_page'          => 'Results per page (1..60, default 24). Alias: limit.',
                ],
            ],
            'mealie_recipe' => [
                'method' => 'GET',
                'description' => 'Full Mealie recipe detail with live pantry matches, tiered missing classification, and possible alternatives.',
                'params' => [
                    'slug'              => 'Required recipe slug from mealie_catalog.',
                    'extra_ingredients' => 'Optional comma-separated hypothetical ingredients treated as available.',
                ],
            ],
            'mealie_recipe_image' => [
                'method' => 'POST',
                'description' => 'Upload (multipart) a photo for a Mealie recipe and make it the recipe image in Mealie.',
                'params' => [
                    'slug'  => 'Required recipe slug (query string or form field).',
                    'image' => 'Multipart file field: the photo (jpg, png, webp or gif, max 12 MB).',
                ],
            ],
            'mealie_status' => [
                'method' => 'GET',
                'description' => 'Mealie connection and sidecar index status.',
                'params' => [],
            ],
        ],
    ];
}
