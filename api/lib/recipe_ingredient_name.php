<?php
/**
 * EverShelf — the NAME of a recipe ingredient.
 *
 * A chat reply writes a real ingredient line the way a person does: the label in bold, a colon,
 * the measure, and often a remark («**Riso Ribes** (o Basmati): 160 g», «**Formaggio Monte
 * Veronese DOP**: 60 g (tagliato a cubetti)», «**Spinaci surgelati:** (circa 3-4 cubetti) 150 g»).
 * The line parser takes the quantity; this file takes the NAME.
 *
 * Dropping the commentary is what lets the pantry matcher find the product the household really
 * has: keeping it made a transferred recipe answer «non in dispensa» about food standing on the
 * shelf (measured on the field install, archive rows 1997-2000: «Riso Ribes (o Basmati»,
 * «Spinaci surgelati: (circa 3-4 cubetti», «uova fresche: 2 uova *(scadono tra 3 giorni!»,
 * «Formaggio Monte Veronese DOP: (tagliato a cubetti piccoli o a scaglie»).
 *
 * Two callers, one rule: the chat→recipe parser (`recipeChatParseIngredientLine()` in
 * api/index.php) and the one-off repair of the archive already stored
 * (api/database.php → `migration_recipe_ingredient_names_v1`).
 */

/**
 * Split an ingredient line into its LABEL and the rest of the line.
 *
 * The model bolds the label and writes the measure (plus its remarks) after a colon:
 * «**Riso Ribes** (o Basmati): 160 g». `has` tells a real label from a line without a colon, and
 * `rest` is where the quantity lives.
 *
 * @return array{label:string,rest:string,has:bool}
 */
function recipeIngredientSplitLabel(string $line): array
{
    if (preg_match('/^(.{1,60}?)\s*:\s*(.*)$/u', $line, $m)) {
        return ['label' => trim($m[1]), 'rest' => trim($m[2]), 'has' => true];
    }
    return ['label' => trim($line), 'rest' => '', 'has' => false];
}

/**
 * A parenthetical is a NOTE about the food — not part of its name — when it carries a number
 * («(250 g)», «(circa 3-4 cubetti)»), three-plus words («(tagliato a cubetti piccoli)») or is a
 * caption of its own («(facoltativo)», «(per servire|da servire|可选|可選)», «(q.b.)»).
 *
 * A short, numberless one is kept, because that is how a reply names a brand
 * («Ceci (Primia)», «Riso (Curtiriso)») and the pantry matcher reads it as a hint.
 */
function recipeIngredientIsNoteParen(string $content): bool
{
    $content = trim($content);
    if ($content === '') {
        return true;
    }
    if (preg_match('/^(?:facoltativ[oi]|optional|facultatif|opcional|nach belieben|per servire|da servire|可选|可選'
        . '|to serve|zum servieren|pour servir|para servir|q\.?\s?b\.?|quanto basta|to taste'
        . '|nach geschmack|selon go[uû]t|al gusto)$/iu', $content)) {
        return true;
    }
    if (preg_match('/\d/u', $content)) {
        return true;
    }
    return count(preg_split('/\s+/u', $content) ?: []) >= 3;
}

/**
 * The product name inside an ingredient line: markdown gone, notes gone, a torn parenthesis and
 * everything after it gone (an unclosed remark is not a name).
 */
function recipeIngredientCleanName(string $name): string
{
    $n = str_replace(['**', '__', '`'], '', $name);
    // A torn parenthetical: the reply's remark lost its closing bracket, so nothing after the
    // opening one belongs to the name («Spinaci surgelati: (circa 3-4 cubetti»).
    $n = preg_replace('/\s*[\(\[](?:[^\)\]]*)$/u', '', $n) ?? $n;
    // Notes in parentheses; brand hints stay.
    $n = preg_replace_callback(
        '/[\(\[]([^\)\]]*)[\)\]]/u',
        static fn(array $m): string => recipeIngredientIsNoteParen((string)$m[1]) ? ' ' : $m[0],
        $n
    ) ?? $n;
    // A stray bracket left alone (unbalanced): take the brackets away, keep the words.
    if (substr_count($n, '(') !== substr_count($n, ')') || substr_count($n, '[') !== substr_count($n, ']')) {
        $n = str_replace(['(', ')', '[', ']'], ' ', $n);
    }
    $n = preg_replace('/\s{2,}/u', ' ', $n) ?? $n;
    // «Sale q.b.» / «Sale quanto basta»: the measure, never part of the name.
    $n = preg_replace('/\s*q\.?\s?b\.?\s*$/iu', '', $n) ?? $n;
    $n = preg_replace('/^[\s:;,\-–—*\/]+|[\s:;,\-–—*\/]+$/u', '', $n) ?? $n;
    $n = preg_replace('/^(?:di|of|de|du|von)\s+/iu', '', $n) ?? $n;
    $n = preg_replace('/^d[\'’]\s*/iu', '', $n) ?? $n;
    return trim(preg_replace('/\s{2,}/u', ' ', $n) ?? $n);
}

/**
 * A line under «Ingredienti» that is not an ingredient.
 *
 * The servings line of the label («### Ingredienti per 2 persone:» → «per 2 persone») and the
 * cupboard line («Da casa: olio, sale e pepe») are read as articles by the line parser; both were
 * printed in the sheet as a product the pantry does not have, which is noise about a fact nobody
 * asked to stock.
 */
function recipeIngredientIsMetaName(string $name): bool
{
    $n = trim($name);
    if ($n === '') {
        return true;
    }
    // «per 2 persone», «per 4 crêpes», «for 2 people» — the servings line, in the six languages.
    if (preg_match('/^(?:per|for|f[üu]r|pour|para|voor|dla|для)\s+\d+/iu', $n)) {
        return true;
    }
    // The pantry itself, not an article of it.
    return (bool)preg_match(
        '/^(?:da\s+casa|in\s+casa|dalla\s+dispensa|in\s+dispensa|dispensa|pantry(?:\s+staples)?|家中常备|家里有|食品柜|储藏室'
        . '|from\s+(?:home|the\s+pantry)|aus\s+dem\s+vorrat|vorrat|du\s+placard|de\s+la\s+despensa|despensa)$/iu',
        $n
    );
}
