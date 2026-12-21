<?php
/**
 * check-shopping-family-sync.php — guard test for the shopping-list family & sync report.
 *
 *   php scripts/check-shopping-family-sync.php
 *
 * Reported: «ho appena fatto la spesa ma la lista contiene ancora molti articoli che ho già
 * comprato in abbondanza … la lista si deve aggiornare man mano che inserisco le cose
 * comprate e ogni cosa deve avere la sua associazione "generica" per poter essere comparata
 * con la lista della spesa».
 *
 * Locks five rules:
 *  1. A prepared-salad brand is not a dish: Star/Ponti/Rio Mare products keep their own
 *     generic (sugo, aceto, camomilla, tonno…), and only the NAME can make a rice salad.
 *  2. The canonical generic (the family the list compares with) is consistent: a typo/plural
 *     («Limones»), a stale label («Alcolici»), a container/package title («Frutta fresca
 *     Nettarine…», «Tavoletta di cioccolato…», «Scatola di sardine») and two spellings of the
 *     same shelf («Cereali muesli…») all resolve to ONE family; a container answer is never
 *     used as the specific («Pesce surgelato merluzzo…» stays Pesce).
 *  3. Retitling follows the SMART CACHE's family, never a fresh re-derivation: a row is not
 *     renamed to a name the index cannot find (that is the prune/auto-add loop), and with no
 *     cache nothing is renamed.
 *  4. A purchase updates the list at once: the auto-add asks the same "still needed" predicate
 *     as the prune (no add/remove loop when the family sits on the shelf), it stores the
 *     row's own ask (`need_qty`/`need_unit`), and a purchase that satisfies the ask takes the
 *     row off even when the 30-day plan would ask for more.
 *  5. The migration repairs the stored generics the LEAD word proves (and leaves alone a
 *     family the title only mentions or the lead cannot prove).
 */

$root  = dirname(__DIR__);
$tmp   = sys_get_temp_dir() . '/es-shop-family-' . getmypid();
@mkdir($tmp, 0775, true);
$env   = $tmp . '/.env';
file_put_contents($env, "APP_LANG=it\nSHOPPING_MODE=internal\nPRODUCT_KIND_PREFIX=false\n");
putenv("EVERSHELF_ENV_FILE={$env}");
$_ENV['EVERSHELF_ENV_FILE'] = $env;
define('CRON_MODE', true);
require $root . '/api/index.php';

// The removal path unlinks data/smart_shopping_cache.json (the household's cache). In CI
// the file is not committed; on a live checkout keep a copy and put it back on exit.
$liveCache = $root . '/data/smart_shopping_cache.json';
$cacheBackup = null;
if (is_file($liveCache)) {
    $cacheBackup = $tmp . '/smart_shopping_cache.json.bak';
    @copy($liveCache, $cacheBackup);
    register_shutdown_function(static function () use ($liveCache, $cacheBackup): void {
        if ($cacheBackup !== null && is_file($cacheBackup)) {
            @copy($cacheBackup, $liveCache);
        }
    });
}

$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        return;
    }
    $fail++;
    fwrite(STDERR, "FAIL: {$label}\n");
};

// ── 1. The canonical generic (family) ─────────────────────────────────────────────────────
$check(isPreparedSaladProduct('Sugo pronto Il mio gran ragù con salsiccia', 'STAR') === false,
    'a Star sauce is not a prepared salad');
$check(isPreparedSaladProduct('Aceto di vino rosso pet', 'Ponti') === false,
    'a Ponti vinegar is not a prepared salad');
$check(isPreparedSaladProduct('Camomilla solubile 20g', 'Star') === false,
    'a Star chamomile is not a prepared salad');
$check(isPreparedSaladProduct('Filetti di Tonno all’olio d’oliva peperoncino', 'Rio Mare') === false,
    'a Rio Mare tuna is not a prepared salad');
$check(isPreparedSaladProduct('Insalata di Riso', 'Ponti') === true,
    'Ponti Insalata di Riso is a prepared salad by NAME');
$check(computeShoppingName('Sugo pronto Il mio gran ragù con salsiccia', 'conserve', 'STAR') === 'Sughi',
    'a Star sugo keeps the family Sughi');

$genericCases = [
    ['Limones', 'Limoni', 'a Spanish/typo plural joins the lemons family'],
    ['Liquore sambuca - massari - massari - massari', 'Liquori', 'a liqueur joins the Liquori family'],
    ['Frutta fresca Nettarine polpa bianca', 'Nettarine', 'a container title takes the article as family'],
    ['Cereali muesli alla frutta e miele', 'Cereali', 'two spellings of muesli are one family'],
    ['Tavoletta di cioccolato bianco ricetta originale', 'Cioccolato', 'a packaging word is not a family'],
    ['scatola di sardine', 'Sardine', 'Scatola di sardine joins Sardine'],
    ['Pesce surgelato merluzzo nordico al limone', 'Pesce', 'a container answer (Surgelati) is not a specific'],
];
foreach ($genericCases as [$input, $want, $label]) {
    $got = computeShoppingName($input);
    $check($got === $want, "{$label}: '{$input}' → '{$got}', expected '{$want}'");
}

// ── 2. Retitle follows the smart cache's family, never a fresh derivation ─────────────────
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
initializeDB($db);
migrateDB($db);

$insertList = $db->prepare('INSERT INTO shopping_list (name, raw_name, specification) VALUES (?, ?, ?)');
$insertList->execute(['Nettarine', 'Frutta fresca Nettarine polpa bianca', '🔵 Previsione']);
$insertList->execute(['Bevande', 'Preparato solubile Ovomaltine', '🟡 A breve']);
$insertList->execute(['Latte', 'Yougurth fior di latte', '⚡ Urgente']);
$insertList->execute(['Miei appunti', 'Latte intero', '']);   // typed by the household

$smart = [
    ['name' => 'Frutta fresca Nettarine polpa bianca', 'shopping_name' => 'Nettarine', 'current_qty' => 0.0, 'urgency' => 'high', 'unit' => 'g', 'period_usage' => 300.0],
    ['name' => 'Preparato solubile Ovomaltine', 'shopping_name' => 'Bevande', 'current_qty' => 0.0, 'urgency' => 'medium', 'unit' => 'g', 'period_usage' => 200.0],
    ['name' => 'Yougurth fior di latte', 'shopping_name' => 'Yogurt', 'current_qty' => 0.0, 'urgency' => 'critical', 'unit' => 'conf', 'period_usage' => 2.0],
];
internalShoppingRetitleFamilies($db, []);   // no cache = no knowledge
$rowNames = $db->query('SELECT name FROM shopping_list ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$check($rowNames === ['Nettarine', 'Bevande', 'Latte', 'Miei appunti'],
    'with no smart cache nothing is retitled: ' . implode(',', $rowNames));
internalShoppingRetitleFamilies($db, $smart);
$rowNames = $db->query('SELECT name FROM shopping_list ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$check($rowNames === ['Nettarine', 'Bevande', 'Yogurt', 'Miei appunti'],
    'only the row whose smart item carries another family is retitled: ' . implode(',', $rowNames));

// ── 3. Auto-add asks the same predicate as the prune, and stores the row's ask ────────────
$db->exec("DELETE FROM shopping_list");
$db->prepare("INSERT INTO products (id, name, brand, category, unit, default_quantity, package_unit, shopping_name)
              VALUES (991001, 'Latte intero', '', 'latticini', 'conf', 1, '', 'Latte')")->execute();
$db->prepare("INSERT INTO inventory (product_id, location, quantity, expiry_date) VALUES (991001, 'frigo', 6, date('now', '+30 days'))")->execute();
$smartLatte = [[
    'product_id' => 991001, 'name' => 'Latte intero', 'shopping_name' => 'Latte', 'unit' => 'conf',
    'default_qty' => 1, 'current_qty' => 0, 'family_qty' => 6, 'period_usage' => 2,
    'daily_rate' => 0.1, 'days_left' => 0, 'edible_days' => 14, 'urgency' => 'critical',
    'reasons' => ['out_of_stock'], 'score' => 120, 'suggested_qty' => 1, 'suggested_unit' => 'conf',
]];
$res = internalShoppingAutoAddCritical($db, $smartLatte);
$check(($res['added'] ?? 0) === 0, 'auto-add does not re-add a family that sits on the shelf (6 conf)');
$check((int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn() === 0, 'no row was written for the covered family');

$db->exec("DELETE FROM inventory WHERE product_id = 991001");
$res = internalShoppingAutoAddCritical($db, $smartLatte);
$row = $db->query('SELECT name, raw_name, specification, need_qty, need_unit FROM shopping_list LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$check(($res['added'] ?? 0) === 1 && ($row['name'] ?? '') === 'Latte',
    'with the shelf empty the family is added (got ' . json_encode($row, JSON_UNESCAPED_UNICODE) . ')');
$check((float)($row['need_qty'] ?? 0) === 1.0 && ($row['need_unit'] ?? '') === 'conf',
    'the row stores the ask it prints (need_qty/need_unit)');
$check(str_contains((string)($row['specification'] ?? ''), '🛒'), 'the row specification carries the 🛒 ask');


// ── 4. A purchase that satisfies the row's ask takes the row off ───────────────────────────
$db->exec("DELETE FROM shopping_list");
$db->exec("DELETE FROM products WHERE id = 991001");
$db->prepare("INSERT INTO products (id, name, brand, category, unit, default_quantity, package_unit, shopping_name)
              VALUES (991002, 'Marmellata albicocche', '', 'conserve', 'conf', 425, 'g', 'Marmellate')")->execute();
// 3 confezioni eaten in the last 10 days → the 30-day plan still wants more than the jar bought.
$txIns = $db->prepare("INSERT INTO transactions (product_id, type, quantity, location, created_at) VALUES (991002, 'out', ?, 'dispensa', ?)");
foreach ([1.0, 1.0, 1.0] as $i => $q) {
    $txIns->execute([$q, date('Y-m-d H:i:s', strtotime('-' . (10 - $i) . ' days'))]);
}
$db->prepare("INSERT INTO shopping_list (name, raw_name, specification, need_qty, need_unit)
              VALUES ('Marmellate', 'Marmellata albicocche', '🟠 Presto · 🛒 Almeno: 1 conf', 1, 'conf')")->execute();
$db->prepare("INSERT INTO inventory (product_id, location, quantity, expiry_date) VALUES (991002, 'dispensa', 1, date('now', '+200 days'))")->execute();

$eval = shoppingEvaluateFamilyRestock($db, 991002);
$ask  = shoppingListAskForGeneric($db, (string)$eval['generic']);
$check($ask !== null && (float)$ask['qty'] === 1.0 && $ask['unit'] === 'conf',
    'the list ask is read from need_qty/need_unit: ' . json_encode($ask));
$parsed = shoppingParseListNeed('🟠 Presto · 🛒 Almeno: 1 conf');
$check($parsed !== null && $parsed['qty'] === 1.0 && $parsed['unit'] === 'conf', 'spec ask parsed (conf)');
$parsedKg = shoppingParseListNeed('⚡ Urgente · 🛒 Almeno: 1 kg');
$check($parsedKg !== null && $parsedKg['qty'] === 1000.0 && $parsedKg['unit'] === 'g', 'spec ask parsed (kg → g)');

$after = shoppingHandleRestockAfterAdd($db, 991002, 1.0, 'conf');
$check(($after['removed'] ?? false) === true && ($after['fulfilled'] ?? '') === 'list_ask' && empty($after['shopping_kept']),
    'a purchase matching the listed ask removes the row: ' . json_encode($after['remaining'] ?? [], JSON_UNESCAPED_UNICODE));
$check((int)$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn() === 0,
    'the row is gone even though the 30-day plan still wants more');

// Not enough bought: the row stays and is refreshed with the remaining need.
$db->exec("UPDATE inventory SET quantity = 0.5 WHERE product_id = 991002");
$db->prepare("INSERT INTO shopping_list (name, raw_name, specification, need_qty, need_unit)
              VALUES ('Marmellate', 'Marmellata albicocche', '🟠 Presto · 🛒 Almeno: 1 conf', 1, 'conf')")->execute();
$kept = shoppingHandleRestockAfterAdd($db, 991002, 0.5, 'conf');
$rowKept = $db->query('SELECT name, need_qty, need_unit, specification FROM shopping_list LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$check(($kept['removed'] ?? true) === false && ($rowKept['name'] ?? '') === 'Marmellate',
    'half the ask keeps the row (got ' . json_encode($kept['shopping_kept'] ?? null) . ')');
$check((float)($rowKept['need_qty'] ?? 0) > 0, 'the kept row carries its refreshed ask');

// The ask is what to BUY, not what to HAVE: a «Compra: 2 conf» row is NOT answered by the
// 2 conf already on the shelf — only by the purchase. The rule compares the amount added
// now with the row's ask, never the stock level.
$askTwo = ['qty' => 2.0, 'unit' => 'conf'];
$check(!shoppingEvalCoversListAsk($eval, $askTwo, 0.5, 'conf'),
    'stock already on the shelf does not answer a «Compra: 2» row (only 0.5 bought)');
$check(shoppingEvalCoversListAsk($eval, $askTwo, 2.0, 'conf'),
    'buying the 2 conf the row asks for answers it');
$check(shoppingEvalCoversListAsk($eval, ['qty' => 1.0, 'unit' => 'kg'], 1000.0, 'g'),
    'one kg bought answers a «1 kg» ask');


// ── 5. The migration repairs what the LEAD word proves, and nothing else ────────────────────
$mig = new PDO('sqlite::memory:');
$mig->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
initializeDB($mig);
migrateDB($mig);   // schema + every other migration marked done on an empty DB
$insProd = $mig->prepare('INSERT INTO products (name, brand, category, shopping_name) VALUES (?, ?, ?, ?)');
$seed = [
    ['Limones', '', 'frutta', 'Limones'],
    ['Liquore sambuca - massari - massari - massari', '', 'altro', 'Alcolici'],
    ['Pan Bauletto Cereali e Soia', '', 'pane', 'Cereali'],
    ['Sugo alle verdure', '', 'conserve', 'Verdure'],
    ['Cereali muesli alla frutta e miele', '', 'cereali', 'Muesli alla'],
    ['Tavoletta di cioccolato bianco ricetta originale', 'Lindt', 'dolci', 'Tavolette di cioccolato'],
    ['scatola di sardine', '', 'conserve', 'Scatole di sardine'],
    // Must NOT move: the keyword is only mentioned mid-title, and the lead is not proven.
    ['Salsa Il mio gran ragù Extragusto', 'Star', 'condimenti', 'Salsa'],
    ['Frutta secca Mandorle sgusciate', '', 'frutta', 'Mandorle'],
];
foreach ($seed as $row) {
    $insProd->execute($row);
}
// Re-arm ONLY the migration under test, then run the boot path again.
$mig->exec("DELETE FROM app_settings WHERE key = 'migration_shopping_family_generic_v1'");
migrateDB($mig);
$fam = [];
foreach ($mig->query('SELECT name, shopping_name FROM products')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $fam[$r['name']] = $r['shopping_name'];
}
$check(($fam['Limones'] ?? '') === 'Limoni', 'migration: Limones → Limoni');
$check(($fam['Liquore sambuca - massari - massari - massari'] ?? '') === 'Liquori', 'migration: Alcolici → Liquori');
$check(($fam['Pan Bauletto Cereali e Soia'] ?? '') === 'Pane', 'migration: Pan Bauletto → Pane');
$check(($fam['Sugo alle verdure'] ?? '') === 'Sughi', 'migration: Sugo alle verdure → Sughi');
$check(($fam['Cereali muesli alla frutta e miele'] ?? '') === 'Cereali', 'migration: Muesli alla → Cereali');
$check(($fam['Tavoletta di cioccolato bianco ricetta originale'] ?? '') === 'Cioccolato', 'migration: Tavolette di cioccolato → Cioccolato');
$check(($fam['scatola di sardine'] ?? '') === 'Sardine', 'migration: Scatole di sardine → Sardine');
$check(($fam['Salsa Il mio gran ragù Extragusto'] ?? '') === 'Salsa', 'migration leaves a mid-title keyword alone (Salsa)');
$check(($fam['Frutta secca Mandorle sgusciate'] ?? '') === 'Mandorle', 'migration leaves an unproven lead alone (Mandorle)');

@unlink($env);
@rmdir($tmp);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} shopping family/sync check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} shopping family/sync checks passed.\n";

