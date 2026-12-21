<?php
// Router HTTP de la API de publicación remota.
// Autenticación: Bearer + firma HMAC-SHA256 (ver db/api.php).
// Sin sesión, sin cookies, sin CSRF y sin analítica: servidor a servidor.

include_once __DIR__ . '/../config.php';   // DB_PATH y bootstrap del CMS
include_once __DIR__ . '/../db/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function m4_api_json($status, array $data) {
    http_response_code((int)$status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function m4_api_error($status, $code, $fields = null) {
    $data = ['error' => $code];
    if ($fields !== null) $data['fields'] = $fields;
    m4_api_json($status, $data);
}

// Con OAuth, cada endpoint exige su alcance. Las claves de API tienen acceso
// completo al contrato, así que no pasan por esta comprobación.
function m4_api_require_scope(array $principal, $scope) {
    if (($principal['kind'] ?? '') !== 'oauth') return;
    if (in_array($scope, $principal['scope'] ?? [], true)) return;
    header('WWW-Authenticate: Bearer error="insufficient_scope", scope="' . $scope . '"');
    m4_api_error(403, 'insufficient_scope');
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// Ruta firmada: la ruta exacta pedida, sin query string. El routing usa esta
// misma ruta (nunca $_GET['path']) para que la query no pueda alterar el destino.
$requestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (!is_string($requestPath) || $requestPath === '') $requestPath = '/';
$route = '';
if (preg_match('#/api/v1(?:/(.*))?$#', $requestPath, $m)) {
    $route = trim((string)($m[1] ?? ''), '/');
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false) $rawBody = '';

try {
    createTable();

    // Límites de tamaño y de peticiones (antes de autenticar).
    if (strlen($rawBody) > M4_API_MAX_BODY) m4_api_error(413, 'payload_too_large');

    $ip = function_exists('m4_client_ip') ? m4_client_ip() : 'unknown';
    if (!m4_api_rate_hit($ip)) m4_api_error(429, 'rate_limited');
    if (m4_api_auth_fails($ip) >= M4_API_AUTH_FAILS) m4_api_error(429, 'rate_limited');

    // Autenticación obligatoria en todos los endpoints.
    $principal = m4_api_authenticate($method, $requestPath, $rawBody);
    if (($principal['status'] ?? '') === 'not_configured') m4_api_error(503, 'api_not_configured');
    if (($principal['status'] ?? '') !== 'ok') {
        logAdminEvent('api_auth_fail', $method . ' ' . $requestPath);
        header('WWW-Authenticate: Bearer error="invalid_token"');
        m4_api_error(401, 'unauthorized');
    }

    // Cuerpo JSON en los métodos que escriben (el de publicar puede ir vacío).
    $payload = null;
    if ($method === 'POST' || $method === 'PATCH') {
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (strpos($contentType, 'application/json') === false) m4_api_error(415, 'unsupported_media_type');
        if (trim($rawBody) !== '') {
            $payload = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE) m4_api_error(400, 'invalid_json');
        }
    }

    $parts = $route === '' ? [] : array_map('rawurldecode', explode('/', $route));

    // GET /api/v1/ping
    if ($method === 'GET' && $parts === ['ping']) {
        m4_api_require_scope($principal, 'posts:read');
        m4_api_json(200, ['ok' => true, 'api_version' => M4_API_VERSION]);
    }

    // POST /api/v1/posts
    if ($method === 'POST' && $parts === ['posts']) {
        if (!is_array($payload)) m4_api_error(422, 'validation_failed', ['_' => 'must_be_object']);
        list($data, $fields) = m4_api_validate_post($payload, false);
        if (!empty($fields)) m4_api_error(422, 'validation_failed', $fields);
        m4_api_require_scope($principal, ($data['status'] ?? 'draft') === 'published' ? 'posts:publish' : 'posts:create');
        list($status, $body) = m4_api_create_post($data);
        m4_api_json($status, $body);
    }

    // POST /api/v1/posts/{id}/publish
    if ($method === 'POST' && count($parts) === 3 && $parts[0] === 'posts'
        && ctype_digit($parts[1]) && $parts[2] === 'publish') {
        m4_api_require_scope($principal, 'posts:publish');
        list($status, $body) = m4_api_publish_post((int)$parts[1]);
        m4_api_json($status, $body);
    }

    // GET /api/v1/posts/by-external-id/{external_id}
    if ($method === 'GET' && count($parts) === 3 && $parts[0] === 'posts'
        && $parts[1] === 'by-external-id') {
        m4_api_require_scope($principal, 'posts:read');
        list($status, $body) = m4_api_find_by_external_id($parts[2]);
        m4_api_json($status, $body);
    }

    // PATCH /api/v1/posts/{id}
    if ($method === 'PATCH' && count($parts) === 2 && $parts[0] === 'posts' && ctype_digit($parts[1])) {
        if (!is_array($payload)) m4_api_error(422, 'validation_failed', ['_' => 'must_be_object']);
        list($data, $fields) = m4_api_validate_post($payload, true);
        if (!empty($fields)) m4_api_error(422, 'validation_failed', $fields);
        m4_api_require_scope($principal, 'posts:update');
        list($status, $body) = m4_api_update_post((int)$parts[1], $data);
        m4_api_json($status, $body);
    }

    m4_api_error(404, 'not_found');
} catch (\Throwable $e) {
    error_log('M4 API: ' . $e->getMessage());
    m4_api_error(500, 'internal_error');
}
