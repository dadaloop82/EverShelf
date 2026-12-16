<?php
/**
 * EverShelf — Household nutrition profiles for the AI chef (issue #287).
 *
 * A household is several eaters, not one: what feeds a keto adult is not what an allergic child
 * may eat. This module is the ONE source of the rules:
 *   - the `household_members` table (local SQLite, never `.env`, never in a public/demo path);
 *   - the fixed, translated vocabulary of allergens and diets (labels in `translations/*.json`,
 *     matching terms in `api/vocab/<lang>.json` → `household`, every locale shipped together);
 *   - the prompt block the recipe generator and the chat chef receive;
 *   - the post-answer validator: a recipe that names a declared allergen is refused, never
 *     served silently;
 *   - the provenance attached to a recipe (`household_profiles`) so the sheet says who it was
 *     built for.
 *
 * The vocabulary is DATA: this file contains no food word.
 */

function householdAllergenKeys(): array {
    return [
        'gluten', 'crustaceans', 'eggs', 'fish', 'peanuts', 'soybeans', 'milk',
        'nuts', 'celery', 'mustard', 'sesame', 'sulphites', 'lupin', 'molluscs',
    ];
}

function householdDietKeys(): array {
    return ['omnivore', 'vegetarian', 'vegan', 'pescatarian', 'keto', 'gluten_free'];
}

function householdAgeBands(): array {
    return ['', 'child', 'teen', 'adult', 'senior'];
}

/** Ensure the household_members table exists (called from migrateDB / healthEnsureTables). */
function householdEnsureTables(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS household_members (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        age_band TEXT NOT NULL DEFAULT '',
        diet TEXT NOT NULL DEFAULT 'omnivore',
        kcal_target INTEGER,
        allergies_json TEXT NOT NULL DEFAULT '[]',
        avoid_json TEXT NOT NULL DEFAULT '[]',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
}

function householdMemberNormalize(array $row): array {
    $allergies = json_decode((string)($row['allergies_json'] ?? '[]'), true);
    if (!is_array($allergies)) {
        $allergies = [];
    }
    $allergies = array_values(array_unique(array_intersect(householdAllergenKeys(), array_map(
        static fn($v) => strtolower(trim((string)$v)),
        $allergies
    ))));
    $avoid = json_decode((string)($row['avoid_json'] ?? '[]'), true);
    if (!is_array($avoid)) {
        $avoid = [];
    }
    $avoid = array_values(array_filter(array_map(
        static fn($v) => trim((string)$v),
        $avoid
    ), static fn($v) => $v !== ''));
    $diet = (string)($row['diet'] ?? 'omnivore');
    $age = (string)($row['age_band'] ?? '');
    return [
        'id'          => (int)($row['id'] ?? 0),
        'name'        => (string)($row['name'] ?? ''),
        'age_band'    => in_array($age, householdAgeBands(), true) ? $age : '',
        'diet'        => in_array($diet, householdDietKeys(), true) ? $diet : 'omnivore',
        'kcal_target' => ($row['kcal_target'] ?? null) !== null ? (int)$row['kcal_target'] : null,
        'allergies'   => $allergies,
        'avoid'       => array_slice($avoid, 0, 20),
    ];
}

/** @return list<array<string,mixed>> */
function householdMembersList(PDO $db): array {
    householdEnsureTables($db);
    $rows = $db->query('SELECT * FROM household_members ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return array_map('householdMemberNormalize', $rows);
}

/**
 * The profiles at the table: explicit diner ids, or everybody when none is given.
 *
 * @param mixed $requestedIds list<int>|null
 * @return list<array<string,mixed>>
 */
function householdResolveDiners(PDO $db, $requestedIds = null): array {
    $all = householdMembersList($db);
    if (!$all) {
        return [];
    }
    if (is_array($requestedIds)) {
        $ids = array_values(array_filter(array_map('intval', $requestedIds), static fn($i) => $i > 0));
        if ($ids) {
            $picked = array_values(array_filter($all, static fn($m) => in_array((int)$m['id'], $ids, true)));
            if ($picked) {
                return $picked;
            }
        }
    }
    return $all;
}

/**
 * Create, update or delete one member.
 *
 * @return array{success:bool,error_key?:string,member?:array<string,mixed>|null,members?:list<array<string,mixed>>}
 */
function householdMemberSave(PDO $db, array $input): array {
    householdEnsureTables($db);
    $id = (int)($input['id'] ?? 0);

    if (!empty($input['delete'])) {
        if ($id > 0) {
            $db->prepare('DELETE FROM household_members WHERE id = ?')->execute([$id]);
        }
        return ['success' => true, 'members' => householdMembersList($db)];
    }

    $name = trim((string)($input['name'] ?? ''));
    if ($name === '' || mb_strlen($name, 'UTF-8') > 80) {
        return ['success' => false, 'error_key' => 'household.error_name_required'];
    }
    $diet = strtolower(trim((string)($input['diet'] ?? 'omnivore')));
    if ($diet === '') {
        $diet = 'omnivore';
    }
    if (!in_array($diet, householdDietKeys(), true)) {
        return ['success' => false, 'error_key' => 'household.error_diet'];
    }
    $age = trim((string)($input['age_band'] ?? ''));
    if (!in_array($age, householdAgeBands(), true)) {
        $age = '';
    }

    $allergiesIn = $input['allergies'] ?? [];
    if (is_string($allergiesIn)) {
        $allergiesIn = preg_split('/[,;\s]+/u', $allergiesIn) ?: [];
    }
    if (!is_array($allergiesIn)) {
        $allergiesIn = [];
    }
    $allergies = [];
    foreach ($allergiesIn as $a) {
        $a = strtolower(trim((string)$a));
        if ($a === '') {
            continue;
        }
        if (!in_array($a, householdAllergenKeys(), true)) {
            return ['success' => false, 'error_key' => 'household.error_allergen'];
        }
        $allergies[] = $a;
    }
    $allergies = array_values(array_unique($allergies));

    $avoidIn = $input['avoid'] ?? [];
    if (is_string($avoidIn)) {
        $avoidIn = preg_split('/[,;\n]+/u', $avoidIn) ?: [];
    }
    if (!is_array($avoidIn)) {
        $avoidIn = [];
    }
    $avoid = [];
    foreach ($avoidIn as $v) {
        $v = trim((string)$v);
        if ($v !== '' && mb_strlen($v, 'UTF-8') <= 60) {
            $avoid[] = $v;
        }
    }
    $avoid = array_values(array_unique(array_slice($avoid, 0, 20)));

    $kcal = null;
    if (isset($input['kcal_target']) && $input['kcal_target'] !== '' && is_numeric($input['kcal_target'])) {
        $kcal = (int)$input['kcal_target'];
        if ($kcal < 500 || $kcal > 6000) {
            $kcal = null;
        }
    }

    $now = date('Y-m-d H:i:s');
    $allergiesJson = json_encode($allergies, JSON_UNESCAPED_UNICODE);
    $avoidJson = json_encode($avoid, JSON_UNESCAPED_UNICODE);

    if ($id > 0) {
        $exists = $db->prepare('SELECT id FROM household_members WHERE id = ?');
        $exists->execute([$id]);
        $foundId = (int)$exists->fetchColumn();
        $exists->closeCursor();
        if ($foundId <= 0) {
            return ['success' => false, 'error_key' => 'household.error_not_found'];
        }
        $db->prepare('UPDATE household_members SET name = ?, age_band = ?, diet = ?, kcal_target = ?, allergies_json = ?, avoid_json = ?, updated_at = ? WHERE id = ?')
            ->execute([$name, $age, $diet, $kcal, $allergiesJson, $avoidJson, $now, $id]);
        $savedId = $id;
    } else {
        $count = (int)$db->query('SELECT COUNT(*) FROM household_members')->fetchColumn();
        if ($count >= 12) {
            return ['success' => false, 'error_key' => 'household.error_too_many'];
        }
        $db->prepare('INSERT INTO household_members (name, age_band, diet, kcal_target, allergies_json, avoid_json, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$name, $age, $diet, $kcal, $allergiesJson, $avoidJson, $now, $now]);
        $savedId = (int)$db->lastInsertId();
    }

    $members = householdMembersList($db);
    $member = null;
    foreach ($members as $m) {
        if ((int)$m['id'] === $savedId) {
            $member = $m;
            break;
        }
    }
    return ['success' => true, 'member' => $member, 'members' => $members];
}


/**
 * Multilingual matching terms for the allergen / diet vocabulary.
 *
 * Every shipped vocabulary contributes its own language's words, so an Italian recipe is read
 * against an English household's allergy list too. Allergen keys and diet keys are fixed; the
 * words are data (`api/vocab/<lang>.json` → `household`).
 *
 * @return array<string,list<string>>|list<string>
 */
function householdVocabTerms(string $group, ?string $key = null) {
    static $cache = [];
    if (!isset($cache[$group])) {
        $merged = [];
        foreach (glob(__DIR__ . '/../vocab/*.json') ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            $node = is_array($data) ? ($data['household'][$group] ?? null) : null;
            if (!is_array($node)) {
                continue;
            }
            foreach ($node as $k => $terms) {
                if (!is_array($terms)) {
                    continue;
                }
                foreach ($terms as $term) {
                    $t = trim((string)$term);
                    if ($t !== '') {
                        $merged[(string)$k][mb_strtolower($t, 'UTF-8')] = true;
                    }
                }
            }
        }
        foreach ($merged as $k => $set) {
            $merged[$k] = array_keys($set);
        }
        $cache[$group] = $merged;
    }
    if ($key !== null) {
        return $cache[$group][$key] ?? [];
    }
    return $cache[$group];
}

function householdFoldText(string $text): string {
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
    if (function_exists('vocabFold')) {
        $text = vocabFold($text);
    } else {
        $text = mb_strtolower($text, 'UTF-8');
    }
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return ' ' . trim($text) . ' ';
}

function householdTextHasTerm(string $foldedText, string $term): bool {
    $termFolded = householdFoldText($term);
    $needle = trim($termFolded);
    if ($needle === '') {
        return false;
    }
    // Scripts written without spaces (Chinese) have no word boundary to match.
    if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $needle)) {
        return mb_strpos($foldedText, $needle) !== false;
    }
    return mb_strpos($foldedText, ' ' . $needle . ' ') !== false;
}

/** Allergen keys a diet forbids outright. */
function householdProfileDietAllergens(string $diet): array {
    return match ($diet) {
        'gluten_free' => ['gluten'],
        'vegan'       => ['milk', 'eggs', 'fish', 'crustaceans', 'molluscs'],
        'vegetarian'  => ['fish', 'crustaceans', 'molluscs'],
        default       => [],
    };
}


/**
 * Hard-validate a recipe against the diners' profiles.
 *
 * The answer is read whole (title + ingredient names + steps) so an allergen that slipped into
 * the prose without being listed is still caught. Returns one row per member/kind/key:
 * `['member_id','name','type'=>'allergen'|'diet'|'avoid'|'kcal','key','term']`.
 *
 * @param list<array<string,mixed>> $diners
 * @return list<array<string,mixed>>
 */
function householdRecipeViolations(array $recipe, array $diners): array {
    if (!$diners) {
        return [];
    }
    $textParts = [];
    foreach ((array)($recipe['ingredients'] ?? []) as $ing) {
        if (is_array($ing) && trim((string)($ing['name'] ?? '')) !== '') {
            $textParts[] = (string)$ing['name'];
        }
    }
    $textParts[] = (string)($recipe['title'] ?? '');
    foreach ((array)($recipe['steps'] ?? []) as $step) {
        if (is_string($step) && trim($step) !== '') {
            $textParts[] = $step;
        }
    }
    $folded = householdFoldText(implode(' ', $textParts));
    $allergenTerms = householdVocabTerms('allergens');
    $dietTerms = householdVocabTerms('diet_terms');

    $violations = [];
    foreach ($diners as $member) {
        $memberId = (int)($member['id'] ?? 0);
        $name = (string)($member['name'] ?? '');
        $seen = [];

        $checkTerms = static function (string $type, string $key, array $terms) use (
            $folded, $memberId, $name, &$violations, &$seen
        ): void {
            $dedupe = $type . '|' . $key;
            if (isset($seen[$dedupe])) {
                return;
            }
            foreach ($terms as $term) {
                if (householdTextHasTerm($folded, (string)$term)) {
                    $seen[$dedupe] = true;
                    $violations[] = [
                        'member_id' => $memberId,
                        'name'      => $name,
                        'type'      => $type,
                        'key'       => $key,
                        'term'      => (string)$term,
                    ];
                    return;
                }
            }
        };

        foreach ((array)($member['allergies'] ?? []) as $allergenKey) {
            $checkTerms('allergen', (string)$allergenKey, $allergenTerms[(string)$allergenKey] ?? []);
        }

        $diet = (string)($member['diet'] ?? 'omnivore');
        if ($diet !== '' && $diet !== 'omnivore') {
            foreach (householdProfileDietAllergens($diet) as $allergenKey) {
                $checkTerms('diet', $diet, $allergenTerms[$allergenKey] ?? []);
            }
            $checkTerms('diet', $diet, $dietTerms[$diet] ?? []);
        }

        foreach ((array)($member['avoid'] ?? []) as $avoidTerm) {
            if (householdTextHasTerm($folded, (string)$avoidTerm)) {
                $violations[] = [
                    'member_id' => $memberId,
                    'name'      => $name,
                    'type'      => 'avoid',
                    'key'       => (string)$avoidTerm,
                    'term'      => (string)$avoidTerm,
                ];
            }
        }

        $kcalTarget = (int)($member['kcal_target'] ?? 0);
        if ($kcalTarget > 0) {
            $recipeKcal = (int)($recipe['nutrition']['kcal'] ?? 0);
            if ($recipeKcal > $kcalTarget) {
                $violations[] = [
                    'member_id' => $memberId,
                    'name'      => $name,
                    'type'      => 'kcal',
                    'key'       => (string)$kcalTarget,
                    'term'      => (string)$recipeKcal,
                ];
            }
        }
    }
    return $violations;
}


/** Prompt constraints block for one generation/chat call (empty when no diners). */
function householdPromptBlock(array $diners, string $lang = 'en'): string {
    if (!$diners) {
        return '';
    }
    $lines = [];
    foreach ($diners as $m) {
        $parts = [];
        $diet = (string)($m['diet'] ?? 'omnivore');
        $dietLine = evershelfPromptText($lang, 'recipe_extra.household_diet_' . $diet, [], '');
        if ($dietLine !== '') {
            $parts[] = $dietLine;
        }
        if (!empty($m['allergies'])) {
            $labels = [];
            foreach ((array)$m['allergies'] as $key) {
                $labels[] = evershelfPromptText($lang, 'recipe_extra.household_allergen_' . $key, [], (string)$key);
            }
            $parts[] = evershelfPromptText($lang, 'recipe_extra.household_allergies', ['items' => implode(', ', $labels)]);
        }
        if (!empty($m['avoid'])) {
            $parts[] = evershelfPromptText($lang, 'recipe_extra.household_avoid', ['items' => implode(', ', (array)$m['avoid'])]);
        }
        if (!empty($m['kcal_target'])) {
            $parts[] = evershelfPromptText($lang, 'recipe_extra.household_kcal', ['kcal' => (string)$m['kcal_target']]);
        }
        $lines[] = '- ' . (string)$m['name'] . ': ' . implode('; ', $parts);
    }
    if (!$lines) {
        return '';
    }
    return "\n\n" . evershelfPromptText($lang, 'recipe_extra.household_block_header') . "\n"
        . implode("\n", $lines) . "\n"
        . evershelfPromptText($lang, 'recipe_extra.household_block_rule');
}

/**
 * Attach the profile provenance the recipe sheet prints (names only; no dates or private data).
 *
 * @param list<array<string,mixed>> $diners
 */
function householdAttachProvenance(array &$recipe, array $diners): void {
    if (!$diners) {
        return;
    }
    $profiles = [];
    foreach ($diners as $m) {
        $profiles[] = [
            'id'          => (int)($m['id'] ?? 0),
            'name'        => (string)($m['name'] ?? ''),
            'diet'        => (string)($m['diet'] ?? 'omnivore'),
            'allergies'   => array_values((array)($m['allergies'] ?? [])),
            'kcal_target' => ($m['kcal_target'] ?? null) !== null ? (int)$m['kcal_target'] : null,
        ];
    }
    $recipe['household_profiles'] = $profiles;
}

/** One localized sentence naming what failed a profile (used in the refusal message). */
function householdViolationDetails(array $violations, string $lang = 'en'): string {
    $parts = [];
    foreach ($violations as $v) {
        $label = (string)($v['name'] ?? '');
        $type = (string)($v['type'] ?? '');
        $key = (string)($v['key'] ?? '');
        if ($type === 'allergen') {
            $label .= ': ' . evershelfPromptText($lang, 'recipe_extra.household_allergen_' . $key, [], $key);
        } elseif ($type === 'diet') {
            $label .= ': ' . evershelfPromptText($lang, 'recipe_extra.household_diet_' . $key, [], $key);
        } elseif ($type === 'avoid') {
            $label .= ': ' . $key;
        } elseif ($type === 'kcal') {
            $label .= ': ' . $key . ' kcal';
        }
        $parts[$label] = true;
    }
    return implode('; ', array_keys($parts));
}

/** Localized refusal text when the profiles cannot be satisfied. */
function householdViolationMessage(array $violations, string $lang = 'en'): string {
    return evershelfTr('household.error_constraint', $lang, [
        'details' => householdViolationDetails($violations, $lang),
    ]);
}

