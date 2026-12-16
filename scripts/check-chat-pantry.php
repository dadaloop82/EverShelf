<?php
/**
 * check-chat-pantry.php — the chat-reply pantry validator.
 *
 * A kitchen-chat reply is free text: the prompt asks the model to use only the shelves, but the
 * household reported dishes with ingredients that are no longer in the pantry. `geminiChat()`
 * runs `geminiChatRecipeMissingIngredients()` on the reply's own ingredient list (the same parser
 * as chat_to_recipe) and rewrites or refuses a reply that names a product the shelves do not
 * hold. These cases lock the matcher the validator relies on:
 *
 *   php scripts/check-chat-pantry.php
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/es-chat-pantry-' . getmypid();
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

$items = [
    ['product_id' => 1, 'name' => 'Pane bianco', 'quantity' => 400, 'unit' => 'g', 'location' => 'Dispensa'],
    ['product_id' => 2, 'name' => 'Uovo medio', 'quantity' => 6, 'unit' => 'pz', 'location' => 'Frigo'],
    ['product_id' => 3, 'name' => 'Passata di pomodoro', 'quantity' => 700, 'unit' => 'g', 'location' => 'Dispensa'],
    // A trace the pantry already calls finished must NOT validate an ingredient.
    ['product_id' => 4, 'name' => 'Burro', 'quantity' => 0.1, 'unit' => 'g', 'location' => 'Frigo'],
];

$reply = <<<TEXT
## Crostini veloci

### Ingredienti
- Pane bianco: 4 fette
- Uova: 2
- Burro: 30 g
- Sale: q.b.
- Olio extravergine d'oliva: 1 cucchiaio

### Preparazione
1. Tosta il pane.
TEXT;

$missing = geminiChatRecipeMissingIngredients($reply, $items);
$check(in_array('Burro', $missing, true), 'a finished product (trace below threshold) is reported missing');
$check(!in_array('Pane bianco', $missing, true), 'an in-stock product matches its list name');
$check(!in_array('Uova', $missing, true), 'singular/plural pantry form matches (Uova -> Uovo medio)');
$check(!in_array('Sale', $missing, true), 'a free staple is never missing');
$check(!in_array("Olio extravergine d'oliva", $missing, true), 'a free staple with qualifiers is never missing');

$cookable = <<<TEXT
## Pasta al pomodoro

Ingredienti:
- Pasta: 200 g
- Passata di pomodoro: 300 g
- Sale: q.b.

Preparazione:
1. Cuoci la pasta.
TEXT;
$check(
    in_array('Pasta', geminiChatRecipeMissingIngredients($cookable, $items), true),
    'only the missing ingredient is flagged'
);

$plainAdvice = 'Per pulire una padella in ferro usa sale grosso e olio.';
$check(geminiChatRecipeMissingIngredients($plainAdvice, $items) === [], 'a non-recipe reply has no ingredient section to flag');

$emptyPantry = geminiChatRecipeMissingIngredients($reply, []);
$check(in_array('Pane bianco', $emptyPantry, true) && in_array('Burro', $emptyPantry, true), 'an empty pantry flags every non-staple ingredient');

array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} check(s), passed {$pass}.\n");
    exit(1);
}
echo "PASS: all {$pass} chat pantry checks passed.\n";
