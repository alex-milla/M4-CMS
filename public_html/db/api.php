<?php
// API de publicación remota (REST JSON, servidor a servidor).
// Parte del agregador db/functions.php.
//
// Aquí solo viven funciones: incluir este archivo no ejecuta nada ni imprime
// nada. El router HTTP está en public_html/api/index.php.
//
// Autenticación: clave Bearer + firma HMAC-SHA256 sobre
//   MÉTODO \n RUTA \n TIMESTAMP \n SHA256(cuerpo_crudo)
// Los secretos se leen del .env del servidor (nunca de la base de datos).

// Valores del contrato. Se declaran con guardas por si el archivo se incluye
// dos veces en algún contexto.
if (!defined('M4_API_VERSION'))     define('M4_API_VERSION', '1');
if (!defined('M4_API_MAX_BODY'))    define('M4_API_MAX_BODY', 262144); // 256 KB
if (!defined('M4_API_RATE_LIMIT'))  define('M4_API_RATE_LIMIT', 30);   // peticiones/minuto/IP
if (!defined('M4_API_AUTH_FAILS'))  define('M4_API_AUTH_FAILS', 20);   // fallos de auth máximos
if (!defined('M4_API_AUTH_WINDOW')) define('M4_API_AUTH_WINDOW', 15);  // minutos
if (!defined('M4_API_CLOCK_SKEW'))  define('M4_API_CLOCK_SKEW', 300);  // segundos

// ===== ENTORNO =====

// Lee una variable de entorno: primero el entorno del proceso (getenv) y,
// si no existe, el .env de public_html/ (mismo criterio que getCreds()).
// Nunca expone valores: solo devuelve el valor pedido.
function m4_api_env($key, $default = null) {
    $value = getenv((string)$key);
    if ($value !== false && $value !== '') return (string)$value;

    $envFile = m4_api_env_path();
    if (!is_file($envFile)) return $default;
    @chmod($envFile, 0600);
    $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        if (trim(substr($line, 0, $pos)) !== (string)$key) continue;
        return trim(substr($line, $pos + 1));
    }
    return $default;
}

// Ruta del .env del servidor (public_html/.env).
function m4_api_env_path() {
    return dirname(__DIR__) . '/.env';
}

// ¿Hay alguna credencial de la API utilizable (inventario o heredada)?
function m4_api_configured() {
    return m4_api_key_count_active() > 0 || m4_api_legacy_configured();
}

// ¿Sigue habiendo una pareja clave/secreto antigua en el .env?
function m4_api_legacy_configured() {
    return (string)m4_api_env('M4_API_KEY_HASH', '') !== ''
        && (string)m4_api_env('M4_API_SIGNING_SECRET', '') !== '';
}

// Elimina la pareja heredada del .env.
function m4_api_legacy_remove() {
    return m4_api_env_write(['M4_API_KEY_HASH' => null, 'M4_API_SIGNING_SECRET' => null]);
}

// Clave maestra (32 bytes) para cifrar los secretos de firma. Se guarda en
// .env como 64 caracteres hex. Con $create=true se genera si no existe.
function m4_api_master_key($create = false) {
    $key = (string)m4_api_env('M4_API_MASTER_KEY', '');
    if ($key === '' && $create) {
        $key = bin2hex(random_bytes(32));
        if (!m4_api_env_write(['M4_API_MASTER_KEY' => $key])) return '';
    }
    if (!preg_match('/^[0-9a-f]{64}$/i', $key)) return '';
    return hex2bin($key);
}

// Cifra el secreto de firma con AES-256-GCM (formato v1:iv:tag:cipher en base64).
function m4_api_encrypt_secret($secret, $masterKey = null) {
    if (!function_exists('openssl_encrypt')) return null;
    $masterKey = $masterKey !== null ? $masterKey : m4_api_master_key(false);
    if (!is_string($masterKey) || strlen($masterKey) !== 32) return null;
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt((string)$secret, 'aes-256-gcm', $masterKey, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) return null;
    return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($cipher);
}

// Descifra un secreto guardado. Devuelve null si no se puede.
function m4_api_decrypt_secret($encrypted, $masterKey = null) {
    if (!function_exists('openssl_decrypt')) return null;
    $masterKey = $masterKey !== null ? $masterKey : m4_api_master_key(false);
    if (!is_string($masterKey) || strlen($masterKey) !== 32) return null;
    $parts = explode(':', (string)$encrypted);
    if (count($parts) !== 4 || $parts[0] !== 'v1') return null;
    $iv = base64_decode($parts[1], true);
    $tag = base64_decode($parts[2], true);
    $cipher = base64_decode($parts[3], true);
    if ($iv === false || $tag === false || $cipher === false) return null;
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $masterKey, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

// ===== INVENTARIO DE CLAVES =====

// Todas las claves (activas primero). Nunca devuelve secretos en claro.
function m4_api_keys($includeRevoked = true) {
    global $db;
    try {
        $sql = "SELECT id, label, key_prefix, key_hash, created_at, last_used_at, revoked_at FROM api_keys"
            . ($includeRevoked ? '' : ' WHERE revoked_at IS NULL')
            . " ORDER BY (revoked_at IS NULL) DESC, created_at DESC, id DESC";
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

// Una clave por id (null si no existe).
function m4_api_key_by_id($id) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT * FROM api_keys WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

// Número de claves activas.
function m4_api_key_count_active() {
    return count(m4_api_keys(false));
}

// Crea una clave nueva y devuelve la clave y el secreto en claro UNA vez.
// null si no se pudo (sin clave maestra, sin permisos o error de BD).
function m4_api_key_create($label) {
    global $db;
    $label = trim((string)$label);
    if ($label === '') $label = 'API key';
    if (m4_api_strlen($label) > 80) $label = substr($label, 0, 80);

    $master = m4_api_master_key(true);
    if ($master === '') return null;

    $key = m4_api_generate_key();
    $secret = m4_api_generate_secret();
    $encrypted = m4_api_encrypt_secret($secret, $master);
    if ($encrypted === null) return null;

    $prefix = substr($key, 0, 12) . '…' . substr($key, -4);
    try {
        $stmt = $db->prepare("INSERT INTO api_keys (label, key_prefix, key_hash, secret_enc) VALUES (?, ?, ?, ?)");
        $stmt->execute([$label, $prefix, hash('sha256', $key), $encrypted]);
        return ['id' => (int)$db->lastInsertId(), 'label' => $label, 'key' => $key, 'secret' => $secret];
    } catch (\Throwable $e) {
        return null;
    }
}

// Revoca una clave activa (deja de aceptarse al instante).
function m4_api_key_revoke($id) {
    global $db;
    try {
        $stmt = $db->prepare("UPDATE api_keys SET revoked_at = datetime('now') WHERE id = ? AND revoked_at IS NULL");
        $stmt->execute([(int)$id]);
        return $stmt->rowCount() > 0;
    } catch (\Throwable $e) {
        return false;
    }
}

// Elimina definitivamente una clave ya revocada.
function m4_api_key_delete($id) {
    global $db;
    try {
        $stmt = $db->prepare("DELETE FROM api_keys WHERE id = ? AND revoked_at IS NOT NULL");
        $stmt->execute([(int)$id]);
        return $stmt->rowCount() > 0;
    } catch (\Throwable $e) {
        return false;
    }
}

// Clave de API nueva (solo se muestra al generarla).
function m4_api_generate_key() {
    return 'm4_live_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

// Secreto de firma nuevo: 32 bytes aleatorios en hexadecimal.
function m4_api_generate_secret() {
    return bin2hex(random_bytes(32));
}

// Escribe/actualiza claves en el .env preservando el resto de líneas.
// Un valor null elimina esa clave. Devuelve true si se guardó.
// $path solo se usa en las pruebas.
function m4_api_env_write(array $values, $path = null) {
    $path = $path !== null ? (string)$path : m4_api_env_path();

    if (!is_file($path)) {
        if (!is_writable(dirname($path))) return false;
        if (@touch($path) === false) return false;
    }
    if (!is_writable($path)) return false;

    $lines = @file($path, FILE_IGNORE_NEW_LINES) ?: [];
    $pending = $values;
    $out = [];
    foreach ($lines as $line) {
        $trim = trim($line);
        $key = null;
        if ($trim !== '' && $trim[0] !== '#' && strpos($trim, '=') !== false) {
            $key = trim(substr($trim, 0, strpos($trim, '=')));
        }
        if ($key !== null && array_key_exists($key, $pending)) {
            if ($pending[$key] !== null) $out[] = $key . '=' . $pending[$key];
            unset($pending[$key]);
        } else {
            $out[] = $line;
        }
    }
    foreach ($pending as $key => $value) {
        if ($value !== null) $out[] = $key . '=' . $value;
    }

    $content = $out ? implode(PHP_EOL, $out) . PHP_EOL : '';
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) return false;
    @chmod($tmp, 0600);

    // rename() no siempre sobrescribe en Windows; copy() es el respaldo.
    $ok = @rename($tmp, $path);
    if (!$ok) {
        $ok = @copy($tmp, $path);
        @unlink($tmp);
    }
    @chmod($path, 0600);
    return (bool)$ok;
}

// Último uso de la API según los eventos de auditoría (null si nunca).
function m4_api_last_use() {
    global $db;
    try {
        if (!$db) return null;
        if (function_exists('ensureLogTable')) ensureLogTable();
        $stmt = $db->query("SELECT created_at, event FROM admin_logs
            WHERE event IN ('api_post_created','api_post_published','api_post_updated')
            ORDER BY id DESC LIMIT 1");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

// Cabecera HTTP normalizada (X-M4-Timestamp -> HTTP_X_M4_TIMESTAMP).
function m4_api_header($name) {
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', (string)$name));
    return (string)($_SERVER[$key] ?? '');
}

// Firma del Perfil A: HMAC-SHA256 sobre
//   MÉTODO \n RUTA \n TIMESTAMP \n NONCE \n SHA256(cuerpo_crudo)
function m4_api_signature($method, $path, $timestamp, $nonce, $rawBody, $secret) {
    $signed = $method . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', (string)$rawBody);
    return 'sha256=' . hash_hmac('sha256', $signed, (string)$secret);
}

// Registra un nonce aceptado (guarda su SHA-256). Devuelve false si ya se vio
// o si no se pudo guardar: en ambos casos la petición se rechaza.
function m4_api_register_nonce($nonce, $now) {
    global $db;
    if (!$db) return false;
    try {
        // Purga de nonces fuera de la ventana anti-replay ampliada
        $db->exec("DELETE FROM api_nonces WHERE seen_at < " . ((int)$now - 600));
        $stmt = $db->prepare("INSERT INTO api_nonces (nonce_hash, seen_at) VALUES (?, ?)");
        $stmt->execute([hash('sha256', (string)$nonce), (int)$now]);
        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

// ===== LÍMITES =====

// Contador de peticiones por IP y minuto. Devuelve false si se supera el
// límite. Si el contador falla, no bloquea (la API sigue funcionando).
function m4_api_rate_hit($ip, $limit = M4_API_RATE_LIMIT, $now = null) {
    global $db;
    if (!$db) return true;
    $ip = (string)$ip;
    if ($ip === '') return true;
    $now = $now === null ? time() : (int)$now;
    $window = intdiv($now, 60);
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS api_rate_limits (
            ip TEXT PRIMARY KEY,
            window_start INTEGER NOT NULL,
            hits INTEGER NOT NULL
        )");
        // Limpieza barata de ventanas antiguas
        $db->exec("DELETE FROM api_rate_limits WHERE window_start < " . ($window - 5));

        $stmt = $db->prepare("SELECT window_start, hits FROM api_rate_limits WHERE ip = ?");
        $stmt->execute([$ip]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)$row['window_start'] !== $window) {
            $stmt = $db->prepare("INSERT INTO api_rate_limits (ip, window_start, hits) VALUES (?, ?, 1)
                ON CONFLICT(ip) DO UPDATE SET window_start = excluded.window_start, hits = 1");
            $stmt->execute([$ip, $window]);
            return true;
        }
        if ((int)$row['hits'] >= (int)$limit) return false;
        $stmt = $db->prepare("UPDATE api_rate_limits SET hits = hits + 1 WHERE ip = ?");
        $stmt->execute([$ip]);
        return true;
    } catch (\Throwable $e) {
        return true;
    }
}

// Fallos de autenticación recientes desde una IP (mismo patrón que
// countRecentLoginFails). admin_logs.created_at está en UTC.
function m4_api_auth_fails($ip, $minutes = M4_API_AUTH_WINDOW) {
    global $db;
    try {
        if (!$db) return 0;
        if (function_exists('ensureLogTable')) ensureLogTable();
        $stmt = $db->prepare("SELECT COUNT(*) FROM admin_logs
            WHERE event = 'api_auth_fail' AND ip = ?
              AND created_at > datetime('now', '-' || ? || ' minutes')");
        $stmt->execute([(string)$ip, (int)$minutes]);
        return (int)$stmt->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

// ===== AUTENTICACIÓN =====

// Autentica el Perfil A (clave + firma + nonce). Devuelve 'ok',
// 'unauthorized' o 'not_configured'. No responde HTTP ni registra nada.
function m4_api_auth_profile_a($method, $path, $rawBody, $now = null) {
    global $db;

    if (!m4_api_configured()) return 'not_configured';

    $auth = m4_api_header('Authorization');
    if ($auth === '') $auth = (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+(\S+)$/', trim($auth), $m)) return 'unauthorized';

    $ts    = m4_api_header('X-M4-Timestamp');
    $nonce = m4_api_header('X-M4-Nonce');
    $sig   = m4_api_header('X-M4-Signature');
    $now   = $now === null ? time() : (int)$now;
    if (!ctype_digit($ts) || abs($now - (int)$ts) > M4_API_CLOCK_SKEW) return 'unauthorized';
    if (!preg_match('/^[A-Za-z0-9._-]{16,64}$/', $nonce)) return 'unauthorized';

    $presentedHash = hash('sha256', $m[1]);

    // Inventario de claves
    try {
        if ($db) {
            $stmt = $db->query("SELECT id, key_hash, secret_enc FROM api_keys WHERE revoked_at IS NULL");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!hash_equals((string)$row['key_hash'], $presentedHash)) continue;
                $secret = m4_api_decrypt_secret((string)$row['secret_enc']);
                if ($secret === null) return 'unauthorized';
                $expected = m4_api_signature($method, $path, $ts, $nonce, $rawBody, $secret);
                if (!hash_equals($expected, $sig)) return 'unauthorized';
                // Solo tras verificar la firma se registra el nonce.
                if (!m4_api_register_nonce($nonce, $now)) return 'unauthorized';
                $upd = $db->prepare("UPDATE api_keys SET last_used_at = datetime('now') WHERE id = ?");
                $upd->execute([(int)$row['id']]);
                return 'ok';
            }
        }
    } catch (\Throwable $e) {
        // Si falla el inventario se intenta la credencial heredada
    }

    // Credencial heredada (pareja antigua en .env)
    $keyHash = (string)m4_api_env('M4_API_KEY_HASH', '');
    $secret  = (string)m4_api_env('M4_API_SIGNING_SECRET', '');
    if ($keyHash !== '' && $secret !== '' && hash_equals(strtolower($keyHash), $presentedHash)) {
        $expected = m4_api_signature($method, $path, $ts, $nonce, $rawBody, $secret);
        if (!hash_equals($expected, $sig)) return 'unauthorized';
        return m4_api_register_nonce($nonce, $now) ? 'ok' : 'unauthorized';
    }

    return 'unauthorized';
}

// Autentica la petición (OAuth o Perfil A) y devuelve el principal:
// ['status' => ok|unauthorized|not_configured, 'kind' => oauth|api_key,
//  'scope' => [...], 'client_id' => ..., 'user' => ...]
function m4_api_authenticate($method, $path, $rawBody, $now = null) {
    $now = $now === null ? time() : (int)$now;
    $empty = ['kind' => '', 'scope' => [], 'client_id' => '', 'user' => ''];

    // 1) OAuth: access token opaco (sin firma ni nonce)
    $auth = m4_api_header('Authorization');
    if ($auth === '') $auth = (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(\S+)$/', trim($auth), $m)) {
        $principal = m4_oauth_access_principal($m[1], $now);
        if ($principal) return ['status' => 'ok'] + $principal;
    }

    // 2) Perfil A: clave de API + firma HMAC + nonce
    $status = m4_api_auth_profile_a($method, $path, $rawBody, $now);
    if ($status === 'ok') {
        return ['status' => 'ok', 'kind' => 'api_key', 'scope' => m4_oauth_scopes(), 'client_id' => '', 'user' => ''];
    }
    if ($status === 'not_configured' && m4_oauth_client_count() === 0) {
        return ['status' => 'not_configured'] + $empty;
    }
    return ['status' => 'unauthorized'] + $empty;
}

// Compatibilidad: solo el estado de autenticación.
function m4_api_auth($method, $path, $rawBody, $now = null) {
    $principal = m4_api_authenticate($method, $path, $rawBody, $now);
    return $principal['status'];
}

// ===== VALIDACIÓN DEL PAYLOAD =====

function m4_api_strlen($value) {
    return function_exists('mb_strlen') ? mb_strlen((string)$value, 'UTF-8') : strlen((string)$value);
}

// ¿Es un array con claves secuenciales 0..n-1? (array_is_list es PHP 8.1)
function m4_api_is_list(array $value) {
    if ($value === []) return true;
    return array_keys($value) === range(0, count($value) - 1);
}

// Valida y normaliza el payload de POST (crear) o PATCH (actualizar).
// Devuelve [$data, $fields]: $fields vacío si todo es válido.
function m4_api_validate_post(array $payload, $isPatch = false) {
    $fields = [];
    $data = [];

    $allowed = $isPatch
        ? ['title', 'content_text', 'category', 'tags', 'metadata']
        : ['external_id', 'status', 'title', 'slug', 'category', 'tags', 'content_text', 'metadata'];

    foreach (array_keys($payload) as $key) {
        if (!in_array($key, $allowed, true)) $fields[(string)$key] = 'unknown_field';
    }

    if ($isPatch && empty(array_intersect(array_keys($payload), $allowed))) {
        $fields['_'] = 'at_least_one_field';
    }

    if (!$isPatch) {
        $externalId = $payload['external_id'] ?? null;
        if (!is_string($externalId) || !preg_match('/^[A-Za-z0-9._-]{8,128}$/', $externalId)) {
            $fields['external_id'] = 'invalid';
        } else {
            $data['external_id'] = $externalId;
        }
    }

    if (array_key_exists('status', $payload) && !$isPatch) {
        $status = $payload['status'];
        if (!in_array($status, ['draft', 'published'], true)) {
            $fields['status'] = 'invalid';
        } else {
            $data['status'] = $status;
        }
    }

    $titleRequired = !$isPatch;
    if (array_key_exists('title', $payload) || $titleRequired) {
        $title = $payload['title'] ?? null;
        if (!is_string($title)) {
            $fields['title'] = 'required';
        } else {
            $title = trim($title);
            $len = m4_api_strlen($title);
            if ($len < 1) $fields['title'] = 'required';
            elseif ($len > 300) $fields['title'] = 'too_long';
            else $data['title'] = $title;
        }
    }

    $contentRequired = !$isPatch;
    if (array_key_exists('content_text', $payload) || $contentRequired) {
        $content = $payload['content_text'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            $fields['content_text'] = 'required';
        } else {
            $len = m4_api_strlen($content);
            if ($len > 100000) $fields['content_text'] = 'too_long';
            else $data['content_text'] = $content; // se guarda tal cual
        }
    }

    if (!$isPatch && array_key_exists('slug', $payload)) {
        $slug = $payload['slug'];
        if (!is_string($slug) || !preg_match('/^[a-z0-9-]{1,120}$/', $slug)) {
            $fields['slug'] = 'invalid';
        } else {
            $data['slug'] = $slug;
        }
    }

    if (array_key_exists('category', $payload)) {
        $category = $payload['category'];
        if (!is_string($category)) {
            $fields['category'] = 'invalid';
        } else {
            $category = trim($category);
            if (m4_api_strlen($category) > 80) $fields['category'] = 'too_long';
            else $data['category'] = $category;
        }
    }

    if (array_key_exists('tags', $payload)) {
        $tags = $payload['tags'];
        if (!is_array($tags) || !m4_api_is_list($tags)) {
            $fields['tags'] = 'invalid';
        } elseif (count($tags) > 12) {
            $fields['tags'] = 'too_many';
        } else {
            $clean = [];
            foreach ($tags as $tag) {
                if (!is_string($tag) || trim($tag) === '' || m4_api_strlen(trim($tag)) > 50 || strpos($tag, ',') !== false) {
                    $fields['tags'] = 'invalid';
                    $clean = [];
                    break;
                }
                $clean[] = trim($tag);
            }
            if (empty($fields['tags'])) $data['tags'] = $clean;
        }
    }

    if (array_key_exists('metadata', $payload)) {
        $metadata = $payload['metadata'];
        if (!is_array($metadata)) {
            $fields['metadata'] = 'invalid';
        } elseif (count($metadata) > 0 && m4_api_is_list($metadata)) {
            $fields['metadata'] = 'must_be_object';
        } else {
            $encoded = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) $fields['metadata'] = 'invalid';
            elseif (strlen($encoded) > 65536) $fields['metadata'] = 'too_large';
            else $data['metadata'] = $metadata;
        }
    }

    return [$data, $fields];
}

// ===== HASH CANÓNICO =====

// Ordena claves recursivamente para que el mismo payload en otro orden
// produzca el mismo hash (idempotencia estable).
function m4_api_canonicalize($value) {
    if (!is_array($value)) return $value;
    $out = [];
    foreach ($value as $k => $v) $out[$k] = m4_api_canonicalize($v);
    ksort($out);
    return $out;
}

function m4_api_payload_hash(array $payload) {
    $canonical = m4_api_canonicalize($payload);
    return hash('sha256', (string)json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// Objeto normalizado del contrato: solo los campos del payload con sus
// valores por defecto aplicados. Así el mismo contenido enviado con otro
// orden de claves o con un valor por defecto explícito da el mismo hash.
function m4_api_normalize_payload(array $data) {
    return [
        'external_id'  => (string)($data['external_id'] ?? ''),
        'status'       => (string)($data['status'] ?? 'draft'),
        'title'        => (string)($data['title'] ?? ''),
        'slug'         => array_key_exists('slug', $data) ? (string)$data['slug'] : null,
        'category'     => array_key_exists('category', $data) ? (string)$data['category'] : null,
        'tags'         => (isset($data['tags']) && is_array($data['tags'])) ? array_values($data['tags']) : [],
        'content_text' => (string)($data['content_text'] ?? ''),
        'metadata'     => array_key_exists('metadata', $data) ? $data['metadata'] : null,
    ];
}

// ===== CONSULTAS =====

// Publicación de la API por external_id, con los datos del post.
function m4_api_publication_by_external_id($externalId) {
    global $db;
    $stmt = $db->prepare("SELECT p.*, a.external_id, a.metadata_json, a.payload_hash, a.updated_at AS api_updated_at
        FROM api_publications a JOIN posts p ON p.id = a.post_id
        WHERE a.external_id = ? LIMIT 1");
    $stmt->execute([(string)$externalId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Publicación de la API por id de post (null si el post no es de la API).
function m4_api_publication_by_post_id($postId) {
    global $db;
    $stmt = $db->prepare("SELECT p.*, a.external_id, a.metadata_json, a.payload_hash, a.updated_at AS api_updated_at
        FROM api_publications a JOIN posts p ON p.id = a.post_id
        WHERE a.post_id = ? LIMIT 1");
    $stmt->execute([(int)$postId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Elimina registros huérfanos (el post se borró desde el panel) para que el
// external_id pueda reutilizarse sin chocar con la clave UNIQUE.
function m4_api_drop_orphan_publication($externalId) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT a.id FROM api_publications a
            LEFT JOIN posts p ON p.id = a.post_id
            WHERE a.external_id = ? AND p.id IS NULL");
        $stmt->execute([(string)$externalId]);
        $orphanId = $stmt->fetchColumn();
        if ($orphanId !== false) {
            $del = $db->prepare("DELETE FROM api_publications WHERE id = ?");
            $del->execute([(int)$orphanId]);
        }
    } catch (\Throwable $e) {
        // Si falla, se mantiene el comportamiento anterior
    }
}

// Objeto de respuesta del contrato (sección 7).
function m4_api_response_post($row, $created = false) {
    $slug = (string)($row['slug'] ?? '');
    $fallback = (string)($row['id'] ?? '');
    return [
        'id'          => (int)($row['id'] ?? 0),
        'external_id' => (string)($row['external_id'] ?? ''),
        'slug'        => $slug,
        'status'      => (string)($row['status'] ?? ''),
        'url'         => siteBaseUrl() . postUrl($slug !== '' ? $slug : $fallback),
        'created'     => (bool)$created,
    ];
}

// ===== OPERACIONES =====

// POST /posts: crea o devuelve la publicación existente.
// Devuelve [status_http, cuerpo].
function m4_api_create_post(array $payload) {
    global $db;

    $externalId = (string)$payload['external_id'];
    $hash = m4_api_payload_hash(m4_api_normalize_payload($payload));

    $existing = m4_api_publication_by_external_id($externalId);
    if (!$existing) m4_api_drop_orphan_publication($externalId);
    if ($existing) {
        if (hash_equals((string)$existing['payload_hash'], $hash)) {
            return [200, m4_api_response_post($existing, false)];
        }
        return [409, ['error' => 'external_id_conflict']];
    }

    $title    = (string)$payload['title'];
    $content  = (string)$payload['content_text'];
    $status   = $payload['status'] ?? 'draft';
    $slugIn   = (string)($payload['slug'] ?? '');
    $category = (string)($payload['category'] ?? '');
    $tags     = isset($payload['tags']) ? normalizeTags(implode(', ', $payload['tags'])) : '';
    $metadata = array_key_exists('metadata', $payload)
        ? json_encode($payload['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : null;

    try {
        $db->beginTransaction();

        $slug = generateSlug($slugIn !== '' ? $slugIn : $title);
        if ($category !== '') addCategory($category);

        $stmt = $db->prepare("INSERT INTO posts (title, content, status, slug, category, tags, created_at)
            VALUES (?, ?, ?, ?, ?, ?, datetime('now','localtime'))");
        $stmt->execute([$title, $content, $status, $slug, $category, $tags]);
        $postId = (int)$db->lastInsertId();

        $stmt = $db->prepare("INSERT INTO api_publications (external_id, post_id, payload_hash, metadata_json)
            VALUES (?, ?, ?, ?)");
        $stmt->execute([$externalId, $postId, $hash, $metadata]);

        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        // Carrera con el mismo external_id: otra petición lo insertó a la vez.
        $existing = m4_api_publication_by_external_id($externalId);
        if ($existing) {
            if (hash_equals((string)$existing['payload_hash'], $hash)) {
                return [200, m4_api_response_post($existing, false)];
            }
            return [409, ['error' => 'external_id_conflict']];
        }
        error_log('M4 API create: ' . $e->getMessage());
        return [500, ['error' => 'internal_error']];
    }

    logAdminEvent('api_post_created', 'external_id=' . $externalId . ' slug=' . $slug . ' id=' . $postId);
    return [201, m4_api_response_post(m4_api_publication_by_external_id($externalId), true)];
}

// POST /posts/{id}/publish: publica un borrador de la API (idempotente).
function m4_api_publish_post($postId) {
    global $db;

    $pub = m4_api_publication_by_post_id($postId);
    if (!$pub) return [404, ['error' => 'not_found']];

    if (($pub['status'] ?? '') !== 'published') {
        $stmt = $db->prepare("UPDATE posts SET status = 'published',
            created_at = datetime('now','localtime'), updated_at = CURRENT_TIMESTAMP
            WHERE id = ?");
        $stmt->execute([(int)$postId]);
        logAdminEvent('api_post_published', 'external_id=' . $pub['external_id'] . ' slug=' . $pub['slug'] . ' id=' . (int)$postId);
    }

    return [200, m4_api_response_post(m4_api_publication_by_post_id($postId), false)];
}

// GET /posts/by-external-id/{external_id}
function m4_api_find_by_external_id($externalId) {
    $row = m4_api_publication_by_external_id($externalId);
    if (!$row) return [404, ['error' => 'not_found']];
    return [200, m4_api_response_post($row, false)];
}

// PATCH /posts/{id}: actualiza campos editables sin tocar slug ni status.
function m4_api_update_post($postId, array $payload) {
    global $db;

    $pub = m4_api_publication_by_post_id($postId);
    if (!$pub) return [404, ['error' => 'not_found']];

    $sets = [];
    $params = [];

    if (array_key_exists('title', $payload)) {
        $sets[] = 'title = ?';
        $params[] = $payload['title'];
    }
    if (array_key_exists('content_text', $payload)) {
        $sets[] = 'content = ?';
        $params[] = $payload['content_text'];
    }
    if (array_key_exists('category', $payload)) {
        $sets[] = 'category = ?';
        $params[] = $payload['category'];
        if ($payload['category'] !== '') addCategory($payload['category']);
    }
    if (array_key_exists('tags', $payload)) {
        $sets[] = 'tags = ?';
        $params[] = normalizeTags(implode(', ', $payload['tags']));
    }

    $hasMetadata = array_key_exists('metadata', $payload);
    $metadataJson = $hasMetadata
        ? json_encode($payload['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : null;

    if (empty($sets) && !$hasMetadata) return [422, ['error' => 'validation_failed', 'fields' => ['_' => 'no_changes']]];

    try {
        $db->beginTransaction();
        if (!empty($sets)) {
            $sets[] = 'updated_at = CURRENT_TIMESTAMP';
            $params[] = (int)$postId;
            $stmt = $db->prepare('UPDATE posts SET ' . implode(', ', $sets) . ' WHERE id = ?');
            $stmt->execute($params);
        }
        // Tras un PATCH el payload original ya no representa el estado actual:
        // se actualiza el hash para que un POST repetido del original dé 409.
        $current = m4_api_publication_by_post_id($postId);
        $merged = m4_api_normalize_payload([
            'external_id'  => (string)$current['external_id'],
            'status'       => (string)$current['status'],
            'title'        => (string)$current['title'],
            'slug'         => (string)$current['slug'],
            'category'     => (string)$current['category'],
            'tags'         => array_values(array_filter(array_map('trim', explode(',', (string)$current['tags'])))),
            'content_text' => (string)$current['content'],
            'metadata'     => $hasMetadata ? $payload['metadata'] : json_decode((string)$current['metadata_json'], true),
        ]);
        // Marca interna solo para el hash.
        $merged['patched'] = true;
        $newHash = m4_api_payload_hash($merged);
        if ($hasMetadata) {
            $stmt = $db->prepare("UPDATE api_publications SET metadata_json = ?, payload_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE post_id = ?");
            $stmt->execute([$metadataJson, $newHash, (int)$postId]);
        } else {
            $stmt = $db->prepare("UPDATE api_publications SET payload_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE post_id = ?");
            $stmt->execute([$newHash, (int)$postId]);
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('M4 API update: ' . $e->getMessage());
        return [500, ['error' => 'internal_error']];
    }

    $row = m4_api_publication_by_post_id($postId);
    logAdminEvent('api_post_updated', 'external_id=' . $row['external_id'] . ' slug=' . $row['slug'] . ' id=' . (int)$postId);
    return [200, m4_api_response_post($row, false)];
}
