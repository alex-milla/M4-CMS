<?php
// Funciones del CMS (agregador). La lógica vive en los módulos de db/:
//   settings.php · ajustes y URL base
//   posts.php    · publicaciones, anclados y categorías
//   widgets.php  · bloques
//   logs.php     · registro de actividad y anti-fuerza bruta
//   auth.php     · credenciales y ruta del panel admin
//   api.php      · API de publicación remota (Bearer + firma HMAC)
//
// Se mantiene este archivo como punto de entrada para no cambiar los llamadores.

include_once __DIR__ . '/connect.php';
if (!defined('DB_INITIALIZED')) define('DB_INITIALIZED', true);

// Crear las tablas si no existen
function createTable() {
    global $db;

    $sql_posts = "CREATE TABLE IF NOT EXISTS posts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        content TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'published',
        slug TEXT,
        category TEXT,
        tags TEXT,
        pinned_order INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";

    $sql_settings = "CREATE TABLE IF NOT EXISTS settings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        key_name TEXT UNIQUE NOT NULL,
        value TEXT NOT NULL
    )";

    $sql_categories = "CREATE TABLE IF NOT EXISTS categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT UNIQUE NOT NULL
    )";

    $sql_widgets = "CREATE TABLE IF NOT EXISTS widgets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        type TEXT NOT NULL DEFAULT 'links',
        content TEXT,
        url TEXT,
        zone TEXT NOT NULL DEFAULT 'footer',
        position INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'published',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";

    // Publicaciones creadas por la API remota (idempotencia y metadata opaca).
    $sql_api_publications = "CREATE TABLE IF NOT EXISTS api_publications (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        external_id TEXT UNIQUE NOT NULL,
        post_id INTEGER NOT NULL REFERENCES posts(id),
        payload_hash TEXT NOT NULL,
        metadata_json TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";

    // Inventario de credenciales de la API (varias claves, secretos cifrados).
    $sql_api_keys = "CREATE TABLE IF NOT EXISTS api_keys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        label TEXT NOT NULL,
        key_prefix TEXT NOT NULL,
        key_hash TEXT UNIQUE NOT NULL,
        secret_enc TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME,
        revoked_at DATETIME
    )";

    // Nonces aceptados por la firma HMAC (anti-replay del Perfil A).
    $sql_api_nonces = "CREATE TABLE IF NOT EXISTS api_nonces (
        nonce_hash TEXT PRIMARY KEY,
        seen_at INTEGER NOT NULL
    )";

    // OAuth 2.0: clientes, códigos de autorización y tokens (siempre hasheados).
    $sql_oauth_clients = "CREATE TABLE IF NOT EXISTS oauth_clients (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id TEXT UNIQUE NOT NULL,
        client_secret_hash TEXT NOT NULL,
        name TEXT NOT NULL,
        redirect_uris TEXT NOT NULL,
        scopes TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";
    $sql_oauth_authorizations = "CREATE TABLE IF NOT EXISTS oauth_authorizations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id TEXT NOT NULL,
        user TEXT NOT NULL,
        scope TEXT NOT NULL,
        code_hash TEXT UNIQUE,
        code_challenge TEXT,
        redirect_uri TEXT,
        expires_at INTEGER,
        used_at INTEGER,
        revoked_at INTEGER,
        family_id TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";
    $sql_oauth_access = "CREATE TABLE IF NOT EXISTS oauth_access_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT UNIQUE NOT NULL,
        authorization_id INTEGER NOT NULL,
        client_id TEXT NOT NULL,
        user TEXT NOT NULL,
        scope TEXT NOT NULL,
        expires_at INTEGER NOT NULL,
        revoked_at INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";
    $sql_oauth_refresh = "CREATE TABLE IF NOT EXISTS oauth_refresh_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT UNIQUE NOT NULL,
        authorization_id INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        rotated_at INTEGER,
        revoked_at INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";

    $db->exec($sql_posts);
    $db->exec($sql_settings);
    $db->exec($sql_categories);
    $db->exec($sql_widgets);
    $db->exec($sql_api_publications);
    $db->exec($sql_api_keys);
    $db->exec($sql_api_nonces);
    $db->exec($sql_oauth_clients);
    $db->exec($sql_oauth_authorizations);
    $db->exec($sql_oauth_access);
    $db->exec($sql_oauth_refresh);
    $db->exec("CREATE INDEX IF NOT EXISTS idx_api_publications_post ON api_publications(post_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_api_keys_active ON api_keys(revoked_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_oauth_auth_client ON oauth_authorizations(client_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_oauth_access_auth ON oauth_access_tokens(authorization_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_oauth_refresh_auth ON oauth_refresh_tokens(authorization_id)");

    // Tabla de IPs bloqueadas manualmente (anti-fuerza bruta)
    if (function_exists('ensureBanTable')) ensureBanTable();

    // Migrar tabla posts existente: añadir campos nuevos si no existen
    $cols = $db->query("PRAGMA table_info(posts)")->fetchAll(PDO::FETCH_ASSOC);
    $col_names = array_column($cols, 'name');

    if (!in_array('status', $col_names)) {
        $db->exec("ALTER TABLE posts ADD COLUMN status TEXT NOT NULL DEFAULT 'published'");
    }
    if (!in_array('slug', $col_names)) {
        $db->exec("ALTER TABLE posts ADD COLUMN slug TEXT");
    }
    if (!in_array('category', $col_names)) {
        $db->exec("ALTER TABLE posts ADD COLUMN category TEXT");
    }
    if (!in_array('tags', $col_names)) {
        $db->exec("ALTER TABLE posts ADD COLUMN tags TEXT");
    }
    if (!in_array('pinned_order', $col_names)) {
        $db->exec("ALTER TABLE posts ADD COLUMN pinned_order INTEGER NOT NULL DEFAULT 0");
    }

    // Insertar valores por defecto si no existen
    $defaults = [
        ['site_title', 'M4 CMS'],
        ['site_tagline', 'Blog personal con PHP y SQLite']
    ];

    foreach ($defaults as [$key, $val]) {
        try {
            $stmt = $db->prepare("INSERT INTO settings (key_name, value) VALUES (?, ?)");
            $stmt->execute([$key, $val]);
        } catch (Exception $e) {
            // ya existe, silenciar
        }
    }
}

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/posts.php';
require_once __DIR__ . '/widgets.php';
require_once __DIR__ . '/logs.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api.php';   // API de publicación remota (solo define funciones)
require_once __DIR__ . '/oauth.php'; // OAuth 2.0 de la API (solo define funciones)

syncAdminPath();
