<?php
/**
 * EverShelf — HTTP entry point for Public REST API v1 (`/api/v1/*`, Issue #106).
 *
 * Authenticates via `Authorization: Bearer <API_KEY>` (dedicated `API_KEY` env var)
 * and delegates to `restV1Dispatch()` in `api/lib/rest_v1.php`.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../lib/env.php';
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../lib/rest_v1.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$acceptLang = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
$defaultLang = (string)env('APP_LANG', 'en');
$lang = restV1ResolveLang($_GET, $acceptLang, $defaultLang);

$authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if ($authHeader === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        if (strcasecmp((string)$k, 'Authorization') === 0) {
            $authHeader = (string)$v;
            break;
        }
    }
}

$auth = restV1CheckAuth((string)env('API_KEY', ''), $authHeader, $lang);
if (!$auth['ok']) {
    http_response_code($auth['status']);
    if ($auth['status'] === 401) {
        header('WWW-Authenticate: Bearer realm="EverShelf API v1"');
    }
    echo json_encode($auth['body'], JSON_UNESCAPED_UNICODE);
    exit;
}

$path = (string)($_GET['v1_path'] ?? '');
$rawBody = in_array(strtoupper($method), ['POST', 'PATCH', 'PUT'], true)
    ? (string)file_get_contents('php://input')
    : '';
$body = [];
if ($rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded)) {
        $err = restV1Error(400, 'invalid_payload', $lang);
        http_response_code($err['status']);
        echo json_encode($err['body'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $body = $decoded;
}

$db = getDatabase();
$result = restV1Dispatch($db, $method, $path, $_GET, $body, $lang);
http_response_code($result['status']);
echo json_encode($result['body'], JSON_UNESCAPED_UNICODE);
