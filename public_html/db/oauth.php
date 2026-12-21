<?php
// OAuth 2.0 (authorization code + PKCE S256) para la API de publicación.
// Parte del agregador db/functions.php: solo define funciones.
//
// Nada de códigos, tokens ni secretos se guarda en claro: solo sus SHA-256.
// Los access tokens son opacos y se validan contra la base de datos.

if (!defined('M4_OAUTH_ACCESS_TTL'))  define('M4_OAUTH_ACCESS_TTL', 3600);      // 60 min
if (!defined('M4_OAUTH_REFRESH_TTL')) define('M4_OAUTH_REFRESH_TTL', 2592000);  // 30 días
if (!defined('M4_OAUTH_CODE_TTL'))    define('M4_OAUTH_CODE_TTL', 600);        // 10 min

// Alcances soportados (los de la especificación).
function m4_oauth_scopes() {
    return ['posts:read', 'posts:create', 'posts:publish', 'posts:update'];
}

function m4_oauth_b64url($bytes) {
    return rtrim(strtr(base64_encode((string)$bytes), '+/', '-_'), '=');
}

function m4_oauth_random($bytes = 32) {
    return m4_oauth_b64url(random_bytes((int)$bytes));
}

function m4_oauth_hash($value) {
    return hash('sha256', (string)$value);
}

// ===== CLIENTES =====

// Crea un cliente confidencial. Devuelve el secreto en claro UNA vez o null.
function m4_oauth_client_create($name, array $redirectUris, array $scopes) {
    global $db;
    $name = trim((string)$name);
    if ($name === '') $name = 'OAuth client';

    $validUris = [];
    foreach ($redirectUris as $uri) {
        $uri = trim((string)$uri);
        if ($uri === '') continue;
        $parts = parse_url($uri);
        if (!is_array($parts)) continue;
        if (strtolower((string)($parts['scheme'] ?? '')) !== 'https') continue;
        if (empty($parts['host'])) continue;
        if (isset($parts['fragment'])) continue;
        $validUris[] = $uri;
    }
    $validUris = array_values(array_unique($validUris));
    $scopes = array_values(array_intersect(m4_oauth_scopes(), $scopes));
    if (empty($validUris) || empty($scopes)) return null;

    $clientId = 'm4c_' . bin2hex(random_bytes(12));
    $secret = m4_oauth_random(32);

    try {
        $stmt = $db->prepare("INSERT INTO oauth_clients (client_id, client_secret_hash, name, redirect_uris, scopes) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$clientId, m4_oauth_hash($secret), $name, json_encode($validUris), implode(' ', $scopes)]);
        return [
            'id' => (int)$db->lastInsertId(),
            'client_id' => $clientId,
            'client_secret' => $secret,
            'name' => $name,
            'redirect_uris' => $validUris,
            'scopes' => $scopes,
        ];
    } catch (\Throwable $e) {
        return null;
    }
}

function m4_oauth_clients() {
    global $db;
    try {
        return $db->query("SELECT * FROM oauth_clients ORDER BY name ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

function m4_oauth_client_by_id($clientId) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT * FROM oauth_clients WHERE client_id = ? LIMIT 1");
        $stmt->execute([(string)$clientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

function m4_oauth_client_count() {
    return count(m4_oauth_clients());
}

function m4_oauth_client_verify($clientId, $clientSecret) {
    $client = m4_oauth_client_by_id($clientId);
    if (!$client) return false;
    return hash_equals((string)$client['client_secret_hash'], m4_oauth_hash((string)$clientSecret));
}

// Borra un cliente y revoca todo lo emitido para él.
function m4_oauth_client_delete($id) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT client_id FROM oauth_clients WHERE id = ?");
        $stmt->execute([(int)$id]);
        $clientId = $stmt->fetchColumn();
        if ($clientId === false) return false;

        $now = time();
        $db->prepare("UPDATE oauth_access_tokens SET revoked_at = ? WHERE client_id = ? AND revoked_at IS NULL")->execute([$now, $clientId]);
        $db->prepare("UPDATE oauth_refresh_tokens SET revoked_at = ? WHERE authorization_id IN (SELECT id FROM oauth_authorizations WHERE client_id = ?) AND revoked_at IS NULL")->execute([$now, $clientId]);
        $db->prepare("UPDATE oauth_authorizations SET revoked_at = ? WHERE client_id = ? AND revoked_at IS NULL")->execute([$now, $clientId]);
        $db->prepare("DELETE FROM oauth_clients WHERE id = ?")->execute([(int)$id]);
        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

// ===== AUTORIZACIONES (códigos) =====

function m4_oauth_authorization_create($clientId, $user, $scope, $challenge, $redirectUri, $now = null) {
    global $db;
    $now = $now === null ? time() : (int)$now;
    $code = m4_oauth_random(32);
    $family = bin2hex(random_bytes(16));
    try {
        $stmt = $db->prepare("INSERT INTO oauth_authorizations
            (client_id, user, scope, code_hash, code_challenge, redirect_uri, expires_at, family_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([(string)$clientId, (string)$user, (string)$scope, m4_oauth_hash($code),
            (string)$challenge, (string)$redirectUri, $now + M4_OAUTH_CODE_TTL, $family]);
        return $code;
    } catch (\Throwable $e) {
        return null;
    }
}

function m4_oauth_authorization_by_code($code) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT * FROM oauth_authorizations WHERE code_hash = ? LIMIT 1");
        $stmt->execute([m4_oauth_hash($code)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

// Autorizaciones activas para el panel.
function m4_oauth_authorizations() {
    global $db;
    try {
        return $db->query("SELECT a.*, c.name AS client_name
            FROM oauth_authorizations a LEFT JOIN oauth_clients c ON c.client_id = a.client_id
            WHERE a.revoked_at IS NULL
            ORDER BY a.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

// Revoca una autorización completa: access y refresh tokens de su familia.
function m4_oauth_revoke_family($authorizationId, $now = null) {
    global $db;
    $now = $now === null ? time() : (int)$now;
    try {
        $db->prepare("UPDATE oauth_access_tokens SET revoked_at = ? WHERE authorization_id = ? AND revoked_at IS NULL")
            ->execute([$now, (int)$authorizationId]);
        $db->prepare("UPDATE oauth_refresh_tokens SET revoked_at = ? WHERE authorization_id = ? AND revoked_at IS NULL")
            ->execute([$now, (int)$authorizationId]);
        $db->prepare("UPDATE oauth_authorizations SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL")
            ->execute([$now, (int)$authorizationId]);
        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

function m4_oauth_revoke_authorization($id) {
    return m4_oauth_revoke_family((int)$id);
}

// ===== TOKENS =====

// Emite un access token y un refresh token nuevos dentro de una autorización.
function m4_oauth_issue_tokens($authorizationId, $clientId, $user, $scope, $now = null) {
    global $db;
    $now = $now === null ? time() : (int)$now;
    $access = m4_oauth_random(32);
    $refresh = m4_oauth_random(32);
    try {
        $db->prepare("INSERT INTO oauth_access_tokens (token_hash, authorization_id, client_id, user, scope, expires_at)
            VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([m4_oauth_hash($access), (int)$authorizationId, (string)$clientId, (string)$user, (string)$scope, $now + M4_OAUTH_ACCESS_TTL]);
        $db->prepare("INSERT INTO oauth_refresh_tokens (token_hash, authorization_id, expires_at)
            VALUES (?, ?, ?)")
            ->execute([m4_oauth_hash($refresh), (int)$authorizationId, $now + M4_OAUTH_REFRESH_TTL]);
        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'expires_in' => M4_OAUTH_ACCESS_TTL,
            'scope' => (string)$scope,
        ];
    } catch (\Throwable $e) {
        return null;
    }
}

// Intercambia un código de autorización (un solo uso) por tokens.
// Devuelve ['error' => ...] o el array de tokens.
function m4_oauth_exchange_code($code, $clientId, $redirectUri, $verifier, $now = null) {
    global $db;
    $now = $now === null ? time() : (int)$now;

    $auth = m4_oauth_authorization_by_code($code);
    if (!$auth) return ['error' => 'invalid_grant'];

    // Código ya usado: se revoca la familia entera.
    if (!empty($auth['used_at'])) {
        m4_oauth_revoke_family($auth['id'], $now);
        return ['error' => 'invalid_grant'];
    }
    if (!empty($auth['revoked_at']) || (int)$auth['expires_at'] < $now) return ['error' => 'invalid_grant'];
    if (!hash_equals((string)$auth['client_id'], (string)$clientId)) return ['error' => 'invalid_grant'];
    if (!hash_equals((string)$auth['redirect_uri'], (string)$redirectUri)) return ['error' => 'invalid_grant'];

    $verifier = (string)$verifier;
    if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) return ['error' => 'invalid_grant'];
    if (!hash_equals((string)$auth['code_challenge'], m4_oauth_b64url(hash('sha256', $verifier, true)))) {
        return ['error' => 'invalid_grant'];
    }

    try {
        $stmt = $db->prepare("UPDATE oauth_authorizations SET used_at = ? WHERE id = ? AND used_at IS NULL");
        $stmt->execute([$now, (int)$auth['id']]);
        if ($stmt->rowCount() < 1) {
            m4_oauth_revoke_family($auth['id'], $now);
            return ['error' => 'invalid_grant'];
        }
    } catch (\Throwable $e) {
        return ['error' => 'server_error'];
    }

    $tokens = m4_oauth_issue_tokens($auth['id'], $auth['client_id'], $auth['user'], $auth['scope'], $now);
    return $tokens !== null ? $tokens : ['error' => 'server_error'];
}

// Renueva con rotación: el refresh usado se invalida. Si se reutiliza uno ya
// rotado, se revoca toda la familia.
function m4_oauth_refresh_tokens($refreshToken, $clientId, $now = null) {
    global $db;
    $now = $now === null ? time() : (int)$now;

    try {
        $stmt = $db->prepare("SELECT r.*, a.client_id AS auth_client_id, a.user AS auth_user, a.scope AS auth_scope, a.revoked_at AS auth_revoked_at
            FROM oauth_refresh_tokens r JOIN oauth_authorizations a ON a.id = r.authorization_id
            WHERE r.token_hash = ? LIMIT 1");
        $stmt->execute([m4_oauth_hash($refreshToken)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['error' => 'server_error'];
    }

    if (!$row) return ['error' => 'invalid_grant'];
    if (!hash_equals((string)$row['auth_client_id'], (string)$clientId)) return ['error' => 'invalid_grant'];

    if (!empty($row['rotated_at'])) {
        m4_oauth_revoke_family($row['authorization_id'], $now);
        return ['error' => 'invalid_grant'];
    }
    if (!empty($row['revoked_at']) || !empty($row['auth_revoked_at']) || (int)$row['expires_at'] < $now) {
        return ['error' => 'invalid_grant'];
    }

    try {
        $stmt = $db->prepare("UPDATE oauth_refresh_tokens SET rotated_at = ? WHERE id = ? AND rotated_at IS NULL");
        $stmt->execute([$now, (int)$row['id']]);
        if ($stmt->rowCount() < 1) {
            m4_oauth_revoke_family($row['authorization_id'], $now);
            return ['error' => 'invalid_grant'];
        }
    } catch (\Throwable $e) {
        return ['error' => 'server_error'];
    }

    $tokens = m4_oauth_issue_tokens($row['authorization_id'], $row['auth_client_id'], $row['auth_user'], $row['auth_scope'], $now);
    return $tokens !== null ? $tokens : ['error' => 'server_error'];
}

// Principal OAuth de un access token (null si no existe, caducó o se revocó).
function m4_oauth_access_principal($token, $now = null) {
    global $db;
    if (!$db) return null;
    $now = $now === null ? time() : (int)$now;
    try {
        $stmt = $db->prepare("SELECT * FROM oauth_access_tokens WHERE token_hash = ? LIMIT 1");
        $stmt->execute([m4_oauth_hash($token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return null;
    }
    if (!$row) return null;
    if (!empty($row['revoked_at']) || (int)$row['expires_at'] <= $now) return null;
    return [
        'kind' => 'oauth',
        'scope' => array_values(array_filter(explode(' ', (string)$row['scope']))),
        'client_id' => (string)$row['client_id'],
        'user' => (string)$row['user'],
    ];
}

// Revoca un access o refresh token (RFC 7009: siempre responde 200).
function m4_oauth_revoke_token($token, $clientId, $now = null) {
    global $db;
    $now = $now === null ? time() : (int)$now;
    try {
        $stmt = $db->prepare("UPDATE oauth_access_tokens SET revoked_at = ? WHERE token_hash = ? AND client_id = ? AND revoked_at IS NULL");
        $stmt->execute([$now, m4_oauth_hash($token), (string)$clientId]);
        $stmt = $db->prepare("UPDATE oauth_refresh_tokens SET revoked_at = ?
            WHERE token_hash = ? AND revoked_at IS NULL
              AND authorization_id IN (SELECT id FROM oauth_authorizations WHERE client_id = ?)");
        $stmt->execute([$now, m4_oauth_hash($token), (string)$clientId]);
        return true;
    } catch (\Throwable $e) {
        return false;
    }
}
