<?php
/**
 * check-shopping-typed-name.php — guard test for issue #368.
 *
 *   php scripts/check-shopping-typed-name.php          every language
 *   php scripts/check-shopping-typed-name.php en it    only these
 *
 * Reported: a manually added item was cut to its first word ("hydrogen peroxide" →
 * "Hydrogen", "Toilet Paper" → "Toilet"), because `shoppingAddItemsCore()` asked
 * `computeShoppingName()` — a PRODUCT-TITLE rule whose last resort is the first significant
 * token. A typed name now keeps the vocabulary's answer when there is one (a curated
 * phrase/keyword, or the family of a product already in the pantry) and is otherwise stored
 * whole (`shoppingTypedListName()`). The family rule for product titles is unchanged.
 * Every language runs in its own process: the vocabulary is read once per process.
 */

$root  = dirname(__DIR__);
$cases = [
    'en' => [
        'typed' => [
            ['hydrogen peroxide', 'Hydrogen peroxide'],
            ['toilet paper', 'Toilet paper'],
            ['dish soap', 'Dish soap'],
            ['olive oil', 'Olive oil'],
        ],
        // A product TITLE still uses the family rule: the first token when nothing knows the name.
        'family' => [
            ['hydrogen peroxide', 'Hydrogen'],
            ['toilet paper', 'Toilet'],
        ],
        'product' => [],
    ],
    'it' => [
        'typed' => [
            ['carta igienica', 'Carta igienica'],
            ['acqua ossigenata', 'Acqua ossigenata'],
            ['sapone piatti', 'Sapone piatti'],
            // The vocabulary still wins when it has an answer.
            ['latte intero', 'Latte'],
            ['petto di pollo a fette', 'Petto di pollo'],
        ],
        'family' => [
            ['carta igienica', 'Carta'],
        ],
        // A product already in the pantry answers with its own family: [product name, shopping_name, typed, expected].
        'product' => [
            ['Nutella', 'Crema di nocciole', 'nutella', 'Crema di nocciole'],
        ],
    ],
];

// ── Child: one language ───────────────────────────────────────────────────────────────────
if (($argv[1] ?? '') === '--child') {
    $lang = (string)($argv[2] ?? '');
    $tmp  = sys_get_temp_dir() . '/es-typed-name-' . getmypid();
    @mkdir($tmp, 0775, true);
    $env = $tmp . '/.env';
    file_put_contents($env, "APP_LANG={$lang}\nPRODUCT_KIND_PREFIX=false\n");
    putenv("EVERSHELF_ENV_FILE={$env}");
    $_ENV['EVERSHELF_ENV_FILE'] = $env;
    define('CRON_MODE', true);
    require $root . '/api/index.php';

    $pass = 0;
    $fail = 0;
    $check = static function (bool $cond, string $label) use (&$pass, &$fail, $lang): void {
        if ($cond) {
            $pass++;
            return;
        }
        $fail++;
        fwrite(STDERR, "FAIL [{$lang}] {$label}\n");
    };

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    initializeDB($db);
    migrateDB($db);

    foreach ($cases[$lang]['typed'] ?? [] as [$input, $want]) {
        $got = shoppingTypedListName($db, $input);
        $check($got === $want, "typed '{$input}' → '{$got}', expected '{$want}'");
    }
    foreach ($cases[$lang]['family'] ?? [] as [$input, $want]) {
        $got = computeShoppingName($input);
        $check($got === $want, "family of '{$input}' is '{$got}', expected '{$want}' (product titles unchanged)");
    }
    foreach ($cases[$lang]['product'] ?? [] as [$pname, $pshopping, $typed, $want]) {
        $db->prepare('INSERT INTO products (name, shopping_name, is_medical) VALUES (?, ?, 0)')
           ->execute([$pname, $pshopping]);
        $got = shoppingTypedListName($db, $typed);
        $check($got === $want, "pantry product keeps its family: '{$typed}' → '{$got}', expected '{$want}'");
    }

    // End to end: shopping_add stores the whole typed name and the read-path passes keep it.
    $sample = (string)($cases[$lang]['typed'][0][0] ?? '');
    $want   = (string)($cases[$lang]['typed'][0][1] ?? '');
    if ($sample !== '') {
        $res = shoppingAddItemsCore($db, [['name' => $sample]]);
        $check(($res['added'] ?? 0) === 1, "shopping_add added '{$sample}'");
        $row = $db->query('SELECT name, raw_name FROM shopping_list LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $check(($row['name'] ?? '') === $want, "stored list row is '{$row['name']}', expected '{$want}'");
        internalShoppingNormalizeNames($db);
        internalShoppingRetitleFamilies($db);
        internalShoppingDedupeGenerics($db);
        $row = $db->query('SELECT name FROM shopping_list LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $check(($row['name'] ?? '') === $want, "the read passes keep '{$want}' (got '{$row['name']}')");
        $again = shoppingAddItemsCore($db, [['name' => $sample]]);
        $check(($again['added'] ?? 0) === 0, 'the same typed item is not added twice');
        $check(evershelfShoppingListLookup($db, $sample)['in_list'] === true, 'the typed item is found in the list');
    }

    @unlink($env);
    @rmdir($tmp);
    printf("%s: %d checks, %d failed\n", $lang, $pass + $fail, $fail);
    exit($fail === 0 ? 0 : 1);
}

// ── Parent: one process per language ──────────────────────────────────────────────────────
$wanted = array_slice($argv, 1) ?: array_keys($cases);
$failed = [];
foreach ($wanted as $lang) {
    if (!isset($cases[$lang])) {
        fwrite(STDERR, "no cases for language '{$lang}'\n");
        $failed[] = $lang;
        continue;
    }
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($lang), $code);
    if ($code !== 0) {
        $failed[] = $lang;
    }
}
if ($failed) {
    fwrite(STDERR, 'typed shopping names: failing language(s): ' . implode(', ', $failed) . "\n");
    exit(1);
}
echo "typed shopping names: all cases hold\n";
