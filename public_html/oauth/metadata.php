<?php
// Metadatos del servidor de autorización OAuth 2.0 (RFC 8414).
// Se sirve en /.well-known/oauth-authorization-server vía .htaccess.
include_once __DIR__ . '/../config.php';
include_once __DIR__ . '/../db/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = siteBaseUrl();

echo json_encode([
    'issuer' => $base,
    'authorization_endpoint' => $base . '/oauth/authorize',
    'token_endpoint' => $base . '/oauth/token',
    'revocation_endpoint' => $base . '/oauth/revoke',
    'scopes_supported' => m4_oauth_scopes(),
    'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'code_challenge_methods_supported' => ['S256'],
    'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
