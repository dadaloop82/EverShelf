<?php
/**
 * EverShelf — the vocabulary layer.
 *
 * Product names, genres, brands, plurals and the "what does this title mean" rules are
 * DATA: api/vocab/<lang>.json. This file is the algorithm that reads them, and it must
 * stay language-neutral — no product word, no genre, no brand, and no preg_match on
 * vocabulary ever belongs here. Adding a language = adding a JSON file; a missing entry
 * never invents anything.
 *
 * Term syntax inside the JSON (one term is one array item):
 *   "pane"                a whole word
 *   "pomodor*"            a stem (matches pomodoro, pomodori, pomodorini…)
 *   "fette biscottate"    consecutive words (a phrase)
 *   "estratto+vaniglia"   all these words, in any order
 */

/** Vocabulary file for a language, English as the fallback of the fallback. */
function evershelfVocabPath(string $lang): string {
    $lang = preg_replace('/[^a-z]/', '', strtolower($lang));
    $dir  = __DIR__ . '/../vocab/';
    if ($lang !== '' && is_file($dir . $lang . '.json')) {
        return $dir . $lang . '.json';
    }
    if (is_file($dir . 'en.json')) {
        return $dir . 'en.json';
    }
    return $dir . 'it.json';
}

/**
 * The vocabulary of a language (cached).
 *
 * An explicit language wins; otherwise the effective server language is used (APP_LANG, then
 * the client's declared language, then English — see evershelfEffectiveLang()). The old
 * hardcoded `it` fallback is what put Italian genres on an English household's products
 * (issue #346).
 */
function evershelfVocab(?string $lang = null): array {
    static $cache = [];
    $lang = function_exists('evershelfEffectiveLang')
        ? evershelfEffectiveLang($lang)
        : strtolower(trim((string)($lang ?? env('APP_LANG', 'en'))));
    if ($lang === '') {
        $lang = 'en';
    }
    if (!isset($cache[$lang])) {
        $path = evershelfVocabPath($lang);
        $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
        $cache[$lang] = is_array($data) ? $data : [];
    }
    return $cache[$lang];
}

/**
 * Meal-plan keyword map merged from every shipped vocabulary.
 *
 * Each `api/vocab/<lang>.json` carries `meal_plan_keywords` (meal plan type → words used to
 * detect that type on a shelf). All languages are merged so a product named in another
 * language still matches, and no word list stays in PHP or JS code.
 *
 * @return array<string,list<string>>
 */
function evershelfMealPlanKeywords(): array {
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $seen = [];
    foreach (glob(__DIR__ . '/../vocab/*.json') ?: [] as $file) {
        $data = json_decode((string)file_get_contents($file), true);
        foreach ((array)($data['meal_plan_keywords'] ?? []) as $type => $words) {
            foreach ((array)$words as $word) {
                $word = trim((string)$word);
                if ($word !== '') {
                    $seen[$type][$word] = true;
                }
            }
        }
    }
    $map = [];
    foreach ($seen as $type => $set) {
        $map[$type] = array_keys($set);
    }
    return $map;
}

/**
 * Terms for one data key across EVERY shipped vocabulary (multilingual by data).
 *
 * A recipe can be written in a different language than the UI (an English Mealie recipe on
 * an Italian household), so ingredient classification cannot read only the active vocabulary.
 *
 * @return list<string>
 */
function evershelfVocabAllTerms(string $key): array {
    static $cache = [];
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $seen = [];
    foreach (glob(__DIR__ . '/../vocab/*.json') ?: [] as $file) {
        $data = json_decode((string)file_get_contents($file), true);
        foreach ((array)($data[$key] ?? []) as $term) {
            $term = trim((string)$term);
            if ($term !== '' && !isset($seen[$term])) {
                $seen[$term] = true;
            }
        }
    }
    return $cache[$key] = array_keys($seen);
}

/** True when the character is one the tokenizer keeps INSIDE a word (data, not code). */
function vocabIsSeparator(string $char): bool {
    static $seps = null;
    if ($seps === null) {
        $list = (string)(evershelfVocab()['word_separators'] ?? " \t\n\r.,;:!?()[]{}\"'«»…/\\-–—_+*&%#@|");
        $seps = [];
        foreach (mb_str_split($list, 1, 'UTF-8') as $c) {
            $seps[$c] = true;
        }
    }
    return isset($seps[$char]);
}

/** Lowercase + diacritics folded, spaces collapsed (no regex, works for any script). */
function vocabFold(string $text): string {
    $fold = (array)(evershelfVocab()['fold'] ?? []);
    $out  = mb_strtolower(strtr(trim($text), $fold), 'UTF-8');
    $collapsed = '';
    $prevSpace = false;
    foreach (mb_str_split($out, 1, 'UTF-8') as $ch) {
        $isSpace = $ch === ' ';
        if ($isSpace && $prevSpace) {
            continue;
        }
        $collapsed .= $ch;
        $prevSpace = $isSpace;
    }
    return $collapsed;
}


/**
 * Words of a name, folded. Language-neutral: a "word" is any run of characters the
 * vocabulary does not list as separators, so Latin, accented, Cyrillic and CJK all work.
 *
 * @return list<string>
 */
function vocabTokens(string $text): array {
    $fold   = vocabFold($text);
    $tokens = [];
    $cur    = '';
    foreach (mb_str_split($fold, 1, 'UTF-8') as $ch) {
        if ($ch === ' ' || vocabIsSeparator($ch)) {
            if ($cur !== '') {
                $tokens[] = $cur;
                $cur = '';
            }
            continue;
        }
        $cur .= $ch;
    }
    if ($cur !== '') {
        $tokens[] = $cur;
    }
    return $tokens;
}

/**
 * Best match of one term against tokens: [startIndex, wordCount] or null.
 * "+" terms (all words, any order) score by the earliest matched part and the
 * number of required parts — still no product word in the algorithm.
 *
 * @return array{0:int,1:int}|null
 */
function vocabTermMatchScore(array $tokens, string $term): ?array {
    $term = trim($term);
    if ($term === '' || $tokens === []) {
        return null;
    }
    if (str_contains($term, '+')) {
        $parts = explode('+', $term);
        $earliest = null;
        foreach ($parts as $part) {
            $score = vocabTermMatchScore($tokens, $part);
            if ($score === null) {
                return null;
            }
            if ($earliest === null || $score[0] < $earliest) {
                $earliest = $score[0];
            }
        }
        return [$earliest, count($parts)];
    }
    $isStem = str_ends_with($term, '*');
    $words  = vocabTokens(rtrim($term, '*'));
    if ($words === []) {
        return null;
    }
    $count = count($words);
    $last  = $count - 1;
    $total = count($tokens);
    for ($i = 0; $i <= $total - $count; $i++) {
        $ok = true;
        foreach ($words as $j => $word) {
            $token = $tokens[$i + $j] ?? '';
            $hit = ($isStem && $j === $last) ? str_starts_with($token, $word) : $token === $word;
            if (!$hit) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            return [$i, $count];
        }
    }
    return null;
}

/** Does an already tokenized name satisfy one term of the vocabulary? */
function vocabMatchesTerm(array $tokens, string $term): bool {
    return vocabTermMatchScore($tokens, $term) !== null;
}

/** Does the token list satisfy ANY of these terms? */
function vocabMatchesTermsTokens(array $tokens, array $terms): bool {
    foreach ($terms as $term) {
        if (vocabMatchesTerm($tokens, (string)$term)) {
            return true;
        }
    }
    return false;
}

/** Does the NAME satisfy any of these terms? */
function vocabNameHasAnyTerm(string $name, array $terms): bool {
    return vocabMatchesTermsTokens(vocabTokens($name), $terms);
}

/**
 * Best (cat, pos, len) among the terms of one rule, or null when nothing hits.
 *
 * @return array{cat:string,pos:int,len:int}|null
 */
function vocabBestTermInRule(array $tokens, array $rule): ?array {
    $cat = (string)($rule['cat'] ?? '');
    if ($cat === '') {
        return null;
    }
    $best = null;
    foreach ((array)($rule['terms'] ?? []) as $term) {
        $score = vocabTermMatchScore($tokens, (string)$term);
        if ($score === null) {
            continue;
        }
        [$pos, $len] = $score;
        if ($best === null
            || $len > $best['len']
            || ($len === $best['len'] && $pos < $best['pos'])) {
            $best = ['cat' => $cat, 'pos' => $pos, 'len' => $len];
        }
    }
    return $best;
}

/**
 * Local category of a product title.
 *
 * Language-neutral ranking (no product word, no Italian rule):
 *   1. among category-term hits: longer phrase wins, then the earliest word in
 *      the title (the genre leads the name — "Biscotti Zuppalatte" is snack, not
 *      a drink just because a later token also sits in bevande),
 *   2. brand → category only when the title itself named no genre
 *      ("Baiocchi" alone → snack; "Passata La Molisana" → conserve).
 */
function vocabCategoryOfName(string $name, string $brand = ''): string {
    $vocab  = evershelfVocab();
    $tokens = vocabTokens(trim($name . ' ' . $brand));
    if ($tokens === []) {
        return 'altro';
    }
    $best = null;
    foreach ((array)($vocab['categories'] ?? []) as $rule) {
        $hit = vocabBestTermInRule($tokens, (array)$rule);
        if ($hit === null) {
            continue;
        }
        if ($best === null
            || $hit['len'] > $best['len']
            || ($hit['len'] === $best['len'] && $hit['pos'] < $best['pos'])) {
            $best = $hit;
        }
    }
    if ($best !== null) {
        return $best['cat'];
    }
    foreach ((array)($vocab['brands'] ?? []) as $rule) {
        if (vocabMatchesTermsTokens($tokens, (array)($rule['terms'] ?? []))) {
            return (string)($rule['cat'] ?? 'altro');
        }
    }
    return 'altro';
}

/**
 * Open Food Facts slug → local category map (data/off_categories.json).
 * Language-neutral: OFF tags are English. A null entry means catch-all.
 *
 * @return array<string, string|null>
 */
function evershelfOffCategoryMap(): array {
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $path = dirname(__DIR__, 2) . '/data/off_categories.json';
    $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    $by   = is_array($data['by_slug'] ?? null) ? $data['by_slug'] : [];
    $out  = [];
    foreach ($by as $slug => $cat) {
        if (!is_string($slug) || $slug === '') {
            continue;
        }
        $key = strtolower(trim($slug));
        if ($cat === null || $cat === '') {
            $out[$key] = null;
            continue;
        }
        if (is_string($cat)) {
            $out[$key] = strtolower(trim($cat));
        }
    }
    $map = $out;
    return $map;
}

/**
 * Map an OFF (or OFF-like) slug to a local category.
 * Returns the local slug, or null when the tag is a catch-all / unknown
 * (caller must guess from the product title via vocabCategoryOfName).
 */
function vocabMapOffSlug(string $slug): ?string {
    $slug = strtolower(trim($slug));
    if ($slug === '') {
        return null;
    }
    // Strip a leading "en:" / "it:" / … if the caller forgot.
    if (preg_match('/^[a-z]{2}:(.+)$/', $slug, $m)) {
        $slug = $m[1];
    }
    $map = evershelfOffCategoryMap();
    if (!array_key_exists($slug, $map)) {
        return null;
    }
    $cat = $map[$slug];
    return ($cat !== null && $cat !== '') ? $cat : null;
}

/** Does the title carry a pack size ("500 g", "1,5 l")? Format, not vocabulary. */
function vocabHasPackSize(string $name): bool {
    $units  = (array)(evershelfVocab()['pack_size_units'] ?? []);
    $tokens = vocabTokens($name);
    $count  = count($tokens);
    for ($i = 0; $i < $count - 1; $i++) {
        $number = str_replace(',', '.', $tokens[$i]);
        if (is_numeric($number) && in_array($tokens[$i + 1], $units, true)) {
            return true;
        }
    }
    return false;
}

/** Fresh produce this household counts by piece (and not a preparation of it). */
function vocabIsPieceProduce(string $name): bool {
    $vocab = evershelfVocab();
    if (vocabNameHasAnyTerm($name, (array)($vocab['produce_preparations'] ?? [])) || vocabHasPackSize($name)) {
        return false;
    }
    return vocabNameHasAnyTerm($name, (array)($vocab['piece_produce'] ?? []));
}

/** A preparation of a product: never the fresh article of the same word. */
function vocabLooksProcessed(string $name): bool {
    return vocabNameHasAnyTerm($name, (array)(evershelfVocab()['processed'] ?? []));
}

/**
 * "Insalata di riso" is a prepared dish, not leafy produce.
 *
 * The NAME must say it: a brand alone is not a dish. The brand list once promoted every
 * product of Ponti/Rio Mare/Star/Findus/Orogel to «Insalate di riso» — sughi, aceto,
 * camomilla, tonno — so `computeShoppingName()` filed them under a family no shelf could
 * ever compare them with (and saving one of those articles rewrote its generic to the
 * salad). Brand is no longer consulted here; the phrases/requires in the language data
 * already describe the dish.
 */
function vocabIsPreparedSalad(string $name, string $brand = ''): bool {
    $rules  = (array)(evershelfVocab()['prepared_salad'] ?? []);
    $tokens = vocabTokens($name);
    foreach ((array)($rules['phrases'] ?? []) as $phrase) {
        if (vocabMatchesTerm($tokens, implode(' ', (array)$phrase))) {
            return true;
        }
    }
    foreach ((array)($rules['requires'] ?? []) as $pair) {
        $all = true;
        foreach ((array)$pair as $word) {
            if (!vocabMatchesTerm($tokens, (string)$word)) {
                $all = false;
                break;
            }
        }
        if ($all) {
            return true;
        }
    }
    return false;
}

/**
 * Number forms of a word: the curated table first ("Pomodoro"/"Pomodori"), nothing else.
 * An unknown word has no plural to invent.
 *
 * @return array{singular:string,plural:string,gender:string}|null
 */
function vocabNumberForms(string $word): ?array {
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach ((array)(evershelfVocab()['number_forms'] ?? []) as $canonical => $forms) {
            if (!is_array($forms) || count($forms) < 2) {
                continue;
            }
            foreach ([$canonical, $forms[0], $forms[1]] as $key) {
                $fold = vocabFold((string)$key);
                if ($fold !== '' && !isset($index[$fold])) {
                    $index[$fold] = ['singular' => (string)$forms[0], 'plural' => (string)$forms[1],
                                     'gender' => (string)($forms[2] ?? '')];
                }
            }
        }
    }
    return $index[vocabFold($word)] ?? null;
}

/** Dictionary form of a word (the singular when the table knows it), else the word. */
function vocabLemma(string $word): string {
    $forms = vocabNumberForms($word);
    return $forms !== null ? vocabFold($forms['singular']) : vocabFold($word);
}

/** Index of the curated agreement forms (one group per adjective), data-driven. */
function vocabAgreementIndex(): array {
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach ((array)(evershelfVocab()['agreement_forms'] ?? []) as $group => $forms) {
            foreach ((array)$forms as $form) {
                $fold = vocabFold((string)$form);
                if ($fold !== '') {
                    $index[$fold] = $group;
                }
            }
        }
    }
    return $index;
}

/**
 * The same word at another number ("Pomodoro" ↔ "Pomodori"): the curated table first,
 * then the agreement groups ("medie" ↔ "medio"), then the per-language suffix pairs of
 * the JSON — compared with mb_substr, never a regex.
 */
function vocabSameLemmaWord(string $a, string $b): bool {
    $fa = vocabFold($a);
    $fb = vocabFold($b);
    if ($fa === '' || $fb === '' || $fa === $fb) {
        return $fa === $fb && $fa !== '';
    }
    $formsA = vocabNumberForms($fa);
    $formsB = vocabNumberForms($fb);
    if ($formsA !== null && $formsB !== null && $formsA['singular'] === $formsB['singular']) {
        return true;
    }
    $agreements = vocabAgreementIndex();
    if (isset($agreements[$fa], $agreements[$fb]) && $agreements[$fa] === $agreements[$fb]) {
        return true;
    }
    $len = min(mb_strlen($fa, 'UTF-8'), mb_strlen($fb, 'UTF-8'));
    if ($len < 3) {
        return false;
    }
    $endsWith = static function (string $word, string $suffix): bool {
        if ($suffix === '') {
            return true;
        }
        $sl = mb_strlen($suffix, 'UTF-8');
        return mb_strlen($word, 'UTF-8') >= $sl
            && mb_substr($word, -$sl, null, 'UTF-8') === $suffix;
    };
    $dropSuffix = static function (string $word, string $suffix): string {
        if ($suffix === '') {
            return $word;
        }
        return mb_substr($word, 0, mb_strlen($word, 'UTF-8') - mb_strlen($suffix, 'UTF-8'), 'UTF-8');
    };
    foreach ((array)(evershelfVocab()['plural_pairs'] ?? []) as $pair) {
        $suffixA = (string)($pair[0] ?? '');
        $suffixB = (string)($pair[1] ?? '');
        if ($suffixA === '' && $suffixB === '') {
            continue;
        }
        // Stem-replacing pairs (e.g. a/e, o/i, ies/y) stay >= 4 chars; additive pairs
        // (e.g. s/'', es/'') allow 3-letter words like egg/eggs, pea/peas, nut/nuts.
        if ($suffixA !== '' && $suffixB !== '' && $len < 4) {
            continue;
        }
        if ($endsWith($fa, $suffixA) && $endsWith($fb, $suffixB)
            && $dropSuffix($fa, $suffixA) === $dropSuffix($fb, $suffixB)) {
            return true;
        }
        if ($endsWith($fa, $suffixB) && $endsWith($fb, $suffixA)
            && $dropSuffix($fa, $suffixB) === $dropSuffix($fb, $suffixA)) {
            return true;
        }
    }
    return false;
}

/**
 * Two TITLES at another number, word by word: "Uova Medie" ↔ "Uovo Medio" (only the
 * words the table/pairs know may move; a variety or a brand never does).
 */
function vocabSameLemma(string $a, string $b): bool {
    $ta = vocabTokens($a);
    $tb = vocabTokens($b);
    if ($ta === [] || count($ta) !== count($tb)) {
        return false;
    }
    foreach ($ta as $i => $word) {
        if (!vocabSameLemmaWord($word, $tb[$i])) {
            return false;
        }
    }
    return true;
}

/**
 * How the current language names a food, for matching a recipe ingredient to a pantry product
 * (`recipeScorePantryMatch()`). Data: `recipe_match` in api/vocab/<lang>.json, documented there.
 * Word lists are folded sets; a language without the block gets the neutral answer (no word-order
 * rule, nothing optional), which is the matcher's behaviour before these rules existed.
 *
 * @return array{head:string,breaks:array<string,true>,strict:bool,elision:bool,
 *               prep:array<string,true>,form:array<string,true>,prepHeads:array<string,true>}
 */
function vocabRecipeMatchRules(): array {
    static $rules = [];
    $lang = strtolower(trim((string)env('APP_LANG', 'it'))) ?: 'it';
    if (!isset($rules[$lang])) {
        $data = (array)(evershelfVocab()['recipe_match'] ?? []);
        $set = static function (string $key) use ($data): array {
            $out = [];
            foreach ((array)($data[$key] ?? []) as $word) {
                $fold = vocabFold((string)$word);
                if ($fold !== '') {
                    $out[$fold] = true;
                }
            }
            return $out;
        };
        $head = (string)($data['noun_head'] ?? '');
        $rules[$lang] = [
            'head'      => in_array($head, ['first', 'last'], true) ? $head : '',
            'breaks'    => $set('head_breaks'),
            'strict'    => !empty($data['modifiers_distinguish']),
            'elision'   => !empty($data['elision']),
            'prep'      => $set('prep_words'),
            'form'      => $set('form_words'),
            'prepHeads' => $set('preparation_heads'),
        ];
    }
    return $rules[$lang];
}

/**
 * The tokens without the words of `$set` (folded), or the tokens unchanged when nothing else
 * would be left: a name made only of such words is still a name.
 *
 * @param list<string> $tokens
 * @param array<string,true> $set
 * @return list<string>
 */
function vocabTokensWithout(array $tokens, array $set): array {
    if ($set === []) {
        return $tokens;
    }
    $kept = array_values(array_filter($tokens, static fn(string $t): bool => !isset($set[vocabFold($t)])));
    return $kept !== [] ? $kept : $tokens;
}

/**
 * The food word of a name by the language's word order (`noun_head`: the last word, or the
 * first). The part before a comma is the name, a `head_breaks` word ends it, and preparation
 * words — plus form words when `$skipForm` — are never the food. '' when the language has no
 * rule.
 *
 * `$tokenize` is the caller's tokenizer, so the head is one of the tokens it compares.
 *
 * @param callable(string):list<string> $tokenize
 */
function vocabNounHead(string $name, callable $tokenize, bool $skipForm = true): string {
    $rules = vocabRecipeMatchRules();
    if ($rules['head'] === '') {
        return '';
    }
    $n = mb_strtolower(trim(preg_replace('/\([^)]*\)/u', ' ', $name) ?? $name), 'UTF-8');
    $comma = mb_strpos($n, ',');
    $segment = $comma !== false && $tokenize(mb_substr($n, 0, $comma)) !== [] ? mb_substr($n, 0, $comma) : $n;
    $words = preg_split('/\s+/u', trim($segment), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($words as $i => $word) {
        if ($i > 0 && isset($rules['breaks'][vocabFold($word)])) {
            $segment = implode(' ', array_slice($words, 0, $i));
            break;
        }
    }
    $tokens = $tokenize($segment) ?: $tokenize($n);
    $skip = $skipForm ? $rules['prep'] + $rules['form'] : $rules['prep'];
    $candidates = vocabTokensWithout($tokens, $skip);
    if ($candidates === []) {
        return '';
    }
    return $rules['head'] === 'last' ? (string)end($candidates) : (string)$candidates[0];
}
