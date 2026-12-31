<?php
/**
 * check-php-extension-usage.php — guard the PHP surface the standalone payload can use.
 *
 *   php scripts/check-php-extension-usage.php
 *
 * The payload runs on a PHP built for Android with a deliberately small extension set
 * (todo/STANDALONE-APP-PLAN.md, D7):
 *
 *   kept     pdo_sqlite, sqlite3, curl, openssl, mbstring, gd, iconv, fileinfo, zlib,
 *            plus the builtins json, ctype, filter, session, pcre
 *   dropped  zip (zero uses), intl (only \Normalizer, guarded), opcache (pointless in a
 *            CLI server), xml/libxml (only the guarded medicines import, F36), and the gd
 *            image formats that need an explicit --with-* flag (webp, avif)
 *
 * A call into a dropped extension is not a syntax error: it is a fatal "Call to undefined
 * function" on a device, in a log the household cannot read. So this reads the *tokens*
 * (comments and strings do not count) of every PHP file that ships in the payload, and
 * accepts a hit only when the same file guards it with function_exists / class_exists /
 * extension_loaded.
 *
 * The same rule covers the shell-out functions (shell_exec, proc_open, popen, passthru,
 * system): a hardened build may put them in `disable_functions`, and calling one that does
 * not exist is the same fatal error. tesseractReadExpiry() shells out to the Tesseract
 * binary; on the phone the binary is absent, so the probe must be allowed to fail.
 *
 * Exit 0 = every hit guarded (or none). Exit 1 = at least one unguarded call.
 */

$root = dirname(__DIR__);
chdir($root);

/** symbol (lowercase) => ['group', 'symbol', 'guards' (regex with %s = symbol)] */
$symbols = [];
$addGroup = static function (string $name, array $entries, array $guards) use (&$symbols): void {
    foreach ($entries as $symbol => $kind) {
        unset($kind);
        $symbols[strtolower($symbol)] = ['group' => $name, 'symbol' => $symbol, 'guards' => $guards];
    }
};
$callableGuard = ['/function_exists\s*\(\s*[\'"]\\\\?%s[\'"]/i'];
$classGuard    = ['/class_exists\s*\(\s*[\'"]\\\\?%s[\'"]/i'];
$intlExtGuard  = ['/extension_loaded\s*\(\s*[\'"]intl[\'"]/i'];

$addGroup('zip', ['ZipArchive' => 'class'],
    array_merge($classGuard, ['/extension_loaded\s*\(\s*[\'"]zip[\'"]/i']));
$addGroup('zip', array_fill_keys([
    'zip_open', 'zip_close', 'zip_read', 'zip_entry_open', 'zip_entry_read',
    'zip_entry_name', 'zip_entry_filesize', 'zip_entry_compressedsize',
], 'function'), array_merge($callableGuard, ['/extension_loaded\s*\(\s*[\'"]zip[\'"]/i']));

$addGroup('intl', array_fill_keys([
    'Normalizer', 'Collator', 'NumberFormatter', 'IntlDateFormatter', 'MessageFormatter',
    'IntlException', 'ResourceBundle', 'Transliterator', 'IntlCalendar', 'IntlTimeZone',
    'Spoofchecker', 'IntlChar', 'IntlBreakIterator', 'IntlRuleBasedBreakIterator',
    'IntlPartsIterator', 'IntlIterator', 'UConverter', 'Locale',
], 'class'), array_merge($classGuard, $intlExtGuard));
$addGroup('intl', array_fill_keys([
    'normalizer_normalize', 'normalizer_is_normalized', 'numfmt_create', 'numfmt_format',
    'numfmt_parse', 'collator_create', 'collator_compare', 'collator_sort',
    'transliterator_transliterate', 'grapheme_strlen', 'grapheme_substr', 'grapheme_strpos',
    'idn_to_ascii', 'idn_to_utf8', 'intl_get_error_code', 'intl_error_name',
    'locale_get_default', 'locale_set_default', 'msgfmt_create', 'datefmt_create',
    'intlcal_create_instance', 'intltz_create_time_zone',
], 'function'), array_merge($callableGuard, $intlExtGuard));

$addGroup('opcache', array_fill_keys([
    'opcache_reset', 'opcache_get_status', 'opcache_get_configuration',
    'opcache_invalidate', 'opcache_is_script_cached', 'opcache_compile_file',
], 'function'), array_merge($callableGuard, ['/extension_loaded\s*\(\s*[\'"]Zend OPcache[\'"]/i']));

$addGroup('gd-format', array_fill_keys([
    'imagewebp', 'imagecreatefromwebp', 'imageavif', 'imagecreatefromavif',
], 'function'), $callableGuard);

// XML / libxml: not built into the Android runtime either (D7 amended 2026-12-31, F36).
// The only user is the medicines import, which opens XMLReader when the extension is
// there and falls back to a regex reader when it is not (api/lib/medicines.php:1053).
// XMLReader, SimpleXML and DOM all come from libxml, so one guard covers the family.
$xmlGuards = array_merge($callableGuard, $classGuard, [
    '/extension_loaded\s*\(\s*[\'"]xml[\'"]/i',
    '/extension_loaded\s*\(\s*[\'"]libxml[\'"]/i',
    '/class_exists\s*\(\s*[\'"]XMLReader[\'"]/i',
]);
$addGroup('xml', array_fill_keys([
    'XMLReader', 'XMLWriter', 'XMLParser', 'SimpleXMLElement', 'DOMDocument', 'DOMElement',
    'DOMXPath', 'DOMNodeList', 'XSLTProcessor',
], 'class'), $xmlGuards);
$addGroup('xml', array_fill_keys([
    'simplexml_load_string', 'simplexml_load_file', 'simplexml_import_dom', 'dom_import_simplexml',
    'xml_parser_create', 'xml_parser_create_ns', 'xml_parse', 'xml_set_element_handler',
    'libxml_use_internal_errors', 'libxml_get_errors', 'libxml_clear_errors',
], 'function'), $xmlGuards);

$addGroup('shell', array_fill_keys([
    'shell_exec', 'proc_open', 'popen', 'passthru', 'system',
], 'function'), $callableGuard);

// ── the files: exactly those that ship in the payload (tracked, api/ + standalone/) ──
$files = [];
$tracked = [];
exec('git ls-files -z -- api standalone 2>/dev/null', $tracked, $rc);
$tracked = explode("\0", implode("\n", $tracked));
if ($rc === 0 && $tracked !== ['']) {
    foreach ($tracked as $path) {
        if (str_ends_with($path, '.php') && is_file($root . '/' . $path)) {
            $files[] = $path;
        }
    }
} else { // no git: fall back to a directory walk
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/api'));
    foreach ($it as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
        }
    }
    if (is_file($root . '/standalone/router.php')) {
        $files[] = 'standalone/router.php';
    }
}
sort($files);
if ($files === []) {
    fwrite(STDERR, "check-php-extension-usage: no PHP file found — am I in the right directory?\n");
    exit(2);
}

// tokens that may precede a *mention* of the name without it being a call into it
$skipAfter = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION,
              T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_NAMESPACE, T_USE];

$hits = [];
$failures = [];
foreach ($files as $path) {
    $source = file_get_contents($root . '/' . $path);
    if ($source === false) {
        continue;
    }
    $tokens = token_get_all($source);
    $previous = null;
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)) {
            $name = $token[1];
            $cut = strrpos($name, '\\');
            $short = strtolower($cut === false ? $name : substr($name, $cut + 1));
            if (isset($symbols[$short]) && !in_array($previous, $skipAfter, true)) {
                $entry = $symbols[$short];
                $guardLine = null;
                foreach ($entry['guards'] as $pattern) {
                    $regex = sprintf($pattern, preg_quote($entry['symbol'], '/'));
                    if (preg_match($regex, $source, $m, PREG_OFFSET_CAPTURE)) {
                        $guardLine = substr_count(substr($source, 0, (int)$m[0][1]), "\n") + 1;
                        break;
                    }
                }
                $hit = sprintf('%s:%d  %s  (%s)', $path, (int)$token[2], $name, $entry['group']);
                if ($guardLine !== null) {
                    $hits[] = sprintf('%s — guarded at line %d', $hit, $guardLine);
                } else {
                    $failures[] = $hit . ' — no function_exists/class_exists/extension_loaded guard';
                }
            }
        }
        $previous = is_array($token) ? $token[0] : null;
    }
}

echo sprintf("php-extension-usage: %d shipped PHP files (api/, standalone/) — dropped: zip, intl, xml, opcache, gd webp/avif, shell-out\n",
    count($files));
foreach ($hits as $line) {
    echo "  note  {$line}\n";
}
if ($failures !== []) {
    foreach ($failures as $line) {
        echo "  FAIL  {$line}\n";
    }
    echo "\n";
    echo sprintf("FAILED: %d call(s) into a dropped extension or a function that may be disabled\n", count($failures));
    exit(1);
}
echo "  ok    no unguarded call into a dropped extension\n";
echo "  ok    no unguarded shell-out (shell_exec, proc_open, popen, passthru, system)\n";
echo "\n";
echo sprintf("PASS — %d files scanned, %d guarded hit(s)\n", count($files), count($hits));
