<?php
// API de publicación remota: estado y gestión del inventario de claves.
// Solo con sesión de admin + CSRF. Los secretos se guardan cifrados y la
// clave completa se muestra una única vez, al crearla.
ob_start();
include_once __DIR__ . '/../helpers/auth.php';
m4_session_start();
requireAdmin();

include_once '../db/functions.php';
include_once '../helpers/theme.php';
include_once '../helpers/i18n.php';
include_once '../helpers/icons.php';
include_once __DIR__ . '/../helpers/csrf.php';
include_once __DIR__ . '/../helpers/admin_layout.php';

createTable();

$theme = initTheme();
$lang  = $_SESSION['lang'] ?? 'es';

$generated = null;
$generatedClient = null;
$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidate()) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
    $action = (string)($_POST['api_action'] ?? '');

    if ($action === 'create') {
        $created = m4_api_key_create((string)($_POST['api_label'] ?? ''));
        if ($created !== null) {
            $generated = $created;
            logAdminEvent('api_key_created', $created['label']);
            $message = t('api_key_created_ok')[0];
        } else {
            $error = t('api_key_create_error')[0];
        }
    } elseif ($action === 'revoke') {
        if (m4_api_key_revoke((int)($_POST['key_id'] ?? 0))) {
            logAdminEvent('api_key_revoked', 'id=' . (int)($_POST['key_id'] ?? 0));
            $message = t('api_key_revoked_ok')[0];
        } else {
            $error = t('err_generic')[0];
        }
    } elseif ($action === 'delete') {
        if (m4_api_key_delete((int)($_POST['key_id'] ?? 0))) {
            logAdminEvent('api_key_deleted', 'id=' . (int)($_POST['key_id'] ?? 0));
            $message = t('api_key_deleted_ok')[0];
        } else {
            $error = t('err_generic')[0];
        }
    } elseif ($action === 'remove_legacy') {
        if (m4_api_legacy_remove()) {
            logAdminEvent('api_legacy_removed', 'ok');
            $message = t('api_legacy_removed_ok')[0];
        } else {
            $error = t('api_legacy_remove_error')[0];
        }
    } elseif ($action === 'oauth_client_create') {
        $uris = preg_split('/[\r\n,]+/', (string)($_POST['oauth_redirect_uris'] ?? ''));
        $scopes = (array)($_POST['oauth_scopes'] ?? []);
        $createdClient = m4_oauth_client_create((string)($_POST['oauth_name'] ?? ''), $uris, $scopes);
        if ($createdClient !== null) {
            $generatedClient = $createdClient;
            logAdminEvent('oauth_client_created', $createdClient['name']);
            $message = t('oauth_client_created_ok')[0];
        } else {
            $error = t('oauth_client_create_error')[0];
        }
    } elseif ($action === 'oauth_client_delete') {
        if (m4_oauth_client_delete((int)($_POST['client_row_id'] ?? 0))) {
            logAdminEvent('oauth_client_deleted', 'id=' . (int)($_POST['client_row_id'] ?? 0));
            $message = t('oauth_client_deleted_ok')[0];
        } else {
            $error = t('err_generic')[0];
        }
    } elseif ($action === 'oauth_revoke_auth') {
        if (m4_oauth_revoke_authorization((int)($_POST['auth_id'] ?? 0))) {
            logAdminEvent('oauth_authorization_revoked', 'id=' . (int)($_POST['auth_id'] ?? 0));
            $message = t('oauth_auth_revoked_ok')[0];
        } else {
            $error = t('err_generic')[0];
        }
    }
}

$keys = m4_api_keys(true);
$oauthClients = m4_oauth_clients();
$oauthAuthorizations = m4_oauth_authorizations();
$legacy = m4_api_legacy_configured();
$configured = m4_api_configured();
$activeCount = m4_api_key_count_active();
$masterReady = m4_api_master_key(false) !== '';
$envPath = m4_api_env_path();
$envWritable = is_file($envPath) ? is_writable($envPath) : is_writable(dirname($envPath));
$baseUrl = siteBaseUrl() . '/api/v1';

adminLayoutHead([
    'title'  => t('page_api_title')[0],
    'h1'     => t('page_api_title')[0],
    'active' => 'api',
    'theme'  => $theme,
]);
?>
<?php if ($error !== null): ?>
<div class="msg-banner error">
    <?php echo finsec_icon('alert', 16); ?>
    <span><?php echo htmlspecialchars($error); ?></span>
</div>
<?php endif; ?>
<?php if ($message !== null): ?>
<div class="msg-banner success">
    <?php echo finsec_icon('check', 16); ?>
    <span><?php echo htmlspecialchars($message); ?></span>
</div>
<?php endif; ?>

<?php if ($generated !== null): ?>
<div class="admin-card api-secret-card">
    <h3><?php echo finsec_icon('shield', 16); ?> <?php echo htmlspecialchars(t('api_generated_title')[0]); ?></h3>
    <p class="api-secret-help"><?php echo htmlspecialchars(t('api_generated_help')[0]); ?></p>

    <div class="api-secret-row">
        <span class="api-secret-label"><?php echo htmlspecialchars(t('api_key_label')[0]); ?></span>
        <code id="apiKeyValue"><?php echo htmlspecialchars($generated['key']); ?></code>
        <button type="button" class="action-btn" onclick="copyApiValue('apiKeyValue')"><?php echo finsec_icon('posts', 14); ?> <?php echo htmlspecialchars(t('btn_copy')[0]); ?></button>
    </div>
    <div class="api-secret-row">
        <span class="api-secret-label"><?php echo htmlspecialchars(t('api_secret_label')[0]); ?></span>
        <code id="apiSecretValue"><?php echo htmlspecialchars($generated['secret']); ?></code>
        <button type="button" class="action-btn" onclick="copyApiValue('apiSecretValue')"><?php echo finsec_icon('posts', 14); ?> <?php echo htmlspecialchars(t('btn_copy')[0]); ?></button>
    </div>
</div>
<?php endif; ?>

<?php if ($generatedClient !== null): ?>
<div class="admin-card api-secret-card">
    <h3><?php echo finsec_icon('shield', 16); ?> <?php echo htmlspecialchars(t('oauth_client_generated_title')[0]); ?></h3>
    <p class="api-secret-help"><?php echo htmlspecialchars(t('oauth_client_generated_help')[0]); ?></p>

    <div class="api-secret-row">
        <span class="api-secret-label">client_id</span>
        <code id="oauthClientId"><?php echo htmlspecialchars($generatedClient['client_id']); ?></code>
        <button type="button" class="action-btn" onclick="copyApiValue('oauthClientId')"><?php echo finsec_icon('posts', 14); ?> <?php echo htmlspecialchars(t('btn_copy')[0]); ?></button>
    </div>
    <div class="api-secret-row">
        <span class="api-secret-label">client_secret</span>
        <code id="oauthClientSecret"><?php echo htmlspecialchars($generatedClient['client_secret']); ?></code>
        <button type="button" class="action-btn" onclick="copyApiValue('oauthClientSecret')"><?php echo finsec_icon('posts', 14); ?> <?php echo htmlspecialchars(t('btn_copy')[0]); ?></button>
    </div>
</div>
<?php endif; ?>

<div class="admin-card">
    <h3><?php echo finsec_icon('shield', 16); ?> <?php echo htmlspecialchars(t('page_api_title')[0]); ?></h3>

    <div class="sys-metrics">
        <div class="sys-row">
            <span class="sys-label"><?php echo htmlspecialchars(t('api_status_label')[0]); ?></span>
            <span class="sys-value">
                <?php if ($configured): ?>
                    <span class="badge published"><?php echo htmlspecialchars(t('api_status_configured')[0]); ?></span>
                <?php else: ?>
                    <span class="badge draft"><?php echo htmlspecialchars(t('api_status_missing')[0]); ?></span>
                <?php endif; ?>
            </span>
        </div>
        <div class="sys-row">
            <span class="sys-label"><?php echo htmlspecialchars(t('api_base_url')[0]); ?></span>
            <span class="sys-value mono"><?php echo htmlspecialchars($baseUrl); ?></span>
        </div>
        <div class="sys-row">
            <span class="sys-label"><?php echo htmlspecialchars(t('api_active_count')[0]); ?></span>
            <span class="sys-value"><?php echo (int)$activeCount; ?></span>
        </div>
        <div class="sys-row">
            <span class="sys-label"><?php echo htmlspecialchars(t('api_master_label')[0]); ?></span>
            <span class="sys-value">
                <?php
                if ($masterReady) echo htmlspecialchars(t('api_master_ready')[0]);
                elseif ($envWritable) echo htmlspecialchars(t('api_master_pending')[0]);
                else echo htmlspecialchars(t('api_master_error')[0]);
                ?>
            </span>
        </div>
        <div class="sys-row">
            <span class="sys-label">.env</span>
            <span class="sys-value"><?php echo htmlspecialchars($envWritable ? t('api_env_writable')[0] : t('api_env_not_writable')[0]); ?></span>
        </div>
    </div>

    <p class="help-text" style="margin-top:12px;"><?php echo htmlspecialchars(t('api_status_help')[0]); ?></p>
</div>

<div class="admin-card">
    <h3><?php echo finsec_icon('code', 16); ?> <?php echo htmlspecialchars(t('api_keys_title')[0]); ?></h3>
    <p class="help-text" style="margin-bottom:12px;"><?php echo htmlspecialchars(t('api_secrets_note')[0]); ?></p>

    <form method="POST" action="" class="api-create-form">
        <?php echo csrfField(); ?>
        <div class="api-create-row">
            <input type="text" id="api_label" name="api_label" maxlength="80" placeholder="<?php echo htmlspecialchars(t('api_label_ph')[0]); ?>">
            <button type="submit" name="api_action" value="create" class="btn-primary">
                <?php echo finsec_icon('plus', 15); ?> <?php echo htmlspecialchars(t('api_create_btn')[0]); ?>
            </button>
        </div>
    </form>

    <?php if (empty($keys) && !$legacy): ?>
        <p class="help-text" style="margin-top:16px;"><?php echo htmlspecialchars(t('api_no_keys')[0]); ?></p>
    <?php else: ?>
    <div class="admin-table-container" style="margin-top:16px;">
        <table class="admin-table">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('api_label')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('api_col_key')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('api_col_created')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('api_col_last_used')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('api_col_state')[0]); ?></th>
                    <th class="col-actions"><?php echo htmlspecialchars(t('tbl_col_actions')[0]); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($legacy): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars(t('api_legacy_label')[0]); ?></strong></td>
                    <td class="mono">m4_live_… <span class="api-muted">(<?php echo htmlspecialchars(substr((string)m4_api_env('M4_API_KEY_HASH', ''), 0, 8)); ?>)</span></td>
                    <td class="mono">—</td>
                    <td class="mono">—</td>
                    <td><span class="badge published"><?php echo htmlspecialchars(t('api_state_legacy')[0]); ?></span></td>
                    <td>
                        <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars(t('api_confirm_remove_legacy')[0], ENT_QUOTES); ?>');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="api_action" value="remove_legacy">
                            <button type="submit" class="action-btn delete"><?php echo finsec_icon('trash', 14); ?> <?php echo htmlspecialchars(t('api_delete_btn')[0]); ?></button>
                        </form>
                    </td>
                </tr>
                <?php endif; ?>
                <?php foreach ($keys as $k): $revoked = !empty($k['revoked_at']); ?>
                <tr<?php echo $revoked ? ' class="api-key-revoked"' : ''; ?>>
                    <td><strong><?php echo htmlspecialchars((string)$k['label']); ?></strong></td>
                    <td class="mono"><?php echo htmlspecialchars((string)$k['key_prefix']); ?></td>
                    <td class="mono"><?php echo htmlspecialchars((string)$k['created_at']); ?></td>
                    <td class="mono"><?php echo !empty($k['last_used_at']) ? htmlspecialchars((string)$k['last_used_at']) : htmlspecialchars(t('api_never_used_key')[0]); ?></td>
                    <td>
                        <?php if ($revoked): ?>
                            <span class="badge draft"><?php echo htmlspecialchars(t('api_state_revoked')[0]); ?></span>
                        <?php else: ?>
                            <span class="badge published"><?php echo htmlspecialchars(t('api_state_active')[0]); ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($revoked): ?>
                        <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars(t('api_confirm_delete_key')[0], ENT_QUOTES); ?>');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="api_action" value="delete">
                            <input type="hidden" name="key_id" value="<?php echo (int)$k['id']; ?>">
                            <button type="submit" class="action-btn delete"><?php echo finsec_icon('trash', 14); ?> <?php echo htmlspecialchars(t('api_delete_btn')[0]); ?></button>
                        </form>
                        <?php else: ?>
                        <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars(t('api_confirm_revoke_key')[0], ENT_QUOTES); ?>');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="api_action" value="revoke">
                            <input type="hidden" name="key_id" value="<?php echo (int)$k['id']; ?>">
                            <button type="submit" class="action-btn delete"><?php echo finsec_icon('ban', 14); ?> <?php echo htmlspecialchars(t('api_revoke_btn')[0]); ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h3><?php echo finsec_icon('shield', 16); ?> <?php echo htmlspecialchars(t('oauth_clients_title')[0]); ?></h3>
    <p class="help-text" style="margin-bottom:12px;"><?php echo htmlspecialchars(t('oauth_clients_help')[0]); ?></p>

    <form method="POST" action="" class="oauth-client-form">
        <?php echo csrfField(); ?>
        <div class="admin-form-group">
            <label for="oauth_name"><?php echo htmlspecialchars(t('oauth_client_name')[0]); ?></label>
            <input type="text" id="oauth_name" name="oauth_name" maxlength="80" placeholder="Mi aplicación">
        </div>
        <div class="admin-form-group">
            <label for="oauth_redirect_uris"><?php echo htmlspecialchars(t('oauth_client_redirects')[0]); ?></label>
            <textarea id="oauth_redirect_uris" name="oauth_redirect_uris" rows="3" class="mono" placeholder="https://app.example.com/callback"></textarea>
            <p class="help-text" style="margin:4px 0 0;"><?php echo htmlspecialchars(t('oauth_client_redirects_help')[0]); ?></p>
        </div>
        <div class="admin-form-group">
            <label><?php echo htmlspecialchars(t('oauth_client_scopes')[0]); ?></label>
            <div class="oauth-scope-grid">
                <?php foreach (m4_oauth_scopes() as $sc): ?>
                <label class="oauth-scope"><input type="checkbox" name="oauth_scopes[]" value="<?php echo htmlspecialchars($sc); ?>"> <span class="mono"><?php echo htmlspecialchars($sc); ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="submit" name="api_action" value="oauth_client_create" class="btn-primary"><?php echo finsec_icon('plus', 15); ?> <?php echo htmlspecialchars(t('oauth_client_create')[0]); ?></button>
    </form>

    <?php if (empty($oauthClients)): ?>
        <p class="help-text" style="margin-top:16px;"><?php echo htmlspecialchars(t('oauth_no_clients')[0]); ?></p>
    <?php else: ?>
    <div class="admin-table-container" style="margin-top:16px;">
        <table class="admin-table">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('oauth_client_col_name')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('oauth_client_col_id')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('oauth_client_col_redirects')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('oauth_client_col_scopes')[0]); ?></th>
                    <th class="col-actions"><?php echo htmlspecialchars(t('tbl_col_actions')[0]); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($oauthClients as $c): $clientUris = json_decode((string)$c['redirect_uris'], true) ?: []; ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars((string)$c['name']); ?></strong></td>
                    <td class="mono"><?php echo htmlspecialchars((string)$c['client_id']); ?></td>
                    <td class="mono oauth-cell-clip" title="<?php echo htmlspecialchars(implode(' ', $clientUris)); ?>"><?php echo htmlspecialchars(implode(' ', $clientUris)); ?></td>
                    <td class="mono"><?php echo htmlspecialchars((string)$c['scopes']); ?></td>
                    <td>
                        <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars(t('oauth_confirm_client_delete')[0], ENT_QUOTES); ?>');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="api_action" value="oauth_client_delete">
                            <input type="hidden" name="client_row_id" value="<?php echo (int)$c['id']; ?>">
                            <button type="submit" class="action-btn delete"><?php echo finsec_icon('trash', 14); ?> <?php echo htmlspecialchars(t('oauth_client_delete')[0]); ?></button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h3><?php echo finsec_icon('history', 16); ?> <?php echo htmlspecialchars(t('oauth_auth_title')[0]); ?></h3>
    <p class="help-text" style="margin-bottom:12px;"><?php echo htmlspecialchars(t('oauth_auth_help')[0]); ?></p>

    <?php if (empty($oauthAuthorizations)): ?>
        <p class="help-text"><?php echo htmlspecialchars(t('oauth_no_auths')[0]); ?></p>
    <?php else: ?>
    <div class="admin-table-container">
        <table class="admin-table">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(t('oauth_auth_col_client')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('oauth_auth_col_user')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('oauth_auth_col_scope')[0]); ?></th>
                    <th><?php echo htmlspecialchars(t('oauth_auth_col_created')[0]); ?></th>
                    <th class="col-actions"><?php echo htmlspecialchars(t('tbl_col_actions')[0]); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($oauthAuthorizations as $a): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars((string)($a['client_name'] ?: $a['client_id'])); ?></strong></td>
                    <td><?php echo htmlspecialchars((string)$a['user']); ?></td>
                    <td class="mono"><?php echo htmlspecialchars((string)$a['scope']); ?></td>
                    <td class="mono"><?php echo htmlspecialchars((string)$a['created_at']); ?></td>
                    <td>
                        <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars(t('oauth_confirm_auth_revoke')[0], ENT_QUOTES); ?>');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="api_action" value="oauth_revoke_auth">
                            <input type="hidden" name="auth_id" value="<?php echo (int)$a['id']; ?>">
                            <button type="submit" class="action-btn delete"><?php echo finsec_icon('ban', 14); ?> <?php echo htmlspecialchars(t('oauth_auth_revoke')[0]); ?></button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h3><?php echo finsec_icon('code', 16); ?> <?php echo htmlspecialchars(t('api_docs_title')[0]); ?></h3>
    <p class="help-text" style="margin-bottom:10px;"><?php echo htmlspecialchars(t('api_docs_help')[0]); ?></p>
    <pre class="api-doc">GET /api/v1/ping
POST /api/v1/posts
POST /api/v1/posts/{id}/publish
GET /api/v1/posts/by-external-id/{external_id}
PATCH /api/v1/posts/{id}

Authorization: Bearer m4_live_...
X-M4-Timestamp: &lt;unix segundos&gt;
X-M4-Nonce: &lt;único por petición&gt;
X-M4-Signature: sha256=&lt;hex&gt;

HMAC-SHA256( MÉTODO + "\n" + RUTA + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + SHA256(cuerpo_crudo) )

O OAuth 2.0:
Authorization: Bearer &lt;access_token&gt;</pre>
</div>

<?php
$apiSettingsJs = <<<'JS'
    function copyApiValue(id) {
        var el = document.getElementById(id);
        if (!el) return;
        var text = el.textContent;
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text);
            return;
        }
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', 'readonly');
        ta.style.position = 'absolute';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
    }
JS;
adminLayoutFooter($apiSettingsJs);
