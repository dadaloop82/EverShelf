<?php
/**
 * EverShelf — Weekly visual meal planner (issue #283).
 *
 * A 7-day grid (lunch / dinner) where recipes are assigned to slots, each cell is checked
 * against the live pantry and the whole week's missing ingredients can be pushed to the
 * shopping list in one pass. Read-only Mealie and Tandoor imports reuse the same picker.
 *
 * Pure compute + SQLite storage; the schema lives in `meal_plan_entries` (migrated by
 * `mealPlannerEnsureTables()`, called from `migrateDB`). The shopping write goes through
 * `shoppingAddItemsCore()` so the generic names, Bring! sync, blocklist and HA webhook behave
 * exactly like a manual add.
 */

function mealPlannerSlots(): array {
    return ['lunch', 'dinner'];
}

/**
 * Servings used when a recipe brings no number of its own: the household default
 * (.env DEFAULT_PERSONS, Settings → 👥 Persone predefinite). The planner used to assume 2, so a
 * household that cooks for one scheduled every recipe «for 2» with doubled missing ingredients.
 */
function mealPlannerDefaultPersons(): int
{
    if (function_exists('recipeDefaultPersons')) {
        return recipeDefaultPersons();
    }
    return max(1, min(20, (int)(function_exists('env') ? env('DEFAULT_PERSONS', '1') : 1)));
}

function mealPlannerEnsureTables(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS meal_plan_entries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        plan_date TEXT NOT NULL,
        slot TEXT NOT NULL,
        recipe_source TEXT NOT NULL DEFAULT 'local',
        recipe_ref TEXT NOT NULL DEFAULT '',
        title TEXT NOT NULL DEFAULT '',
        portions INTEGER NOT NULL DEFAULT 2,
        total_minutes INTEGER,
        ingredients_json TEXT NOT NULL DEFAULT '[]',
        steps_json TEXT NOT NULL DEFAULT '[]',
        updated_at TEXT NOT NULL,
        UNIQUE(plan_date, slot)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_meal_plan_entries_date ON meal_plan_entries(plan_date)");
}

/** Monday of the week that contains `$date` (or today when empty). */
function mealPlannerWeekStart(string $date = ''): string {
    $date = trim($date);
    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }
    $ts = strtotime($date . ' 12:00:00');
    if ($ts === false) {
        $ts = time();
    }
    $dow = (int)date('N', $ts); // 1=Mon … 7=Sun
    return date('Y-m-d', strtotime('-' . ($dow - 1) . ' days', $ts));
}

/** @return list<string> seven ISO dates starting at `$start` (a Monday). */
function mealPlannerWeekDates(string $start): array {
    $out = [];
    $base = strtotime($start . ' 12:00:00') ?: time();
    for ($i = 0; $i < 7; $i++) {
        $out[] = date('Y-m-d', strtotime($i . ' days', $base));
    }
    return $out;
}

/** Normalize an ingredient list to `[{name, qty}]` (max 60, deduped by name). */
function mealPlannerIngredientsNormalize($raw): array {
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach (array_slice($raw, 0, 60) as $row) {
        if (is_string($row)) {
            $name = trim($row);
            $qty = '';
        } elseif (is_array($row)) {
            $name = trim((string)($row['name'] ?? $row['food_name'] ?? $row['food'] ?? ''));
            $qty = trim((string)($row['qty'] ?? $row['quantity'] ?? ''));
        } else {
            continue;
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            continue;
        }
        $key = mb_strtolower($name, 'UTF-8');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = ['name' => $name, 'qty' => mb_substr($qty, 0, 40)];
    }
    return $out;
}

function mealPlannerEntryNormalize(array $row): array {
    $ing = mealPlannerIngredientsNormalize((string)($row['ingredients_json'] ?? '[]'));
    $steps = json_decode((string)($row['steps_json'] ?? '[]'), true);
    return [
        'id'            => (int)($row['id'] ?? 0),
        'date'          => (string)($row['plan_date'] ?? ''),
        'slot'          => (string)($row['slot'] ?? ''),
        'source'        => (string)($row['recipe_source'] ?? 'local'),
        'ref'           => (string)($row['recipe_ref'] ?? ''),
        'title'         => (string)($row['title'] ?? ''),
        'portions'      => max(1, (int)($row['portions'] ?? mealPlannerDefaultPersons())),
        'total_minutes' => $row['total_minutes'] !== null ? (int)$row['total_minutes'] : null,
        'ingredients'   => $ing,
        'steps'         => is_array($steps) ? array_values(array_filter($steps, 'is_string')) : [],
        'updated_at'    => (string)($row['updated_at'] ?? ''),
    ];
}

/** Entries of one week, keyed by date → slot. */
function mealPlannerEntriesForWeek(PDO $db, string $start): array {
    mealPlannerEnsureTables($db);
    $dates = mealPlannerWeekDates($start);
    if (!$dates) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($dates), '?'));
    $st = $db->prepare("SELECT * FROM meal_plan_entries WHERE plan_date IN ({$ph}) ORDER BY plan_date ASC, slot ASC");
    $st->execute($dates);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $e = mealPlannerEntryNormalize($row);
        $out[$e['date']][$e['slot']] = $e;
    }
    return $out;
}

/**
 * Upsert / clear one slot. Accepts `{date, slot, recipe:{source, ref, title, portions,
 * ingredients, steps, total_minutes}}` or `{date, slot, clear:true}` and an optional
 * `move:true` with `{from_date, from_slot}`.
 *
 * @return array{success:bool,error?:string,entry?:array<string,mixed>|null}
 */
function mealPlannerEntrySave(PDO $db, array $input): array {
    mealPlannerEnsureTables($db);
    $date = trim((string)($input['date'] ?? ''));
    $slot = strtolower(trim((string)($input['slot'] ?? '')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($slot, mealPlannerSlots(), true)) {
        return ['success' => false, 'error' => 'invalid_slot'];
    }

    $clear = !empty($input['clear']);
    $recipe = is_array($input['recipe'] ?? null) ? $input['recipe'] : null;

    if (!empty($input['move'])) {
        $fromDate = trim((string)($input['from_date'] ?? ''));
        $fromSlot = strtolower(trim((string)($input['from_slot'] ?? '')));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) && in_array($fromSlot, mealPlannerSlots(), true)) {
            $src = $db->prepare('SELECT * FROM meal_plan_entries WHERE plan_date = ? AND slot = ?');
            $src->execute([$fromDate, $fromSlot]);
            $row = $src->fetch(PDO::FETCH_ASSOC);
            if ($row && $recipe === null && !$clear) {
                $recipe = [
                    'source'        => (string)$row['recipe_source'],
                    'ref'           => (string)$row['recipe_ref'],
                    'title'         => (string)$row['title'],
                    'portions'      => (int)$row['portions'],
                    'total_minutes' => $row['total_minutes'],
                    'ingredients'   => mealPlannerIngredientsNormalize((string)$row['ingredients_json']),
                    'steps'         => json_decode((string)$row['steps_json'], true) ?: [],
                ];
            }
            $db->prepare('DELETE FROM meal_plan_entries WHERE plan_date = ? AND slot = ?')->execute([$fromDate, $fromSlot]);
        }
    }

    if ($clear || !$recipe) {
        $db->prepare('DELETE FROM meal_plan_entries WHERE plan_date = ? AND slot = ?')->execute([$date, $slot]);
        return ['success' => true, 'entry' => null];
    }

    $source = strtolower(trim((string)($recipe['source'] ?? 'local')));
    if (!in_array($source, ['local', 'mealie', 'tandoor'], true)) {
        $source = 'local';
    }
    $title = trim((string)($recipe['title'] ?? ''));
    if ($title === '') {
        return ['success' => false, 'error' => 'missing_title'];
    }
    $title = mb_substr($title, 0, 200);
    $ref = mb_substr(trim((string)($recipe['ref'] ?? '')), 0, 200);
    $portions = max(1, min(20, (int)($recipe['portions'] ?? mealPlannerDefaultPersons())));
    $totalMinutes = isset($recipe['total_minutes']) && is_numeric($recipe['total_minutes'])
        ? max(0, (int)$recipe['total_minutes']) : null;
    $ingredients = mealPlannerIngredientsNormalize($recipe['ingredients'] ?? []);
    $steps = [];
    if (is_array($recipe['steps'] ?? null)) {
        foreach (array_slice($recipe['steps'], 0, 60) as $s) {
            if (is_string($s) && trim($s) !== '') {
                $steps[] = mb_substr(trim($s), 0, 600);
            } elseif (is_array($s) && isset($s['instruction'])) {
                $steps[] = mb_substr(trim((string)$s['instruction']), 0, 600);
            }
        }
    }
    $now = date('Y-m-d H:i:s');
    $db->prepare(
        'INSERT INTO meal_plan_entries (plan_date, slot, recipe_source, recipe_ref, title, portions, total_minutes, ingredients_json, steps_json, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(plan_date, slot) DO UPDATE SET
            recipe_source = excluded.recipe_source, recipe_ref = excluded.recipe_ref,
            title = excluded.title, portions = excluded.portions, total_minutes = excluded.total_minutes,
            ingredients_json = excluded.ingredients_json, steps_json = excluded.steps_json,
            updated_at = excluded.updated_at'
    )->execute([
        $date, $slot, $source, $ref, $title, $portions, $totalMinutes,
        json_encode($ingredients, JSON_UNESCAPED_UNICODE),
        json_encode($steps, JSON_UNESCAPED_UNICODE),
        $now,
    ]);
    $st = $db->prepare('SELECT * FROM meal_plan_entries WHERE plan_date = ? AND slot = ?');
    $st->execute([$date, $slot]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return ['success' => true, 'entry' => $row ? mealPlannerEntryNormalize($row) : null];
}

/** Map of names currently on the shopping list (name + raw_name, folded). */
function mealPlannerShoppingNameMap(PDO $db): array {
    $map = [];
    try {
        $rows = $db->query('SELECT name, raw_name FROM shopping_list')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            foreach (['name', 'raw_name'] as $k) {
                $n = mb_strtolower(trim((string)($r[$k] ?? '')), 'UTF-8');
                if ($n !== '') {
                    $map[$n] = true;
                }
            }
        }
    } catch (Throwable $e) { /* optional table */ }
    return $map;
}

/**
 * Pantry verdict of one recipe's ingredients, using the same matcher the recipe "Usa" uses
 * (`recipeScorePantryMatch()`, free staples water/salt/pepper/oil are always covered).
 *
 * @return array{status:string,ingredients:list<array<string,mixed>>,missing:list<array{name:string,qty:string}>,total:int,in_pantry:int}
 */
function mealPlannerPantryCoverage(array $ingredients, array $pantryItems, array $shoppingNames = []): array {
    $pantryNames = [];
    foreach ($pantryItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        if ((float)($item['quantity'] ?? 0) <= 0) {
            continue;
        }
        if (function_exists('isInventoryDepletedForRecipe') && isInventoryDepletedForRecipe($item)) {
            continue;
        }
        $nm = trim((string)($item['name'] ?? ''));
        if ($nm !== '') {
            $pantryNames[$nm] = true;
        }
    }
    $pantryNames = array_keys($pantryNames);
    $rows = [];
    $missing = [];
    $inPantry = 0;
    $threshold = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? (int)RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
    foreach ($ingredients as $ing) {
        $name = trim((string)($ing['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = trim((string)($ing['qty'] ?? ''));
        $isFree = function_exists('recipeIsFreeStaple') && recipeIsFreeStaple($name);
        $matchedName = '';
        $bestScore = 0;
        if (!$isFree && function_exists('recipeScorePantryMatch')) {
            foreach ($pantryNames as $pname) {
                $sc = recipeScorePantryMatch($name, (string)$pname);
                if ($sc > $bestScore) {
                    $bestScore = $sc;
                    $matchedName = (string)$pname;
                }
                if ($bestScore >= $threshold) {
                    break;
                }
            }
        }
        $inPantryRow = $isFree || ($matchedName !== '' && $bestScore >= $threshold);
        $onList = isset($shoppingNames[mb_strtolower($name, 'UTF-8')]);
        $rows[] = [
            'name'             => $name,
            'qty'              => $qty,
            'in_pantry'        => $inPantryRow,
            'free_staple'      => $isFree,
            'product_name'     => $matchedName,
            'on_shopping_list' => $onList,
        ];
        if ($inPantryRow) {
            $inPantry++;
        } else {
            $missing[] = ['name' => $name, 'qty' => $qty];
        }
    }
    $total = count($rows);
    if ($total === 0) {
        $status = 'empty';
    } elseif (empty($missing)) {
        $status = 'all';
    } elseif ($inPantry > 0) {
        $status = 'partial';
    } else {
        $status = 'none';
    }
    return [
        'status'      => $status,
        'ingredients' => $rows,
        'missing'     => $missing,
        'total'       => $total,
        'in_pantry'   => $inPantry,
    ];
}


/**
 * The whole week with per-cell verdicts.
 *
 * @return array{success:bool,start:string,days:list<string>,entries:array<string,array<string,mixed>>,verdicts:array<string,array<string,array<string,mixed>>>}
 */
function mealPlannerWeekPlan(PDO $db, string $start): array {
    $start = mealPlannerWeekStart($start);
    $entries = mealPlannerEntriesForWeek($db, $start);
    $pantry = function_exists('recipeFetchPantryItems') ? recipeFetchPantryItems($db) : [];
    $shopping = mealPlannerShoppingNameMap($db);
    $verdicts = [];
    foreach ($entries as $date => $slots) {
        foreach ($slots as $slot => $entry) {
            $verdicts[$date][$slot] = mealPlannerPantryCoverage($entry['ingredients'], $pantry, $shopping);
        }
    }
    return [
        'success'  => true,
        'start'    => $start,
        'days'     => mealPlannerWeekDates($start),
        'entries'  => $entries,
        'verdicts' => $verdicts,
    ];
}

/**
 * Deduplicated missing ingredients across the whole week (already-on-list items are flagged,
 * not dropped — the UI shows them and the add action skips them).
 *
 * @return list<array{name:string,qty:string,recipes:list<string>,recipe_count:int,on_shopping_list:bool}>
 */
function mealPlannerWeekMissing(PDO $db, string $start): array {
    $start = mealPlannerWeekStart($start);
    $entries = mealPlannerEntriesForWeek($db, $start);
    $pantry = function_exists('recipeFetchPantryItems') ? recipeFetchPantryItems($db) : [];
    $shopping = mealPlannerShoppingNameMap($db);
    $map = [];
    foreach ($entries as $slots) {
        foreach ($slots as $entry) {
            $verdict = mealPlannerPantryCoverage($entry['ingredients'], $pantry, $shopping);
            foreach ($verdict['missing'] as $m) {
                $key = mb_strtolower(trim($m['name']), 'UTF-8');
                if ($key === '') {
                    continue;
                }
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'name'             => $m['name'],
                        'qty_parts'        => [],
                        'recipes'          => [],
                        'on_shopping_list' => isset($shopping[$key]),
                    ];
                }
                $q = trim((string)$m['qty']);
                if ($q !== '' && !in_array($q, $map[$key]['qty_parts'], true)) {
                    $map[$key]['qty_parts'][] = $q;
                }
                $title = (string)$entry['title'];
                if ($title !== '' && !in_array($title, $map[$key]['recipes'], true)) {
                    $map[$key]['recipes'][] = $title;
                }
            }
        }
    }
    $out = [];
    foreach ($map as $row) {
        $out[] = [
            'name'             => $row['name'],
            'qty'              => implode(' + ', $row['qty_parts']),
            'recipes'          => $row['recipes'],
            'recipe_count'     => count($row['recipes']),
            'on_shopping_list' => $row['on_shopping_list'],
        ];
    }
    usort($out, static fn($a, $b) => ($b['recipe_count'] <=> $a['recipe_count']) ?: strcasecmp($a['name'], $b['name']));
    return $out;
}

/** Push the whole week's missing ingredients to the internal shopping list (one pass, no duplicates). */
function mealPlannerAddMissingToShopping(PDO $db, string $start): array {
    $start = mealPlannerWeekStart($start);
    $missing = mealPlannerWeekMissing($db, $start);
    $items = [];
    foreach ($missing as $m) {
        if (!empty($m['on_shopping_list'])) {
            continue;
        }
        $items[] = ['name' => $m['name'], 'specification' => (string)$m['qty']];
    }
    if (!$items) {
        return ['success' => true, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'missing' => $missing];
    }
    if (function_exists('shoppingAddItemsCore')) {
        $res = shoppingAddItemsCore($db, $items);
        return ['success' => true] + $res + ['missing' => $missing];
    }
    // Fallback for callers outside the router (tests): plain deduplicated insert.
    $added = 0;
    foreach ($items as $it) {
        $chk = $db->prepare('SELECT 1 FROM shopping_list WHERE lower(trim(name)) = lower(trim(?)) LIMIT 1');
        $chk->execute([$it['name']]);
        if ($chk->fetchColumn()) {
            continue;
        }
        $db->prepare('INSERT OR IGNORE INTO shopping_list (name, raw_name, specification) VALUES (?, ?, ?)')
            ->execute([$it['name'], $it['name'], $it['specification']]);
        $added++;
    }
    return ['success' => true, 'added' => $added, 'updated' => 0, 'skipped' => count($items) - $added, 'missing' => $missing];
}

/** Which recipe sources this install can offer (local archive always, Mealie/Tandoor when configured). */
function mealPlannerAvailableSources(): array {
    $mealie = function_exists('mealieUsable') && mealieUsable();
    return [
        ['id' => 'local', 'available' => true],
        ['id' => 'mealie', 'available' => $mealie],
        ['id' => 'tandoor', 'available' => mealPlannerTandoorConfigured()],
    ];
}

/** Read-only recipe search across the local archive, Mealie catalog and Tandoor. */
function mealPlannerRecipeSearch(PDO $db, string $source, string $q): array {
    $source = strtolower(trim($source));
    $q = trim($q);
    $limit = 20;
    if ($source === 'mealie') {
        if (!function_exists('mealieUsable') || !mealieUsable()) {
            return ['success' => true, 'source' => 'mealie', 'recipes' => []];
        }
        require_once __DIR__ . '/recipe_catalog.php';
        try {
            $res = recipeCatalogQuery($db, ['q' => $q, 'per_page' => $limit, 'include_facets' => '0']);
            $out = [];
            foreach ((array)($res['recipes'] ?? []) as $r) {
                $out[] = [
                    'source'         => 'mealie',
                    'ref'            => (string)($r['slug'] ?? ''),
                    'title'          => (string)($r['title'] ?? ''),
                    'servings'       => max(1, (int)($r['servings'] ?? mealPlannerDefaultPersons())),
                    'total_minutes'  => $r['total_minutes'] ?? null,
                    'coverage_pct'   => (int)($r['coverage_pct'] ?? 0),
                ];
            }
            return ['success' => true, 'source' => 'mealie', 'recipes' => $out];
        } catch (Throwable $e) {
            return ['success' => true, 'source' => 'mealie', 'recipes' => []];
        }
    }
    if ($source === 'tandoor') {
        return mealPlannerTandoorSearch($q);
    }
    $out = [];
    try {
        $rows = $db->query('SELECT id, meal, recipe_json FROM recipes ORDER BY id DESC LIMIT 400')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $recipe = json_decode((string)$row['recipe_json'], true);
            if (!is_array($recipe)) {
                continue;
            }
            $title = trim((string)($recipe['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            if ($q !== '' && mb_stripos($title, $q, 0, 'UTF-8') === false) {
                continue;
            }
            $out[] = [
                'source'        => 'local',
                'ref'           => (string)$row['id'],
                'title'         => $title,
                'servings'      => max(1, (int)($recipe['persons'] ?? $recipe['servings'] ?? mealPlannerDefaultPersons())),
                'total_minutes' => null,
                'meal'          => (string)($row['meal'] ?? ''),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
    } catch (Throwable $e) { /* optional archive */ }
    return ['success' => true, 'source' => 'local', 'recipes' => $out];
}

/** Read-only recipe detail (title, portions, ingredients, steps) for a picked recipe. */
function mealPlannerRecipeDetail(PDO $db, string $source, string $ref): array {
    $source = strtolower(trim($source));
    $ref = trim($ref);
    if ($ref === '') {
        return ['success' => false, 'error' => 'missing_ref'];
    }
    if ($source === 'mealie') {
        if (!function_exists('mealieUsable') || !mealieUsable()) {
            return ['success' => false, 'error' => 'mealie_unavailable'];
        }
        require_once __DIR__ . '/recipe_catalog.php';
        $res = recipeCatalogGetDetail($db, $ref);
        if (empty($res['success']) || empty($res['recipe'])) {
            return ['success' => false, 'error' => 'recipe_not_found'];
        }
        $r = $res['recipe'];
        $ing = [];
        foreach ((array)($r['ingredients'] ?? []) as $i) {
            $qty = trim((string)($i['qty'] ?? ''));
            $unit = trim((string)($i['unit'] ?? ''));
            if ($unit !== '' && !str_contains($qty, $unit)) {
                $qty = trim($qty . ' ' . $unit);
            }
            $ing[] = ['name' => (string)($i['food_name'] ?? $i['name'] ?? ''), 'qty' => $qty];
        }
        return ['success' => true, 'recipe' => [
            'source'        => 'mealie',
            'ref'           => (string)($r['slug'] ?? $ref),
            'title'         => (string)($r['title'] ?? ''),
            'portions'      => max(1, (int)($r['servings'] ?? mealPlannerDefaultPersons())),
            'total_minutes' => $r['total_minutes'] ?? null,
            'ingredients'   => mealPlannerIngredientsNormalize($ing),
            'steps'         => array_values(array_filter((array)($r['steps'] ?? []), 'is_string')),
        ]];
    }
    if ($source === 'tandoor') {
        return mealPlannerTandoorDetail($ref);
    }
    // Local recipe archive.
    try {
        $st = $db->prepare('SELECT id, meal, recipe_json FROM recipes WHERE id = ?');
        $st->execute([(int)$ref]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $row = false;
    }
    if (!$row) {
        return ['success' => false, 'error' => 'recipe_not_found'];
    }
    $recipe = json_decode((string)$row['recipe_json'], true);
    if (!is_array($recipe)) {
        return ['success' => false, 'error' => 'recipe_not_found'];
    }
    $ing = [];
    foreach ((array)($recipe['ingredients'] ?? []) as $i) {
        if (is_array($i)) {
            $ing[] = ['name' => (string)($i['name'] ?? ''), 'qty' => (string)($i['qty'] ?? '')];
        } elseif (is_string($i)) {
            $ing[] = ['name' => $i, 'qty' => ''];
        }
    }
    $steps = [];
    foreach ((array)($recipe['steps'] ?? []) as $s) {
        if (is_string($s)) {
            $steps[] = $s;
        } elseif (is_array($s) && isset($s['instruction'])) {
            $steps[] = (string)$s['instruction'];
        }
    }
    return ['success' => true, 'recipe' => [
        'source'        => 'local',
        'ref'           => (string)$row['id'],
        'title'         => (string)($recipe['title'] ?? ''),
        'portions'      => max(1, (int)($recipe['persons'] ?? $recipe['servings'] ?? mealPlannerDefaultPersons())),
        'total_minutes' => null,
        'ingredients'   => mealPlannerIngredientsNormalize($ing),
        'steps'         => $steps,
    ]];
}

function mealPlannerTandoorConfigured(): bool {
    return trim((string)env('TANDOOR_URL', '')) !== '' && trim((string)env('TANDOOR_TOKEN', '')) !== '';
}

/**
 * Normalize a Tandoor `/api/recipe/{id}/` payload into the planner's recipe shape.
 * Pure, so the adapter is testable without a live Tandoor instance.
 */
function tandoorRecipeNormalize(array $raw, string $ref = ''): array {
    $ing = [];
    foreach ((array)($raw['recipe_ingredient'] ?? $raw['ingredients'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $food = $row['food'] ?? $row['ingredient'] ?? null;
        $name = is_array($food) ? (string)($food['name'] ?? '') : (string)($row['name'] ?? $food ?? '');
        if ($name === '') {
            continue;
        }
        $amount = $row['amount'] ?? $row['quantity'] ?? '';
        $unit = $row['unit'] ?? null;
        $unitName = is_array($unit) ? (string)($unit['name'] ?? '') : (string)$unit;
        $qty = trim(trim((string)$amount) . ' ' . $unitName);
        $ing[] = ['name' => $name, 'qty' => $qty];
    }
    $steps = [];
    foreach ((array)($raw['steps'] ?? []) as $s) {
        if (is_string($s) && trim($s) !== '') {
            $steps[] = trim($s);
        } elseif (is_array($s)) {
            $txt = (string)($s['instruction'] ?? $s['description'] ?? '');
            if (trim($txt) !== '') {
                $steps[] = trim($txt);
            }
        }
    }
    return [
        'source'        => 'tandoor',
        'ref'           => (string)($raw['id'] ?? $ref),
        'title'         => (string)($raw['name'] ?? $raw['title'] ?? ''),
        'portions'      => max(1, (int)($raw['servings'] ?? mealPlannerDefaultPersons())),
        'total_minutes' => isset($raw['working_time']) || isset($raw['waiting_time'])
            ? ((int)($raw['working_time'] ?? 0) + (int)($raw['waiting_time'] ?? 0)) : null,
        'ingredients'   => mealPlannerIngredientsNormalize($ing),
        'steps'         => $steps,
    ];
}

function mealPlannerTandoorRequest(string $path): array {
    if (!mealPlannerTandoorConfigured()) {
        return ['ok' => false, 'data' => null];
    }
    $base = rtrim(trim((string)env('TANDOOR_URL', '')), '/');
    $token = trim((string)env('TANDOOR_TOKEN', ''));
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: Bearer ' . $token],
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        return ['ok' => false, 'data' => null];
    }
    $data = json_decode((string)$raw, true);
    return ['ok' => is_array($data), 'data' => is_array($data) ? $data : null];
}

function mealPlannerTandoorSearch(string $q): array {
    if (!mealPlannerTandoorConfigured()) {
        return ['success' => true, 'source' => 'tandoor', 'recipes' => []];
    }
    $query = '?page_size=20&search=' . rawurlencode($q) . '&query=' . rawurlencode($q);
    $res = mealPlannerTandoorRequest('/api/recipe/' . $query);
    if (empty($res['ok']) || !is_array($res['data'])) {
        return ['success' => true, 'source' => 'tandoor', 'recipes' => []];
    }
    $rows = $res['data']['results'] ?? $res['data'];
    $out = [];
    foreach ((array)$rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $title = trim((string)($row['name'] ?? $row['title'] ?? ''));
        if ($title === '') {
            continue;
        }
        $out[] = [
            'source'        => 'tandoor',
            'ref'           => (string)($row['id'] ?? ''),
            'title'         => $title,
            'servings'      => max(1, (int)($row['servings'] ?? mealPlannerDefaultPersons())),
            'total_minutes' => isset($row['working_time']) || isset($row['waiting_time'])
                ? ((int)($row['working_time'] ?? 0) + (int)($row['waiting_time'] ?? 0)) : null,
        ];
    }
    return ['success' => true, 'source' => 'tandoor', 'recipes' => $out];
}

function mealPlannerTandoorDetail(string $ref): array {
    if (!mealPlannerTandoorConfigured()) {
        return ['success' => false, 'error' => 'tandoor_unavailable'];
    }
    $res = mealPlannerTandoorRequest('/api/recipe/' . rawurlencode($ref) . '/');
    if (empty($res['ok']) || !is_array($res['data'])) {
        return ['success' => false, 'error' => 'recipe_not_found'];
    }
    $recipe = tandoorRecipeNormalize($res['data'], $ref);
    if (($recipe['title'] ?? '') === '') {
        return ['success' => false, 'error' => 'recipe_not_found'];
    }
    return ['success' => true, 'recipe' => $recipe];
}

