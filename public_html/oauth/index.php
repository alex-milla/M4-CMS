<?php
// Servidor de autorización OAuth 2.0 de M4 CMS.
// Rutas (ver .htaccess): /oauth/authorize, /oauth/token y /oauth/revoke.
//
// - authorize: requiere sesión de admin y muestra consentimiento (CSRF).
// - token y revoke: sin sesión ni cookies; autenticación del cliente.
// Todos los códigos y tokens se guardan hasheados (db/oauth.php).

include_once __DIR__ . '/../config.php';
include_once __DIR__ . '/../db/functions.php';

$route  = trim((string)($_GET['path'] ?? ''), '/');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function m4_oauth_http_json($status, $data, array $headers = []) {
    http_response_code((int)$status);
    header('Content-Type: application/json; charset=utf-8');
    foreach ($headers as $h) header($h);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function m4_oauth_http_error($status, $error, $description = '', array $headers = []) {
    $data = ['error' => $error];
    if ($description !== '') $data['error_description'] = $description;
    m4_oauth_http_json($status, $data, $headers);
}

// client_id desde Basic (una sola de las dos formas) o desde el cuerpo.
function m4_oauth_http_client() {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Basic\s+(\S+)$/i', $auth, $m)) {
        $decoded = base64_decode($m[1], true);
        if ($decoded === false || strpos($decoded, ':') === false) return false;
        list($id, $secret) = explode(':', $decoded, 2);
        $id = rawurldecode($id);
        $secret = rawurldecode($secret);
    } elseif (isset($_POST['client_id'])) {
        $id = (string)$_POST['client_id'];
        $secret = (string)($_POST['client_secret'] ?? '');
    } else {
        return null;
    }
    if ($id === '') return null;
    return m4_oauth_client_verify($id, $secret) ? $id : false;
}

// ===== /oauth/token =====
if ($route === 'token') {
    if ($method !== 'POST') m4_oauth_http_error(405, 'invalid_request', 'POST required');

    $client = m4_oauth_http_client();
    if ($client === false) {
        m4_oauth_http_error(401, 'invalid_client', '', ['WWW-Authenticate: Basic realm="oauth"']);
    }
    if ($client === null) m4_oauth_http_error(400, 'invalid_request', 'missing client_id');

    $grant = (string)($_POST['grant_type'] ?? '');
    if ($grant === 'authorization_code') {
        $res = m4_oauth_exchange_code(
            (string)($_POST['code'] ?? ''),
            $client,
            (string)($_POST['redirect_uri'] ?? ''),
            (string)($_POST['code_verifier'] ?? '')
        );
    } elseif ($grant === 'refresh_token') {
        $res = m4_oauth_refresh_tokens((string)($_POST['refresh_token'] ?? ''), $client);
    } else {
        m4_oauth_http_error(400, 'unsupported_grant_type');
    }

    if (isset($res['error'])) {
        m4_oauth_http_error($res['error'] === 'server_error' ? 500 : 400, $res['error']);
    }
    $res['token_type'] = 'Bearer';
    m4_oauth_http_json(200, $res);
}

// ===== /oauth/revoke =====
if ($route === 'revoke') {
    if ($method !== 'POST') m4_oauth_http_error(405, 'invalid_request', 'POST required');
    $client = m4_oauth_http_client();
    if ($client === false) {
        m4_oauth_http_error(401, 'invalid_client', '', ['WWW-Authenticate: Basic realm="oauth"']);
    }
    if ($client !== null) {
        m4_oauth_revoke_token((string)($_POST['token'] ?? ''), $client);
    }
    m4_oauth_http_json(200, (object)[]);
}

// ===== /oauth/authorize =====
if ($route === 'authorize') {
    include_once __DIR__ . '/../helpers/auth.php';
    m4_session_start();
    include_once __DIR__ . '/../helpers/i18n.php';
    include_once __DIR__ . '/../helpers/theme.php';
    include_once __DIR__ . '/../helpers/icons.php';
    include_once __DIR__ . '/../helpers/csrf.php';

    $theme = function_exists('initTheme') ? initTheme() : 'finsec';
    $lang = $_SESSION['lang'] ?? 'es';
    $params = array_merge($_GET, $_POST);

    $clientId       = (string)($params['client_id'] ?? '');
    $redirectUri    = (string)($params['redirect_uri'] ?? '');
    $responseType   = (string)($params['response_type'] ?? '');
    $scopeParam     = trim((string)($params['scope'] ?? ''));
    $state          = (string)($params['state'] ?? '');
    $challenge      = (string)($params['code_challenge'] ?? '');
    $challengeMethod = (string)($params['code_challenge_method'] ?? '');

    $client = m4_oauth_client_by_id($clientId);
    $clientUris = $client ? (json_decode((string)$client['redirect_uris'], true) ?: []) : [];
    $redirectValid = $client && in_array($redirectUri, $clientUris, true);

    function m4_oauth_http_redirect_error($uri, $error, $state, $description = '') {
        $q = ['error' => $error];
        if ($state !== '') $q['state'] = $state;
        if ($description !== '') $q['error_description'] = $description;
        $sep = strpos($uri, '?') === false ? '?' : '&';
        header('Location: ' . $uri . $sep . http_build_query($q));
        exit;
    }

    function m4_oauth_http_page($title, $innerHtml, $theme) {
        $titleText = htmlspecialchars($title);
        $bodyClass = function_exists('themeClass') ? themeClass($theme) : 'theme-' . $theme;
        echo '<!DOCTYPE html><html lang="es" data-theme="' . htmlspecialchars($theme) . '"><head>'
            . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . $titleText . '</title>'
            . '<link rel="stylesheet" href="../assets/finsec.css">'
            . '</head><body class="' . htmlspecialchars($bodyClass) . '">'
            . '<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;">'
            . '<div style="width:100%;max-width:460px;">' . $innerHtml . '</div></div></body></html>';
        exit;
    }

    function m4_oauth_card($innerHtml) {
        return '<div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-lg);padding:24px;box-shadow:var(--shadow-sm);">' . $innerHtml . '</div>';
    }

    // Cliente o redirect_uri inválidos: nunca se redirige a una URI no registrada.
    if (!$client) {
        m4_oauth_http_page('OAuth', m4_oauth_card(
            '<h1 style="font-size:1.25rem;margin-bottom:8px;">Cliente desconocido</h1>'
            . '<p style="font-size:0.9rem;color:var(--text-2);">El <code>client_id</code> no existe.</p>'
        ), $theme);
    }
    if (!$redirectValid) {
        m4_oauth_http_page('OAuth', m4_oauth_card(
            '<h1 style="font-size:1.25rem;margin-bottom:8px;">redirect_uri no válida</h1>'
            . '<p style="font-size:0.9rem;color:var(--text-2);">La URI de retorno no está registrada para este cliente.</p>'
        ), $theme);
    }

    if ($responseType !== 'code') {
        m4_oauth_http_redirect_error($redirectUri, 'unsupported_response_type', $state);
    }

    $allowedScopes = array_values(array_filter(explode(' ', (string)$client['scopes'])));
    $requested = $scopeParam === '' ? $allowedScopes : array_values(array_filter(preg_split('/\s+/', $scopeParam)));
    foreach ($requested as $sc) {
        if (!in_array($sc, m4_oauth_scopes(), true) || !in_array($sc, $allowedScopes, true)) {
            m4_oauth_http_redirect_error($redirectUri, 'invalid_scope', $state, $sc);
        }
    }
    if ($challenge === '' || $challengeMethod !== 'S256' || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $challenge)) {
        m4_oauth_http_redirect_error($redirectUri, 'invalid_request', $state, 'PKCE S256 required');
    }

    // Sin sesión de admin: se manda al login y se vuelve aquí después.
    if (!function_exists('isAdminLoggedIn') || !isAdminLoggedIn()) {
        $keep = array_intersect_key($params, array_flip(['client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'code_challenge', 'code_challenge_method']));
        $next = (strtok((string)($_SERVER['REQUEST_URI'] ?? '/oauth/authorize'), '?') ?: '/oauth/authorize') . '?' . http_build_query($keep);
        header('Location: ../' . adminUrl('login.php') . '?next=' . rawurlencode($next));
        exit;
    }

    $scopeList = implode(' ', $requested);
    $scopeLabels = [
        'posts:read' => t('oauth_scope_posts_read')[0],
        'posts:create' => t('oauth_scope_posts_create')[0],
        'posts:publish' => t('oauth_scope_posts_publish')[0],
        'posts:update' => t('oauth_scope_posts_update')[0],
    ];

    if ($method === 'POST') {
        if (!csrfValidate()) {
            http_response_code(403);
            exit('Invalid CSRF token');
        }
        if (($_POST['consent'] ?? '') !== 'approve') {
            m4_oauth_http_redirect_error($redirectUri, 'access_denied', $state);
        }
        $user = (string)($_SESSION['admin_user'] ?? 'admin');
        $code = m4_oauth_authorization_create($clientId, $user, $scopeList, $challenge, $redirectUri);
        if ($code === null) {
            m4_oauth_http_redirect_error($redirectUri, 'server_error', $state);
        }
        $q = ['code' => $code];
        if ($state !== '') $q['state'] = $state;
        $sep = strpos($redirectUri, '?') === false ? '?' : '&';
        header('Location: ' . $redirectUri . $sep . http_build_query($q));
        exit;
    }

    // GET: pantalla de consentimiento.
    $scopeHtml = '';
    foreach ($requested as $sc) {
        $scopeHtml .= '<li><span class="mono">' . htmlspecialchars($sc) . '</span> — '
            . htmlspecialchars($scopeLabels[$sc] ?? '') . '</li>';
    }
    $hidden = '';
    foreach (['client_id' => $clientId, 'redirect_uri' => $redirectUri, 'response_type' => 'code',
              'scope' => $scopeList, 'state' => $state, 'code_challenge' => $challenge,
              'code_challenge_method' => 'S256'] as $k => $v) {
        $hidden .= '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars($v) . '">';
    }

    $btnStyle = 'display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:10px 16px;border:none;border-radius:var(--radius-md);font-weight:600;cursor:pointer;font-size:0.9rem;';
    $body = m4_oauth_card(
        '<div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;">'
        . '<span style="display:inline-flex;color:var(--brand-500);">' . finsec_icon('shield', 28) . '</span>'
        . '<h1 style="font-size:1.25rem;">' . htmlspecialchars(t('oauth_consent_title')[0]) . '</h1></div>'
        . '<form method="POST" style="display:flex;flex-direction:column;gap:16px;">'
        . csrfField() . $hidden
        . '<p style="font-size:0.9rem;">' . htmlspecialchars(t('oauth_consent_intro')[0]) . '</p>'
        . '<div style="font-size:0.9rem;"><strong>' . htmlspecialchars((string)$client['name']) . '</strong></div>'
        . '<div style="font-size:0.8rem;color:var(--text-3);word-break:break-all;">' . htmlspecialchars($redirectUri) . '</div>'
        . '<div style="font-size:0.85rem;"><strong>' . htmlspecialchars(t('oauth_consent_scopes')[0]) . '</strong>'
        . '<ul style="margin:8px 0 0 18px;">' . $scopeHtml . '</ul></div>'
        . '<div style="display:flex;gap:8px;flex-wrap:wrap;">'
        . '<button type="submit" name="consent" value="approve" style="' . $btnStyle . 'background:var(--brand-500);color:#ffffff;">' . htmlspecialchars(t('oauth_consent_approve')[0]) . '</button>'
        . '<button type="submit" name="consent" value="deny" style="' . $btnStyle . 'background:var(--muted);color:var(--text-1);">' . htmlspecialchars(t('oauth_consent_deny')[0]) . '</button>'
        . '</div></form>'
    );
    m4_oauth_http_page(t('oauth_consent_title')[0], $body, $theme);
}

m4_oauth_http_error(404, 'not_found');
