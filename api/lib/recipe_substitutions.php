<?php
/**
 * EverShelf — Phase 5: Culinary Intelligence (Tiered Missing Classification &
 * Pantry-Verified Possible Alternatives).
 *
 * Pure, zero-migration enrichment layer. All culinary data (`optional_markers`,
 * `optional_garnishes`, `substitutions`) lives in `api/vocab/<lang>.json`
 * (`recipe_intelligence`), with optional household overrides in
 * `data/custom_substitutions.json`.
 *
 * Human-in-the-loop principle:
 *   - Substitutes are surfaced as `possible_alt` (never auto-swapped).
 *   - Title-Hero Guard: an ingredient named in the recipe title is never
 *     downgraded to `optional`.
 *   - Baking chemistry safety: leaveners/structural agents are never cross-swapped.
 */

function recipeCustomSubstitutionsPath(): string {
    $override = getenv('EVERSHELF_CUSTOM_SUBSTITUTIONS_PATH');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $root = defined('EVERSHELF_ROOT') ? EVERSHELF_ROOT : dirname(__DIR__, 2);
    return $root . '/data/custom_substitutions.json';
}

/**
 * Load `recipe_intelligence` rules for the active (or specified) language,
 * merged with any optional household overrides in `data/custom_substitutions.json`.
 *
 * @return array{optional_markers:list<string>,optional_garnishes:array<string,bool>,substitutions:array<string,list<array{alt:string,ratio:string,note:string}>>}
 */
function recipeIntelligenceRules(?string $lang = null): array {
    $vocab = function_exists('evershelfVocab') ? evershelfVocab($lang) : [];
    $raw = is_array($vocab['recipe_intelligence'] ?? null) ? $vocab['recipe_intelligence'] : [];

    $markers = [];
    foreach ((array)($raw['optional_markers'] ?? []) as $m) {
        $m = mb_strtolower(trim((string)$m));
        if ($m !== '') {
            $markers[] = $m;
        }
    }

    $garnishes = [];
    foreach ((array)($raw['optional_garnishes'] ?? []) as $g) {
        $g = mb_strtolower(trim((string)$g));
        if ($g !== '') {
            $garnishes[$g] = true;
        }
    }

    $subs = [];
    $normalizeSubList = static function (array $entries): array {
        $out = [];
        foreach ($entries as $e) {
            if (is_string($e) && trim($e) !== '') {
                $out[] = ['alt' => mb_strtolower(trim($e)), 'ratio' => '1:1', 'note' => ''];
            } elseif (is_array($e) && trim((string)($e['alt'] ?? '')) !== '') {
                $out[] = [
                    'alt'   => mb_strtolower(trim((string)$e['alt'])),
                    'ratio' => trim((string)($e['ratio'] ?? '1:1')) ?: '1:1',
                    'note'  => trim((string)($e['note'] ?? '')),
                ];
            }
        }
        return $out;
    };

    foreach ((array)($raw['substitutions'] ?? []) as $key => $list) {
        $k = mb_strtolower(trim((string)$key));
        if ($k !== '' && is_array($list)) {
            $subs[$k] = $normalizeSubList($list);
        }
    }

    // Optional household overrides (survive upgrades; never touch app files)
    $customPath = recipeCustomSubstitutionsPath();
    if (is_file($customPath)) {
        $custom = json_decode((string)@file_get_contents($customPath), true);
        if (is_array($custom)) {
            foreach ($custom as $key => $list) {
                $k = mb_strtolower(trim((string)$key));
                if ($k !== '' && is_array($list)) {
                    $customEntries = $normalizeSubList($list);
                    // Prepend household preferences ahead of built-in defaults
                    $subs[$k] = array_merge($customEntries, $subs[$k] ?? []);
                }
            }
        }
    }

    return [
        'optional_markers'   => $markers,
        'optional_garnishes' => $garnishes,
        'substitutions'      => $subs,
    ];
}

/**
 * Title-Hero Guard: true when the ingredient's food word appears in the recipe title
 * (e.g. "cilantro" in "Cilantro Lime Rice", "garlic" in "Garlic Butter Chicken").
 */
function recipeIngredientIsTitleHero(string $foodName, string $recipeTitle): bool {
    $food = mb_strtolower(trim($foodName));
    $title = mb_strtolower(trim($recipeTitle));
    if ($food === '' || $title === '') {
        return false;
    }
    if (str_contains($title, $food)) {
        return true;
    }
    if (function_exists('recipeMatchTokens') && function_exists('recipeTokensMatch')) {
        $foodTokens = recipeMatchTokens($food);
        $titleTokens = recipeMatchTokens($title);
        if (!empty($foodTokens) && !empty($titleTokens)) {
            // Check noun head (last token for head-final like EN, or all significant food tokens)
            foreach ($foodTokens as $ft) {
                if (mb_strlen($ft, 'UTF-8') < 3) {
                    continue;
                }
                foreach ($titleTokens as $tt) {
                    if (recipeTokensMatch($ft, $tt)) {
                        return true;
                    }
                }
            }
        }
    }
    return false;
}

/**
 * True when the raw ingredient line carries a localized optional/garnish marker
 * (e.g. "(optional)", "for garnish", "to serve", "facoltativo", "per guarnire").
 */
function recipeRawLineHasOptionalMarker(string $rawLine, array $rules): bool {
    $lower = mb_strtolower(trim($rawLine));
    if ($lower === '') {
        return false;
    }
    foreach ($rules['optional_markers'] as $marker) {
        if ($marker !== '' && str_contains($lower, $marker)) {
            return true;
        }
    }
    return false;
}

/**
 * Find the first culinary substitute for `$foodName` that is currently in stock.
 *
 * `$stockedByPid`: array<int, array{product_id:int, name:string, location?:string, quantity?:float, unit?:string}>
 *
 * @return ?array{alt:string,product_id:int,product_name:string,location:string,ratio:string,note:string}
 */
function recipeFindPossibleAlternative(string $foodName, array $stockedByPid, ?array $rules = null): ?array {
    $rules = $rules ?? recipeIntelligenceRules();
    $key = mb_strtolower(trim($foodName));
    $candidates = $rules['substitutions'][$key] ?? [];
    if (empty($candidates)) {
        return null;
    }

    $threshold = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? (int)RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
    foreach ($candidates as $cand) {
        $altName = (string)$cand['alt'];
        $best = null;
        $bestScore = 0;
        $bestLen = PHP_INT_MAX;
        foreach ($stockedByPid as $pid => $meta) {
            $pName = (string)($meta['name'] ?? '');
            if ($pName === '') {
                continue;
            }
            $score = function_exists('recipeScorePantryMatch')
                ? recipeScorePantryMatch($altName, $pName)
                : (str_contains(mb_strtolower($pName), $altName) ? 90 : 0);
            $len = mb_strlen($pName, 'UTF-8');
            if ($score >= $threshold && ($score > $bestScore || ($score === $bestScore && $len < $bestLen))) {
                $bestScore = $score;
                $bestLen = $len;
                $best = $meta;
            }
        }
        if ($best !== null) {
            return [
                'alt'          => $altName,
                'product_id'   => (int)$best['product_id'],
                'product_name' => (string)$best['name'],
                'location'     => (string)($best['location'] ?? ''),
                'ratio'        => (string)$cand['ratio'],
                'note'         => (string)$cand['note'],
            ];
        }
    }
    return null;
}

/**
 * Classify one missing ingredient into `possible_alt`, `optional`, or `critical`.
 *
 * @return array{tier:string,reason:string,alternative:?array}
 */
function recipeClassifyMissingIngredient(
    string $recipeTitle,
    string $foodName,
    string $rawLine,
    array $stockedByPid,
    ?array $rules = null
): array {
    $rules = $rules ?? recipeIntelligenceRules();
    $foodNorm = mb_strtolower(trim($foodName));
    $isHero = recipeIngredientIsTitleHero($foodName, $recipeTitle);

    // 1. Check pantry-verified possible alternatives first (human must still verify/confirm)
    $alt = recipeFindPossibleAlternative($foodName, $stockedByPid, $rules);
    if ($alt !== null) {
        return [
            'tier'        => 'possible_alt',
            'reason'      => $isHero ? 'title_hero_with_alt' : 'pantry_alternative',
            'alternative' => $alt,
        ];
    }

    // 2. Title-Hero Guard: if named in the title, never downgrade to optional
    if ($isHero) {
        return [
            'tier'        => 'critical',
            'reason'      => 'title_hero',
            'alternative' => null,
        ];
    }

    // 3. Explicit optional/garnish marker in raw recipe line
    if (recipeRawLineHasOptionalMarker($rawLine, $rules)) {
        return [
            'tier'        => 'optional',
            'reason'      => 'marked_optional',
            'alternative' => null,
        ];
    }

    // 4. Known finishing garnish in active locale vocabulary
    if (isset($rules['optional_garnishes'][$foodNorm])) {
        return [
            'tier'        => 'optional',
            'reason'      => 'garnish',
            'alternative' => null,
        ];
    }

    return [
        'tier'        => 'critical',
        'reason'      => 'required',
        'alternative' => null,
    ];
}
