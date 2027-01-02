<?php
/**
 * SHELFY tools — the pantry manager reads and acts on the house instead of imagining it.
 *
 * On the phone the AI is a 1B model (evershelf-standalone/…/LocalAi.kt) behind a small prompt
 * (LocalAi.MAX_PROMPT_CHARS): it cannot hold a 200-row pantry, and when the list is cut away
 * from its prompt it invents products (reported: «mi inventa prodotti»). Tools are how it sees
 * the house instead:
 *
 *   user:  «cosa scade prima?»
 *   model: TOOL: {"name":"pantry_list","args":{"days":3}}
 *   (here: chatToolsRun() reads SQLite)
 *   model: «Scade domani lo yogurt (2 pz)…»
 *
 * Two kinds of tools:
 *   - read  — run at once inside the turn (pantry_list, pantry_stats, shopping_list, medicines);
 *   - write — are only PROPOSED: the answer carries `actions[]`, the household sees a card under
 *             the bubble and a tap (action `chat_tool_run`) performs the write. A model that
 *             mishears «usa la pasta» must never empty the cupboard on its own.
 *
 * Vocabulary, prompt blocks and tool descriptions are data in api/prompts/<lang>.json →
 * `chat_tools`: PHP returns keys, never sentences.
 */

/** Marker a model writes to ask for a tool: `TOOL: {"name":"…","args":{…}}`. */
const CHAT_TOOL_MARKER = 'TOOL:';

/** How many tool calls one chat turn may chain before the model must answer. */
const CHAT_TOOL_MAX_ROUNDS = 3;

/**
 * Pantry rows the snapshot in the prompt may carry (a 1B model reads a list, not a database).
 *
 * Measured against the on-device prompt budget (`LocalAi.kt`: MAX_PROMPT_CHARS 2300 in the
 * shipped APK): the static part of the tool prompt is ~900 characters in every locale, so 10
 * rows keep the first turn whole (`php /tmp/measure_prompt.php` was used to size it).
 */
const CHAT_TOOL_SNAPSHOT_LINES = 10;

/** Rows a tool result may print back to the model. */
const CHAT_TOOL_MAX_LINES = 18;

/**
 * Characters one observation may occupy. The truncated prompt keeps the TAIL of the
 * conversation: an observation is the newest text in it, so it is the last thing the model
 * reads — a 4 kB observation would push the turn itself out of the window.
 */
const CHAT_TOOL_OBSERVATION_CHARS = 900;

/** Characters the whole tool system prompt aims for (the on-device window is ~2300). */
const CHAT_TOOL_PROMPT_BUDGET = 1500;

/**
 * Characters one pantry row takes in the snapshot, measured on a real 169-row pantry:
 * `- Yogurt greco (Fage): 2 pz @frigo (scade domani 2026-01-05)` is ~75–90 with the flags.
 */
const CHAT_TOOL_ROW_CHARS = 85;

/** Room a household/diet/appliance/servings block may take inside the tool prompt. */
const CHAT_TOOL_EXTRA_CHARS = 220;

/** Room the household profile (allergens, diets) may take: it is a safety rule. */
const CHAT_TOOL_HOUSEHOLD_CHARS = 380;

/** One string of the `chat_tools` prompt pack section, with `{placeholder}` substitution. */
function chatToolsText(?string $lang, string $key, array $vars = []): string {
    $lang = function_exists('recipeNormalizeLang')
        ? recipeNormalizeLang($lang ?? evershelfEffectiveLang())
        : evershelfEffectiveLang($lang);
    return evershelfPromptText($lang, 'chat_tools.' . $key, $vars, $key);
}

/**
 * Are the tools in play for this turn?
 *
 * On by default on the device (the 1B model is the one that cannot hold the pantry in its
 * prompt); `CHAT_TOOLS=1` turns them on for any provider, `CHAT_TOOLS=0` off everywhere.
 * The pharmacy cabinet keeps its own prompt (the cabinet is a dozen boxes, it fits inline) and
 * has a strict "never invent a medicine" wording that a tool loop would only blur.
 */
function chatToolsActive(string $mode = 'kitchen'): bool {
    if ($mode === 'pharmacy') {
        return false;
    }
    $force = strtolower(trim((string)env('CHAT_TOOLS', '')));
    if (in_array($force, ['0', 'false', 'off', 'no'], true)) {
        return false;
    }
    if (in_array($force, ['1', 'true', 'on', 'yes'], true)) {
        return true;
    }
    return function_exists('aiIsOnDevice') && aiIsOnDevice();
}

/**
 * True when the SENTENCE asks for a recipe / for something to cook.
 *
 * The client also sends a `recipe_ask` flag, but that flag travelled together with `fresh`
 * (every hand-over from SHELFY starts an empty thread), so «ciao, che c'è in dispensa?» arrived
 * as a recipe request — and on an empty pantry the deterministic refusal answered it before the
 * on-device model ever got a turn (v2.8.2). This guard reads the words, in every locale.
 */
function chatIsRecipeAsk(string $message): bool {
    $s = mb_strtolower(trim($message));
    if ($s === '') {
        return false;
    }
    return (bool)preg_match(
        '/\b(ricett\w*|cucina\w*|recipe\w*|rezept\w*|recette\w*|receta\w*|食谱|cook\w*|kochen|pr[ée]pare\w*|prepara\w*|fammi|suggest\w*|cenare|pranzare|idee?\s+per\s+(cena|pranzo|colazione)|what\s+can\s+i\s+(cook|make|prepare))\b/ui',
        $s
    );
}

/**
 * True when the SENTENCE asks what the pantry HOLDS («cosa ho in dispensa?», «what's in the
 * fridge?»).
 *
 * A question about the shelves is the one thing a 1B model gets wrong with no way for the
 * household to notice: asked on an EMPTY pantry it answers with products nobody has (the phone
 * answered «hai i bucatini» for a shelf with nothing on it). The deterministic refusal below
 * answers it before the model gets a turn — exactly like the recipe ask — and the words are
 * matched in every locale, because the household asks in its own language.
 *
 * Only a QUESTION is matched: «metti il latte in dispensa» is a write and must still reach the
 * tool loop.
 */
function chatIsPantryAsk(string $message): bool {
    $s = mb_strtolower(trim($message));
    if ($s === '') {
        return false;
    }
    // CJK has no word boundaries: those asks are matched as plain substrings.
    foreach (['我有什么', '有什么', '里有什么'] as $cjk) {
        if (str_contains($s, $cjk)) {
            return true;
        }
    }
    return (bool)preg_match(
        '/\b(cosa\s+(ho|abbiamo|ci\s+sono|ce\s+n\'?è|ne\s+ho)|che\s+cosa\s+(ho|c\'?è)|cos\'?\s*ho|che\s+c\'?è|cosa\s+c\'?è|quanti\s+prodotti'
        . '|what\s+(do\s+i|do\s+we|have\s+i)\s+(have|got)|what\'?s\s+in|what\s+is\s+in'
        . '|was\s+habe\s+ich|was\s+ist\s+in|was\s+gibt\s+es'
        . '|qu\'?est-?ce\s+que\s+j\'?ai|qu\'?y\s+a-?t-?il|qu\'?est-?ce\s+qu\'?il\s+y\s+a'
        . '|qu[éè]\s+tengo|qu[éè]\s+hay'
        . '|o\s+que\s+tenho|o\s+que\s+h[áa])\b/ui',
        $s
    );
}

/**
 * The tool catalogue: name → kind + the argument shape shown to the model.
 *
 * `args` is a language-neutral shape (`<text>`, `<int>`, `<place>`), never a sentence: the
 * sentence lives in the prompt pack (`chat_tools.tool_desc.<name>`).
 */
function chatToolsCatalog(): array {
    return [
        'pantry_list'   => ['kind' => 'read',  'args' => '{"query?":"<text>","location?":"<place>","days?":<int>}'],
        'pantry_stats'  => ['kind' => 'read',  'args' => '{}'],
        'shopping_list' => ['kind' => 'read',  'args' => '{}'],
        'medicines'     => ['kind' => 'read',  'args' => '{"days?":<int>}'],
        'pantry_use'    => ['kind' => 'write', 'args' => '{"name":"<text>","quantity?":<number>,"use_all?":<bool>}'],
        'pantry_add'    => ['kind' => 'write', 'args' => '{"name":"<text>","quantity?":<number>,"location?":"<place>","expiry_date?":"YYYY-MM-DD"}'],
        'shopping_add'  => ['kind' => 'write', 'args' => '{"items":[{"name":"<text>"}]}'],
    ];
}

/** A write tool changes the house: the household confirms it, the model only proposes it. */
function chatToolsIsWrite(string $name): bool {
    $catalog = chatToolsCatalog();
    return ($catalog[$name]['kind'] ?? '') === 'write';
}


/** The tool list printed in the prompt (`- name(args): description`). */
function chatToolsCatalogBlock(?string $lang = null): string {
    $lines = [];
    foreach (chatToolsCatalog() as $name => $spec) {
        $lines[] = chatToolsText($lang, 'tool_line', [
            'name' => $name,
            'args' => (string)$spec['args'],
            'desc' => chatToolsText($lang, 'tool_desc.' . $name),
        ]);
    }
    return implode("\n", $lines);
}

/** One pantry row as the model reads it: `- Yogurt: 2 pz @frigo ⚠(scade domani 2026-07-27)`. */
function chatToolsItemLine(array $item, ?string $lang = null): string {
    $name = trim((string)($item['name'] ?? ''));
    $brand = trim((string)($item['brand'] ?? ''));
    if ($brand !== '') {
        $name .= " ({$brand})";
    }
    $qty = rtrim(rtrim(number_format((float)($item['quantity'] ?? 0), 2, '.', ''), '0'), '.');
    $line = '- ' . $name . ': ' . $qty . ' ' . (string)($item['unit'] ?? '');
    $loc = trim((string)($item['location'] ?? ''));
    if ($loc !== '') {
        $line .= ' @' . $loc;
    }
    if (function_exists('recipePantryLineExtraFlags')) {
        $line .= recipePantryLineExtraFlags($item, null, $lang);
    }
    $expiry = trim((string)($item['expiry_date'] ?? ''));
    $locLower = mb_strtolower($loc);
    $inFreezer = ($locLower === 'freezer' || $locLower === 'surgelati');
    if ($expiry !== '' && !$inFreezer && function_exists('recipeFormatExpiryLabel')) {
        $line .= recipeFormatExpiryLabel((int)($item['days_left'] ?? 0), $expiry, $lang);
    }
    return $line;
}

/**
 * Pantry rows ordered by urgency (expired first, then the soonest expiry), capped.
 * The same order the recipe prompts use: what must be eaten comes first.
 */
function chatToolsPantryLines(array $items, ?string $lang = null, int $limit = CHAT_TOOL_MAX_LINES): array {
    $sorted = array_values($items);
    usort($sorted, static function ($a, $b) {
        $pa = function_exists('recipeItemExpiryPriority') ? recipeItemExpiryPriority((array)$a) : 9;
        $pb = function_exists('recipeItemExpiryPriority') ? recipeItemExpiryPriority((array)$b) : 9;
        if ($pa !== $pb) {
            return $pa - $pb;
        }
        return (int)($a['days_left'] ?? 999) - (int)($b['days_left'] ?? 999);
    });
    $out = [];
    foreach ($sorted as $item) {
        if (count($out) >= $limit) {
            break;
        }
        $out[] = chatToolsItemLine((array)$item, $lang);
    }
    return $out;
}

/**
 * The compact system prompt the on-device model gets for a chat turn.
 *
 * Written the other way round from the cloud prompt: the cloud one prints the whole pantry and
 * six rule blocks, this one prints what fits and says where to ask for the rest. `$ctx` carries
 * the blocks the router already localized: `dietary`, `household` (allergies/diets),
 * `appliances`, `servings`, `recipe_ask`.
 *
 * ORDER MATTERS. The on-device prompt is cut from the middle (LocalAi.truncatePrompt keeps the
 * head — 1250 chars in 2.8.2 — and the tail), so the blocks that must never be lost — the tool
 * catalogue and its worked example — sit in the first ~1250 characters, and the pantry snapshot
 * goes last: if it falls into the cut, the model simply calls `pantry_list` instead of answering
 * from a list it cannot see.
 */
function chatToolsSystemPrompt(array $pantryItems, string $lang, array $ctx = [], int $budget = CHAT_TOOL_PROMPT_BUDGET): string {
    $langName = evershelfLangName($lang);
    $blocks = [];

    $blocks[] = chatToolsText($lang, 'persona', ['language' => $langName]);
    $blocks[] = chatToolsText($lang, 'tool_header') . "\n" . chatToolsCatalogBlock($lang);
    // One worked example, right after the catalogue: a 1B model does not infer a protocol
    // from a description of it, it copies a line it has seen (round 0 carries the whole
    // prompt, so this is the block that decides whether a tool is called at all).
    $blocks[] = chatToolsText($lang, 'tool_example');
    $blocks[] = chatToolsText($lang, 'rules', ['language' => $langName]);
    if (!empty($ctx['recipe_ask'])) {
        $blocks[] = chatToolsText($lang, 'recipe_rules');
    }

    foreach (['dietary', 'household', 'appliances', 'servings'] as $key) {
        $extra = trim((string)($ctx[$key] ?? ''));
        if ($extra === '') {
            continue;
        }
        // A household profile block is a safety rule (allergens): it gets more room than the
        // rest, but never an unbounded one — the model would lose the tools to it.
        $cap = $key === 'household' ? CHAT_TOOL_HOUSEHOLD_CHARS : CHAT_TOOL_EXTRA_CHARS;
        if (mb_strlen($extra) > $cap) {
            $extra = mb_substr($extra, 0, $cap);
        }
        $blocks[] = $extra;
    }

    $used = 0;
    foreach ($blocks as $block) {
        $used += mb_strlen($block) + 2;
    }
    $rows = (int)floor(max(0, $budget - $used) / CHAT_TOOL_ROW_CHARS);
    $rows = max(0, min(CHAT_TOOL_SNAPSHOT_LINES, $rows));
    $lines = $rows > 0 ? chatToolsPantryLines($pantryItems, $lang, $rows) : [];

    if (!$pantryItems) {
        $blocks[] = chatToolsText($lang, 'snapshot_empty');
    } elseif (!$lines) {
        $blocks[] = chatToolsText($lang, 'snapshot_header', ['n' => count($pantryItems)])
            . "\n" . chatToolsText($lang, 'snapshot_more', ['n' => count($pantryItems)]);
    } else {
        $snapshot = chatToolsText($lang, 'snapshot_header', ['n' => count($pantryItems)]) . "\n" . implode("\n", $lines);
        $more = count($pantryItems) - count($lines);
        if ($more > 0) {
            $snapshot .= "\n" . chatToolsText($lang, 'snapshot_more', ['n' => $more]);
        }
        $blocks[] = $snapshot;
    }

    return implode("\n\n", array_filter($blocks, static fn($b) => trim((string)$b) !== ''));
}

/** The first balanced `{…}` block of a string (a model often appends a sentence after it). */
function chatToolsExtractJsonObject(string $text): ?string {
    $start = strpos($text, '{');
    if ($start === false) {
        return null;
    }
    $depth = 0;
    $inStr = false;
    $esc = false;
    $len = strlen($text);
    for ($i = $start; $i < $len; $i++) {
        $ch = $text[$i];
        if ($inStr) {
            if ($esc) { $esc = false; continue; }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === '"') { $inStr = false; }
            continue;
        }
        if ($ch === '"') { $inStr = true; continue; }
        if ($ch === '{') {
            $depth++;
        } elseif ($ch === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($text, $start, $i - $start + 1);
            }
        }
    }
    return null;
}

/**
 * Read a tool call out of a model reply.
 *
 * Accepts the protocol line, a fenced block around it, and a bare JSON object when the model
 * forgot the marker (a 1B model does forget). Anything else is prose and stays prose.
 *
 * @return array{name:string,args:array}|null
 */
function chatToolsParseCall(string $reply): ?array {
    $text = trim($reply);
    if ($text === '') {
        return null;
    }
    if (preg_match('/^```[a-z]*\s*(.*?)\s*```$/is', $text, $m)) {
        $text = trim($m[1]);
    }
    $pos = stripos($text, CHAT_TOOL_MARKER);
    if ($pos !== false) {
        $candidate = substr($text, $pos + strlen(CHAT_TOOL_MARKER));
    } elseif (str_starts_with($text, '{')) {
        $candidate = $text;
    } else {
        return null;
    }
    $json = chatToolsExtractJsonObject((string)$candidate);
    $data = $json !== null ? json_decode($json, true) : null;
    if (!is_array($data)) {
        // A 1B model also writes the call WITHOUT json (`TOOL: pantry_list days=3`): read the
        // tool name off the marker line and take its arguments only when a `{…}` is there.
        // Anything whose first word is not a tool stays prose.
        if (preg_match('/^\s*([a-z_]{3,24})\b\s*(.*)$/is', trim((string)$candidate), $m)) {
            $name = strtolower($m[1]);
            if (!isset(chatToolsCatalog()[$name])) {
                return null;
            }
            $args = [];
            $inner = chatToolsExtractJsonObject((string)($m[2] ?? ''));
            if ($inner !== null) {
                $decoded = json_decode($inner, true);
                $args = is_array($decoded) ? $decoded : [];
            }
            return ['name' => $name, 'args' => $args];
        }
        return null;
    }
    $name = strtolower(trim((string)($data['name'] ?? $data['tool'] ?? '')));
    if ($name === '') {
        return null;
    }
    $args = $data['args'] ?? $data['arguments'] ?? [];
    if (is_string($args)) {
        $decoded = json_decode($args, true);
        $args = is_array($decoded) ? $decoded : [];
    }
    return ['name' => $name, 'args' => is_array($args) ? $args : []];
}

/** A bounded string argument (a model can send 10 kB of prose in a field). */
function chatToolsArgString(array $args, string $key, int $max = 80): string {
    $value = $args[$key] ?? '';
    if (!is_scalar($value)) {
        return '';
    }
    $value = trim((string)$value);
    return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
}

/** A bounded integer argument. */
function chatToolsArgInt(array $args, string $key, int $default, int $min, int $max): int {
    $value = $args[$key] ?? null;
    if ($value === null || $value === '' || !is_numeric($value)) {
        return $default;
    }
    return max($min, min($max, (int)round((float)$value)));
}

/** A bounded number argument. */
function chatToolsArgFloat(array $args, string $key, float $default, float $min, float $max): float {
    $value = $args[$key] ?? null;
    if ($value === null || $value === '' || !is_numeric($value)) {
        return $default;
    }
    return max($min, min($max, (float)$value));
}

/**
 * `pantry_list` — the shelves, filtered. The tool that makes an answer true.
 * `days` keeps only dated rows that expire within N days (expired included).
 */
function chatToolsPantryList(PDO $db, array $args, ?string $lang = null): string {
    $items = recipeFetchPantryItems($db);
    $query = mb_strtolower(chatToolsArgString($args, 'query', 60));
    $place = mb_strtolower(chatToolsArgString($args, 'location', 40));
    $days  = chatToolsArgInt($args, 'days', 0, 0, 3650);
    $rows  = [];
    foreach ($items as $item) {
        $name  = mb_strtolower((string)($item['name'] ?? ''));
        $brand = mb_strtolower((string)($item['brand'] ?? ''));
        if ($query !== '' && !str_contains($name, $query) && !str_contains($brand, $query)) {
            continue;
        }
        if ($place !== '' && mb_strtolower(trim((string)($item['location'] ?? ''))) !== $place) {
            continue;
        }
        if ($days > 0 && (int)($item['days_left'] ?? 999) > $days) {
            continue;
        }
        $rows[] = $item;
    }
    $lines = chatToolsPantryLines($rows, $lang, CHAT_TOOL_MAX_LINES);
    if (!$lines) {
        return chatToolsText($lang, 'observation_empty');
    }
    $hidden = count($rows) - count($lines);
    if ($hidden > 0) {
        // Honest count: the model must know it is reading a slice, not the whole shelf.
        $lines[] = chatToolsText($lang, 'observation_more', ['n' => $hidden]);
    }
    return implode("\n", $lines);
}

/** `pantry_stats` — the numbers of the house, as one compact JSON line. */
function chatToolsPantryStats(PDO $db, ?string $lang = null): string {
    $items = recipeFetchPantryItems($db);
    $expired = 0; $soon3 = 0; $soon7 = 0; $opened = 0;
    foreach ($items as $item) {
        $days = (int)($item['days_left'] ?? 999);
        $hasExpiry = trim((string)($item['expiry_date'] ?? '')) !== '';
        $loc = mb_strtolower(trim((string)($item['location'] ?? '')));
        $frozen = in_array($loc, ['freezer', 'surgelati'], true);
        if ($hasExpiry && !$frozen) {
            if ($days < 0) { $expired++; }
            elseif ($days <= 3) { $soon3++; }
            elseif ($days <= 7) { $soon7++; }
        }
        if (!empty($item['opened_at'])) { $opened++; }
    }
    $shopping = 0;
    try {
        $shopping = (int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();
    } catch (Throwable $e) {
        $shopping = 0;
    }
    $medicines = function_exists('geminiChatPharmacyMedicines') ? count(geminiChatPharmacyMedicines($db)) : 0;
    return (string)json_encode([
        'products'  => count($items),
        'expired'   => $expired,
        'soon3'     => $soon3,
        'soon7'     => $soon7,
        'opened'    => $opened,
        'shopping'  => $shopping,
        'medicines' => $medicines,
    ]);
}

/** `shopping_list` — what the house still has to buy. */
function chatToolsShoppingList(PDO $db, ?string $lang = null): string {
    $rows = [];
    try {
        $rows = $db->query('SELECT name, specification FROM shopping_list ORDER BY name COLLATE NOCASE ASC LIMIT ' . (CHAT_TOOL_MAX_LINES + 1))
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $rows = [];
    }
    if (!$rows) {
        return chatToolsText($lang, 'observation_empty');
    }
    $lines = [];
    foreach ($rows as $i => $row) {
        if ($i >= CHAT_TOOL_MAX_LINES) {
            $lines[] = chatToolsText($lang, 'observation_more', ['n' => count($rows) - CHAT_TOOL_MAX_LINES]);
            break;
        }
        $name = trim((string)($row['name'] ?? ''));
        $spec = trim((string)($row['specification'] ?? ''));
        $lines[] = '- ' . $name . ($spec !== '' ? " ({$spec})" : '');
    }
    return implode("\n", $lines);
}

/** `medicines` — the pharmacy cabinet (name, stock, expiry, days open). */
function chatToolsMedicines(PDO $db, array $args, ?string $lang = null): string {
    $medicines = function_exists('geminiChatPharmacyMedicines') ? geminiChatPharmacyMedicines($db) : [];
    $days = chatToolsArgInt($args, 'days', 0, 0, 3650);
    $lines = [];
    foreach ($medicines as $med) {
        $expiry = trim((string)($med['expiry'] ?? ''));
        $left = null;
        if ($expiry !== '') {
            $left = (int)floor((strtotime($expiry) - strtotime(date('Y-m-d'))) / 86400);
            if ($days > 0 && $left > $days) {
                continue;
            }
        }
        $line = '- ' . (string)($med['name'] ?? '') . ': ' . (string)($med['stock'] ?? '');
        $ingredient = trim((string)($med['active_ingredient'] ?? ''));
        if ($ingredient !== '') {
            $line .= ' [' . $ingredient . ']';
        }
        if ($left !== null) {
            $line .= recipeFormatExpiryLabel($left, $expiry, $lang);
        }
        if (!empty($med['opened']) && isset($med['days_open'])) {
            $line .= ' ' . chatToolsText($lang, 'medicine_open', ['n' => (int)$med['days_open']]);
        }
        $lines[] = $line;
        if (count($lines) >= CHAT_TOOL_MAX_LINES) {
            break;
        }
    }
    return $lines ? implode("\n", $lines) : chatToolsText($lang, 'observation_empty');
}


/**
 * Run one READ tool and return the observation handed back to the model.
 * Write tools never run here: they become proposals (chatToolsProposal).
 */
function chatToolsRunRead(PDO $db, string $name, array $args, ?string $lang = null): string {
    switch ($name) {
        case 'pantry_list':
            return chatToolsPantryList($db, $args, $lang);
        case 'pantry_stats':
            return chatToolsPantryStats($db, $lang);
        case 'shopping_list':
            return chatToolsShoppingList($db, $lang);
        case 'medicines':
            return chatToolsMedicines($db, $args, $lang);
    }
    return chatToolsText($lang, 'observation_unknown_tool', ['name' => $name]);
}

/**
 * The pantry row a name refers to: exact name first, then the same matcher the recipes use
 * (recipeScorePantryMatch ≥ RECIPE_PANTRY_MIN_MATCH_SCORE). A name nothing matches is NOT
 * invented into a product — the model gets an honest "not in the pantry" observation.
 */
function chatToolsFindPantryItem(PDO $db, string $name): ?array {
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $items = recipeFetchPantryItems($db);
    $lower = mb_strtolower($name);
    foreach ($items as $item) {
        if (mb_strtolower(trim((string)$item['name'])) === $lower) {
            return $item;
        }
    }
    $best = null;
    $bestScore = 0;
    foreach ($items as $item) {
        $score = recipeScorePantryMatch($name, (string)$item['name']);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $item;
        }
    }
    $min = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
    return ($best !== null && $bestScore >= $min) ? $best : null;
}

/** A product id for a name, from the WHOLE catalogue (pantry_add may stock what is not shelved). */
function chatToolsFindProductByName(PDO $db, string $name): ?array {
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $stmt = $db->prepare('SELECT id, name, unit FROM products WHERE lower(name) = lower(?) LIMIT 1');
    $stmt->execute([$name]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return $row;
    }
    $best = null;
    $bestScore = 0;
    foreach ($db->query('SELECT id, name, unit FROM products')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $cand) {
        $score = recipeScorePantryMatch($name, (string)$cand['name']);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $cand;
        }
    }
    $min = defined('RECIPE_PANTRY_MIN_MATCH_SCORE') ? RECIPE_PANTRY_MIN_MATCH_SCORE : 80;
    return ($best !== null && $bestScore >= $min) ? $best : null;
}


/**
 * Turn a WRITE tool call into the card the household confirms.
 *
 * Nothing is written here: the answer carries the proposal, a tap on the card posts
 * `chat_tool_run` and only then does chatToolsApply() touch the database.
 *
 * @return array{tool:string,title:string,summary:string,params:array}|null null when the args
 *         do not name a real product/row (the model is told so instead of inventing one).
 */
function chatToolsProposal(PDO $db, string $tool, array $args, ?string $lang = null): ?array {
    if ($tool === 'pantry_use') {
        $item = chatToolsFindPantryItem($db, chatToolsArgString($args, 'name', 60));
        if (!$item) {
            return null;
        }
        $stock = (float)($item['quantity'] ?? 0);
        $useAll = filter_var($args['use_all'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $qty = $useAll ? $stock : chatToolsArgFloat($args, 'quantity', $stock, 0.01, max(0.01, $stock));
        if (!$useAll && $qty >= $stock - 0.001) {
            $useAll = true; // asking for the whole stock IS "use it all"
        }
        $unit = (string)($item['unit'] ?? '');
        $amount = rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') . ($unit !== '' ? ' ' . $unit : '');
        return [
            'tool'    => 'pantry_use',
            'title'   => chatToolsText($lang, 'proposal_use_title'),
            'summary' => $useAll
                ? chatToolsText($lang, 'proposal_use_all_summary', ['name' => (string)$item['name']])
                : chatToolsText($lang, 'proposal_use_summary', ['qty' => $amount, 'name' => (string)$item['name']]),
            'params'  => [
                'product_id'   => (int)$item['product_id'],
                'product_name' => (string)$item['name'],
                'location'     => (string)$item['location'],
                'quantity'     => round($qty, 3),
                'use_all'      => $useAll,
            ],
        ];
    }

    if ($tool === 'pantry_add') {
        $product = chatToolsFindProductByName($db, chatToolsArgString($args, 'name', 60));
        if (!$product) {
            return null;
        }
        $qty = chatToolsArgFloat($args, 'quantity', 1.0, 0.01, 100000);
        $locations = validInventoryLocations($db);
        $place = chatToolsArgString($args, 'location', 40);
        if ($place === '' || !in_array($place, $locations, true)) {
            $place = $locations ? (string)$locations[0] : '';
        }
        $expiry = chatToolsArgString($args, 'expiry_date', 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry)) {
            $expiry = '';
        }
        $unit = (string)($product['unit'] ?? '');
        $amount = rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') . ($unit !== '' ? ' ' . $unit : '');
        return [
            'tool'    => 'pantry_add',
            'title'   => chatToolsText($lang, 'proposal_add_title'),
            'summary' => chatToolsText($lang, 'proposal_add_summary', [
                'qty'   => $amount,
                'name'  => (string)$product['name'],
                'place' => $place,
            ]),
            'params'  => [
                'product_id'   => (int)$product['id'],
                'product_name' => (string)$product['name'],
                'quantity'     => round($qty, 3),
                'location'     => $place,
                'expiry_date'  => $expiry,
            ],
        ];
    }

    if ($tool === 'shopping_add') {
        $raw = $args['items'] ?? [];
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        $names = [];
        foreach ($raw as $entry) {
            $n = is_array($entry)
                ? chatToolsArgString($entry, 'name', 60)
                : (is_scalar($entry) ? chatToolsArgString(['n' => $entry], 'n', 60) : '');
            $n = trim($n);
            if ($n !== '' && !in_array(mb_strtolower($n), array_map('mb_strtolower', $names), true)) {
                $names[] = $n;
            }
            if (count($names) >= 10) {
                break;
            }
        }
        if (!$names) {
            return null;
        }
        return [
            'tool'    => 'shopping_add',
            'title'   => chatToolsText($lang, 'proposal_shopping_title'),
            'summary' => chatToolsText($lang, 'proposal_shopping_summary', ['items' => implode(', ', $names)]),
            'params'  => ['items' => array_map(static fn($n) => ['name' => $n], $names)],
        ];
    }

    return null;
}

/**
 * Perform a WRITE tool the household confirmed (`action=chat_tool_run`).
 *
 * The params arrive from the client, so they are re-validated here: the product must exist,
 * the quantity is clamped to the stock, the place must be a real place. The write itself goes
 * through the same cores the UI uses (`useFromInventoryCore`, `addToInventoryFromInput`,
 * `shoppingAddItemsCore`), so the ledger, the shopping sync and the "opened" clock behave
 * exactly as a tap in the inventory screen.
 *
 * @return array{success:bool,error?:string}
 */
function chatToolsApply(PDO $db, string $tool, array $params, ?string $lang = null): array {
    if ($tool === 'shopping_add') {
        $items = [];
        foreach ((array)($params['items'] ?? []) as $entry) {
            $name = is_array($entry) ? trim((string)($entry['name'] ?? '')) : '';
            if ($name !== '') {
                $items[] = ['name' => mb_substr($name, 0, 60)];
            }
            if (count($items) >= 10) {
                break;
            }
        }
        if (!$items) {
            return ['success' => false, 'error' => 'items_required'];
        }
        $res = shoppingAddItemsCore($db, $items);
        return [
            'success' => true,
            'added'   => (int)($res['added'] ?? 0),
            'updated' => (int)($res['updated'] ?? 0),
            'skipped' => (int)($res['skipped'] ?? 0),
        ];
    }

    if ($tool === 'pantry_add') {
        $productId = (int)($params['product_id'] ?? 0);
        if ($productId <= 0) {
            return ['success' => false, 'error' => 'product_not_found'];
        }
        $locations = validInventoryLocations($db);
        $place = trim((string)($params['location'] ?? ''));
        if ($place === '' || !in_array($place, $locations, true)) {
            return ['success' => false, 'error' => 'invalid_location'];
        }
        $payload = [
            'product_id' => $productId,
            'quantity'   => max(0.01, min(100000, (float)($params['quantity'] ?? 1))),
            'location'   => $place,
        ];
        $expiry = trim((string)($params['expiry_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry)) {
            $payload['expiry_date'] = $expiry;
        }
        ob_start();
        try {
            addToInventoryFromInput($db, $payload);
        } finally {
            $raw = ob_get_clean();
        }
        // The core answers with http_response_code(400) on a refusal: this handler speaks next,
        // and a 400 followed by a `success:true` body would make the card fail on a written row.
        http_response_code(200);
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded) || empty($decoded['success'])) {
            return ['success' => false, 'error' => (string)($decoded['error'] ?? 'add_failed')];
        }
        return ['success' => true];
    }

    if ($tool === 'pantry_use') {
        $productId = (int)($params['product_id'] ?? 0);
        if ($productId <= 0) {
            return ['success' => false, 'error' => 'product_not_found'];
        }
        $useAll = filter_var($params['use_all'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $location = trim((string)($params['location'] ?? ''));
        $qty = max(0.01, (float)($params['quantity'] ?? 0));
        $res = inventoryRunUseCore($db, $productId, $useAll ? 0.0 : $qty, $useAll, $location, '', true, null);
        if (empty($res['success'])) {
            return ['success' => false, 'error' => (string)($res['error'] ?? 'use_failed')];
        }
        return ['success' => true, 'remaining' => $res['remaining'] ?? null];
    }

    return ['success' => false, 'error' => 'unknown_tool'];
}

/**
 * Cut an observation at a line boundary so the model's window keeps the newest text.
 * What is dropped is counted, never silently lost: the model is told how much it did not see.
 */
function chatToolsTrimObservation(string $text, ?string $lang = null): string {
    if (mb_strlen($text) <= CHAT_TOOL_OBSERVATION_CHARS) {
        return $text;
    }
    $kept = [];
    $dropped = 0;
    $size = 0;
    foreach (explode("\n", $text) as $line) {
        $len = mb_strlen($line) + 1;
        if ($size + $len > CHAT_TOOL_OBSERVATION_CHARS) {
            $dropped++;
            continue;
        }
        $size += $len;
        $kept[] = $line;
    }
    if (!$kept) {
        // One single huge line: cut it, there is no boundary to respect.
        return mb_substr($text, 0, CHAT_TOOL_OBSERVATION_CHARS);
    }
    if ($dropped > 0) {
        $kept[] = chatToolsText($lang, 'observation_more', ['n' => $dropped]);
    }
    return implode("\n", $kept);
}

/**
 * One SHELFY chat turn with tools: ask the model, run what it asks for, hand the observation
 * back, until it answers in prose.
 *
 * The loop is spoken in the plain-text protocol (see the file docblock), so it works for the
 * on-device model AND for Gemini: both receive Gemini-shaped `contents`, and a tool turn is
 * just a model message followed by a user message carrying the observation.
 *
 * @param callable $ask function(array $contents): array{ok:bool,text:string,error?:string,http_code?:int}
 * @param array    $contents  the turns so far (history + the new user message)
 * @return array{reply:string,actions:array,rounds:int,contents:array,error:?string,http_code:int}
 */
function chatToolsRunLoop(PDO $db, string $lang, array $contents, callable $ask): array {
    $actions = [];
    $rounds = 0;
    $catalog = chatToolsCatalog();

    while (true) {
        $res = $ask($contents);
        $httpCode = (int)($res['http_code'] ?? 200);
        if (empty($res['ok'])) {
            return ['reply' => '', 'actions' => $actions, 'rounds' => $rounds, 'contents' => $contents,
                    'error' => (string)($res['error'] ?? 'ai_error'), 'http_code' => $httpCode];
        }
        $text = trim((string)($res['text'] ?? ''));
        if ($text === '') {
            return ['reply' => '', 'actions' => $actions, 'rounds' => $rounds, 'contents' => $contents,
                    'error' => 'empty_response', 'http_code' => $httpCode];
        }
        $call = chatToolsParseCall($text);
        if ($call === null) {
            return ['reply' => $text, 'actions' => $actions, 'rounds' => $rounds, 'contents' => $contents,
                    'error' => null, 'http_code' => $httpCode];
        }

        if ($rounds >= CHAT_TOOL_MAX_ROUNDS) {
            // Out of rounds: the model must answer with what it already has.
            $contents[] = ['role' => 'model', 'parts' => [['text' => $text]]];
            $contents[] = ['role' => 'user', 'parts' => [['text' => chatToolsText($lang, 'observation_stop')]]];
            $final = $ask($contents);
            $finalText = !empty($final['ok']) ? trim((string)($final['text'] ?? '')) : '';
            if ($finalText !== '' && chatToolsParseCall($finalText) === null) {
                return ['reply' => $finalText, 'actions' => $actions, 'rounds' => $rounds, 'contents' => $contents,
                        'error' => null, 'http_code' => (int)($final['http_code'] ?? 200)];
            }
            EverLog::warn('SHELFY chat ran out of tool rounds', ['event' => 'chat_tool_rounds_exhausted', 'rounds' => $rounds]);
            return ['reply' => chatToolsText($lang, 'answer_failed'), 'actions' => $actions, 'rounds' => $rounds,
                    'contents' => $contents, 'error' => 'tool_rounds_exhausted', 'http_code' => 200];
        }
        $rounds++;

        $name = (string)$call['name'];
        $args = (array)$call['args'];
        if (!isset($catalog[$name])) {
            $observation = chatToolsText($lang, 'observation_unknown_tool', ['name' => mb_substr($name, 0, 40)]);
        } elseif (chatToolsIsWrite($name)) {
            // A write is a PROPOSAL: the household taps the card, the model never writes alone.
            $proposal = chatToolsProposal($db, $name, $args, $lang);
            if ($proposal === null) {
                $asked = chatToolsArgString($args, 'name', 60);
                $observation = chatToolsText($lang, 'observation_not_found', ['name' => $asked !== '' ? $asked : $name]);
            } else {
                $proposal['id'] = 'a' . (count($actions) + 1);
                $actions[] = $proposal;
                $observation = chatToolsText($lang, 'observation_proposed', ['summary' => $proposal['summary']]);
            }
        } else {
            $observation = chatToolsRunRead($db, $name, $args, $lang);
        }

        EverLog::info('SHELFY tool call', [
            'event' => 'chat_tool_call',
            'tool'  => $name,
            'kind'  => (string)($catalog[$name]['kind'] ?? 'unknown'),
            'round' => $rounds,
        ]);
        $observation = chatToolsTrimObservation($observation, $lang);
        $contents[] = ['role' => 'model', 'parts' => [['text' => $text]]];
        $contents[] = ['role' => 'user', 'parts' => [['text' => chatToolsText($lang, 'observation_header', ['name' => $name]) . "\n" . $observation]]];
    }
}
