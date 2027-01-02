<?php
/**
 * check-chat-tools.php — the SHELFY tool contract (api/lib/chat_tools.php).
 *
 * On the phone SHELFY runs a 1B model whose prompt is cut to ~2300 characters (LocalAi.kt), so
 * the pantry is NOT printed into the prompt: the model asks for it with `TOOL: {...}`, the
 * server reads SQLite and hands back an observation. The household reported that a kitchen chat
 * with a real pantry "invented products" — these cases lock the guarantees that answer it:
 *
 *   1. the tool catalogue sits in the first 900 characters (the part of the prompt that the
 *      on-device cut never removes) and the whole prompt stays inside the budget;
 *   2. a read tool prints the real shelves; a name nothing matches is NOT invented into a
 *      product, and no write ever happens on its own;
 *   3. a write becomes a proposal the household confirms (`chatToolsApply`), and a read tool is
 *      refused on that door;
 *   4. the loop stops after CHAT_TOOL_MAX_ROUNDS and answers with the prompt-pack text;
 *   5. every locale pack carries the whole `chat_tools` section the code asks for.
 *
 *   php scripts/check-chat-tools.php
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-chat-tools-' . getmypid();
@mkdir($tmpDir, 0775, true);
$envFile = $tmpDir . '/.env';
file_put_contents($envFile, "APP_LANG=it\nDEMO_MODE=1\n");
putenv("EVERSHELF_ENV_FILE={$envFile}");
$_ENV['EVERSHELF_ENV_FILE'] = $envFile;

define('CRON_MODE', true);
require $root . '/api/index.php';

$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

// ── A pantry of our own: a throwaway database, never a household's ────────────────────────
$dbFile = $tmpDir . '/tools.sqlite';
$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
initializeDB($db);
migrateDB($db);   // shopping_list and the other tables migrateDB() adds come from here

$insertProduct = $db->prepare('INSERT INTO products (name, brand, category, unit, default_quantity) VALUES (?, ?, ?, ?, ?)');
$insertStock = $db->prepare('INSERT INTO inventory (product_id, quantity, location, expiry_date) VALUES (?, ?, ?, ?)');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$nextMonth = date('Y-m-d', strtotime('+30 days'));
foreach ([
    ['Yogurt greco', 'Fage', 'latticini', 'pz', 1, 2, 'Frigo', $tomorrow],
    ['Pasta', 'De Cecco', 'pasta', 'g', 500, 500, 'Dispensa', $nextMonth],
    ['Passata di pomodoro', '', 'conserve', 'g', 400, 700, 'Dispensa', $nextMonth],
] as $row) {
    $insertProduct->execute([$row[0], $row[1], $row[2], $row[3], $row[4]]);
    $insertStock->execute([(int)$db->lastInsertId(), $row[5], $row[6], $row[7]]);
}
$pantry = recipeFetchPantryItems($db);
$check(count($pantry) === 3, 'the fixture pantry holds 3 products');

// ── 1. the prompt fits the on-device window ───────────────────────────────────────────────
$prompt = chatToolsSystemPrompt($pantry, 'it', ['household' => 'PROFILO: allergico alle arachidi.']);
// 1250 = LocalAi.HEAD_CHARS: the part of the on-device prompt that the cut never removes.
$head = mb_substr($prompt, 0, 1250);
$check(str_contains($head, 'pantry_list') && str_contains($head, 'shopping_add'), 'the tool catalogue is inside the head the phone keeps');
$check(str_contains($head, chatToolsText('it', 'tool_example')), 'the worked example is inside the head');
$check(str_contains($head, chatToolsText('it', 'rules', ['language' => evershelfLangName('it')])), 'the rules are inside the head');
$check(mb_strlen($prompt) <= 1750, 'the whole tool prompt stays inside the budget (' . mb_strlen($prompt) . ' chars)');
$check(str_contains($prompt, 'Yogurt greco'), 'the snapshot prints the real shelves');
$check(str_contains(chatToolsSystemPrompt([], 'it'), chatToolsText('it', 'snapshot_empty')), 'an empty pantry says so');
$check(is_null(chatToolsParseCall('Nessun problema, ti preparo una pasta.')), 'plain prose is not a tool call');
$check((chatToolsParseCall('TOOL: {"name":"pantry_list","args":{"days":3}}')['name'] ?? '') === 'pantry_list', 'the protocol line is parsed');
// A 1B model also forgets the json: the marker line with just a tool name is still a call.
$loose = chatToolsParseCall('TOOL: pantry_list days=3');
$check(($loose['name'] ?? '') === 'pantry_list', 'a marker line without json is parsed');
$check(chatToolsParseCall('TOOL: vediamo cosa c\'è') === null, 'a word that is not a tool stays prose');

// ── 1b. a greeting is not a recipe ask (the empty-pantry refusal must not answer it) ──────
$check(chatIsRecipeAsk('Cosa posso cucinare stasera?'), 'a recipe question is a recipe ask');
$check(chatIsRecipeAsk('what can I cook tonight'), 'the English ask is a recipe ask');
$check(!chatIsRecipeAsk('ciao, che c\'è in dispensa?'), 'a greeting is not a recipe ask');
$check(!chatIsRecipeAsk('cosa scade?'), 'a pantry fact is not a recipe ask');
ob_start();
geminiChatWithTools($db, 'not-a-real-key', 'fammi una ricetta', [], [], 'it', ['recipe_ask' => true]);
$emptyJson = json_decode((string)ob_get_clean(), true);
$check(($emptyJson['reply'] ?? '') === recipeText('it', 'error_pantry_empty'), 'an empty pantry still refuses a real recipe ask before the model');

// ── 1c. «cosa ho nella dispensa?» on an EMPTY pantry is answered, not invented ────────────
// The phone answered that question with products nobody has («hai i bucatini» on a shelf with
// nothing on it): the empty-pantry refusal now covers the question about the shelves too.
$check(chatIsPantryAsk('cosa ho nella dispensa?'), '«cosa ho nella dispensa?» asks about the shelves');
$check(chatIsPantryAsk('Cosa c\'è in frigo?'), '«cosa c\'è in frigo?» asks about the shelves');
$check(chatIsPantryAsk('che c\'è in dispensa'), 'the short form asks about the shelves');
$check(chatIsPantryAsk('what do I have in the pantry?'), 'the English ask asks about the shelves');
$check(chatIsPantryAsk('was habe ich im Vorrat?'), 'the German ask asks about the shelves');
$check(chatIsPantryAsk('我有什么'), 'the Chinese ask asks about the shelves');
$check(!chatIsPantryAsk('ciao come stai'), 'a greeting is not a pantry question');
$check(!chatIsPantryAsk('metti il latte in dispensa'), 'a write is not a question: it must reach the tool loop');
$check(!chatIsPantryAsk('cosa scade?'), 'an expiry question is not a pantry listing');
ob_start();
geminiChatWithTools($db, 'not-a-real-key', 'cosa ho nella dispensa?', [], [], 'it', ['recipe_ask' => false]);
$pantryJson = json_decode((string)ob_get_clean(), true);
$check(($pantryJson['reply'] ?? '') === chatToolsText('it', 'pantry_empty_reply'),
    'an empty pantry answers «what do I have?» with the prompt-pack sentence, without the model');
$check(($pantryJson['actions'] ?? null) === [], 'the empty-pantry answer proposes nothing');

// ── 2. read tools print the truth, and no product is invented ────────────────────────────
$observation = chatToolsPantryList($db, ['days' => 3], 'it');
$check(str_contains($observation, 'Yogurt greco'), 'pantry_list(days=3) keeps what expires tomorrow');
$check(!str_contains($observation, 'Passata di pomodoro'), 'pantry_list(days=3) drops what expires next month');
$check(str_contains(chatToolsShoppingList($db, 'it'), chatToolsText('it', 'observation_empty')), 'an empty shopping list says "no result"');
$check(chatToolsFindPantryItem($db, 'Yogurt greco') !== null, 'an exact name finds the row');
$check(chatToolsFindPantryItem($db, 'Caviale Beluga') === null, 'a product nobody has is NOT invented');

// ── 3. a write is a proposal until the household confirms ────────────────────────────────
$model = static function (array $scripted) {
    return static function (array $contents) use (&$scripted) {
        $text = array_shift($scripted);
        return ['ok' => true, 'text' => $text ?? 'fatto', 'http_code' => 200, 'error' => null];
    };
};

$ask = $model(['TOOL: {"name":"pantry_use","args":{"name":"Yogurt greco","use_all":true}}', 'Ho proposto di finire lo yogurt.']);
$out = chatToolsRunLoop($db, 'it', [['role' => 'user', 'parts' => [['text' => 'finisci lo yogurt']]]], $ask);
$check(count($out['actions']) === 1 && $out['actions'][0]['tool'] === 'pantry_use', 'a write tool becomes an action');
$stockAfter = (float)$db->query("SELECT quantity FROM inventory i JOIN products p ON p.id = i.product_id WHERE p.name = 'Yogurt greco'")->fetchColumn();
$check(abs($stockAfter - 2.0) < 0.001, 'the model alone changed nothing (stock still 2)');

$ask = $model(['TOOL: {"name":"shopping_add","args":{"items":[{"name":"Latte"},{"name":"Pane"}]}}', 'Fatto.']);
$out = chatToolsRunLoop($db, 'it', [['role' => 'user', 'parts' => [['text' => 'aggiungi latte e pane']]]], $ask);
$before = (int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();
$check(count($out['actions']) === 1 && count($out['actions'][0]['params']['items']) === 2, 'shopping_add proposes both items');
$check($before === 0, 'nothing was written before the confirmation');

$res = chatToolsApply($db, 'shopping_add', $out['actions'][0]['params'], 'it');
$after = (int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();
$check(!empty($res['success']) && $after === 2, 'the confirmed proposal writes the list');
$check(chatToolsApply($db, 'pantry_list', [], 'it')['success'] === false, 'a read tool is refused on the confirm door');
$check(chatToolsApply($db, 'pantry_add', ['product_id' => 999999, 'location' => 'Dispensa'], 'it')['success'] === false, 'a product that does not exist is refused');

// an invented product is never matched into a real row
$ask = $model(['TOOL: {"name":"pantry_use","args":{"name":"Caviale Beluga"}}', 'Non ce l\'ho.']);
$out = chatToolsRunLoop($db, 'it', [['role' => 'user', 'parts' => [['text' => 'usa il caviale']]]], $ask);
$check($out['actions'] === [], 'an invented product never becomes a proposal');
$check(str_contains((string)(end($out['contents'])['parts'][0]['text'] ?? ''), 'Caviale Beluga'), 'the model is told which name was not found');

// ── 4. the loop always ends, and says so honestly ────────────────────────────────────────
$chatty = static function (array $contents) {
    return ['ok' => true, 'text' => 'TOOL: {"name":"pantry_stats","args":{}}', 'http_code' => 200, 'error' => null];
};
$out = chatToolsRunLoop($db, 'it', [['role' => 'user', 'parts' => [['text' => 'quanti prodotti ho?']]]], $chatty);
$check($out['rounds'] === CHAT_TOOL_MAX_ROUNDS, 'the loop stops after CHAT_TOOL_MAX_ROUNDS (' . $out['rounds'] . ')');
$check($out['error'] === 'tool_rounds_exhausted', 'a runaway model is reported, not hidden');
$check($out['reply'] === chatToolsText('it', 'answer_failed'), 'the household reads the prompt-pack sentence');

// ── 5. every locale carries the whole section, every tool has its line ───────────────────
$keys = ['persona', 'snapshot_header', 'snapshot_empty', 'pantry_empty_reply', 'snapshot_more', 'tool_header', 'tool_line',
    'tool_example', 'rules', 'recipe_rules', 'observation_header', 'observation_empty', 'observation_more',
    'observation_unknown_tool', 'observation_not_found', 'observation_proposed', 'observation_stop',
    'answer_failed', 'medicine_open',
    'proposal_use_title', 'proposal_use_summary', 'proposal_use_all_summary',
    'proposal_add_title', 'proposal_add_summary',
    'proposal_shopping_title', 'proposal_shopping_summary'];
foreach (['it', 'en', 'de', 'fr', 'es', 'pt', 'zh'] as $lang) {
    $pack = json_decode((string)file_get_contents($root . '/api/prompts/' . $lang . '.json'), true);
    $section = $pack['chat_tools'] ?? null;
    if (!is_array($section)) {
        $check(false, "api/prompts/{$lang}.json has a chat_tools section");
        continue;
    }
    $missing = array_values(array_filter($keys, static fn($k) => trim((string)($section[$k] ?? '')) === ''));
    $check($missing === [], "{$lang}: chat_tools carries every key" . ($missing ? ' (missing ' . implode(', ', $missing) . ')' : ''));
    $noDesc = array_values(array_filter(array_keys(chatToolsCatalog()), static fn($t) => trim((string)($section['tool_desc'][$t] ?? '')) === ''));
    $check($noDesc === [], "{$lang}: every tool has a description" . ($noDesc ? ' (missing ' . implode(', ', $noDesc) . ')' : ''));
    $block = chatToolsCatalogBlock($lang);
    $check($block !== '' && !str_contains($block, 'tool_desc'), "{$lang}: the tool list is printed in the household's language");
}

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} chat tools checks passed.\n";
