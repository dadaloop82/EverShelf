<?php
/**
 * EverShelf — server-side language packs (dedicated JSON data).
 *
 * Every prompt, label, tip and fact that the server sends to a model or prints back to the
 * household lives in `api/prompts/<lang>.json`, one file per shipped locale (it, en, de, fr,
 * es, zh). This loader is the ONE reader: it resolves the effective language through
 * `evershelfEffectiveLang()` and falls back to English when a locale file or a key is missing.
 *
 * The code itself stays language-neutral: no Italian sentence, no single-language fallback and
 * no product word belongs in PHP/JS. Adding a language = adding a JSON file; changing a
 * sentence = editing the per-locale JSON files and regenerating nothing.
 */

/** The whole prompt pack for one language (cached per request). */
function evershelfPromptPack(?string $lang = null): array
{
    static $cache = [];
    $lang = function_exists('evershelfEffectiveLang')
        ? evershelfEffectiveLang($lang)
        : productKindNormalizeLang($lang ?? env('APP_LANG', 'en'));
    if (!isset($cache[$lang])) {
        $dir = dirname(__DIR__) . '/prompts/';
        $file = $dir . $lang . '.json';
        if (!is_file($file)) {
            $file = $dir . 'en.json';
        }
        $raw = is_file($file) ? (string)file_get_contents($file) : '';
        $data = $raw !== '' ? json_decode($raw, true) : null;
        $cache[$lang] = is_array($data) ? $data : [];
    }
    return $cache[$lang];
}

/** Read a dotted path from the prompt pack, with an optional default. */
function evershelfPromptGet(?string $lang, string $path, $default = null)
{
    $node = evershelfPromptPack($lang);
    foreach (explode('.', $path) as $part) {
        if (!is_array($node) || !array_key_exists($part, $node)) {
            return $default;
        }
        $node = $node[$part];
    }
    return $node;
}

/**
 * Read one prompt string and replace `{placeholder}` values.
 *
 * Single-brace placeholders are used for ordinary prompt variables; double-brace
 * placeholders (`{{name}}`) are used by the larger templates with `evershelfPromptFill()`.
 */
function evershelfPromptText(?string $lang, string $path, array $vars = [], string $default = ''): string
{
    $text = evershelfPromptGet($lang, $path, $default);
    if (!is_string($text) || $text === '') {
        $text = $default;
    }
    foreach ($vars as $name => $value) {
        $text = str_replace('{' . $name . '}', (string)$value, $text);
    }
    return $text;
}

/** Replace `{{placeholder}}` values in a template loaded from the prompt pack. */
function evershelfPromptFill(string $template, array $vars): string
{
    foreach ($vars as $name => $value) {
        $template = str_replace('{{' . $name . '}}', (string)$value, $template);
    }
    return $template;
}
