<?php
/**
 * EverShelf — Ultra-lightweight authenticated Mealie thumbnail proxy.
 *
 * Avoids booting the 1.2 MB api/index.php + evershelf.db on every thumbnail
 * request (~10 ms vs ~400 ms on NAS hardware). Validates X-API-Token via
 * lib/security.php, serves disk-cached WebP directly with ETag/304, and only
 * loads Mealie HTTP helpers on a cold cache miss.
 */

require_once __DIR__ . '/lib/env.php';
require_once __DIR__ . '/lib/security.php';

evershelfRequireApiAuth('mealie_image', (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$mealieId = trim((string)($_GET['id'] ?? ''));
if ($mealieId === '' || !preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $mealieId)) {
    http_response_code(400);
    exit;
}

$size = ((string)($_GET['size'] ?? 'tiny')) === 'full' ? 'full' : 'tiny';
$version = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['v'] ?? ''));

$root = dirname(__DIR__);
$cacheDir = $root . '/data/mealie_thumbs';
$cacheFile = $cacheDir . '/' . $mealieId . '_' . $size . ($version !== '' ? '_' . $version : '') . '.webp';

if (!is_file($cacheFile) || filesize($cacheFile) === 0) {
    if (!defined('EVERSHELF_ROOT')) {
        define('EVERSHELF_ROOT', $root);
    }
    require_once __DIR__ . '/lib/mealie.php';
    require_once __DIR__ . '/lib/recipe_catalog.php';
    $fetched = recipeCatalogFetchAndCacheImage($mealieId, $size, $version);
    if ($fetched === null || !is_file($fetched)) {
        http_response_code(404);
        exit;
    }
    $cacheFile = $fetched;
}

$etag = '"' . md5($cacheFile . ':' . filemtime($cacheFile) . ':' . filesize($cacheFile)) . '"';
header('Content-Type: image/webp');
header('Cache-Control: private, max-age=604800, immutable');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');

if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Length: ' . filesize($cacheFile));
readfile($cacheFile);
exit;
