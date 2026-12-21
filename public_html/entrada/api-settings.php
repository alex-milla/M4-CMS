<?php
// API de publicación remota: estado y gestión de credenciales.
// Solo con sesión de admin + CSRF. Nunca guarda ni muestra secretos ya usados:
// la clave y el secreto recién generados se enseñan una única vez.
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
$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidate()) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
    $action = (string)($_POST['api_action'] ?? '');

    if ($action === 'generate' || $action === 'rotate') {
        $key = m4_api_generate_key();
        $secret = m4_api_generate_secret();
        $generated = ['key' => $key, 'secret' => $secret];
        if (m4_api_env_write([
            'M4_API_KEY_HASH' => hash('sha256', $key),
            'M4_API_SIGNING_SECRET' => $secret,
        ])) {
            logAdminEvent($action === 'rotate' ? 'api_credentials_rotated' : 'api_credentials_generated', 'ok');
            $message = t('api_saved_ok')[0];
        } else {
            $error = t('api_write_error')[0];
        }
    } elseif ($action === 'revoke') {
        if (m4_api_env_write(['M4_API_KEY_HASH' => null, 'M4_API_SIGNING_SECRET' => null])) {
            logAdminEvent('api_credentials_revoked', 'ok');
            $message = t('api_revoked_ok')[0];
        } else {
            $error = t('api_write_error')[0];
        }
    }
}

$configured = m4_api_configured();
$envPath = m4_api_env_path();
$envWritable = is_file($envPath) ? is_writable($envPath) : is_writable(dirname($envPath));
$lastUse = m4_api_last_use();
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

    <?php if ($error !== null): ?>
    <p class="api-secret-help"><?php echo htmlspecialchars(t('api_manual_hint')[0]); ?></p>
    <pre class="api-doc">M4_API_KEY_HASH=<?php echo htmlspecialchars(hash('sha256', $generated['key'])); ?>

M4_API_SIGNING_SECRET=<?php echo htmlspecialchars($generated['secret']); ?></pre>
    <?php endif; ?>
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
            <span class="sys-label"><?php echo htmlspecialchars(t('api_last_use')[0]); ?></span>
            <span class="sys-value">
                <?php echo $lastUse
                    ? htmlspecialchars((string)$lastUse['created_at'] . ' · ' . (string)$lastUse['event'])
                    : htmlspecialchars(t('api_never_used')[0]); ?>
            </span>
        </div>
        <div class="sys-row">
            <span class="sys-label">.env</span>
            <span class="sys-value"><?php echo htmlspecialchars($envWritable ? t('api_env_writable')[0] : t('api_env_not_writable')[0]); ?></span>
        </div>
    </div>

    <p class="help-text" style="margin-top:12px;"><?php echo htmlspecialchars(t('api_status_help')[0]); ?></p>

    <form method="POST" action="" class="api-actions">
        <?php echo csrfField(); ?>
        <?php if ($configured): ?>
            <button type="submit" name="api_action" value="rotate" class="btn"
                onclick="return confirm('<?php echo htmlspecialchars(t('api_confirm_rotate')[0], ENT_QUOTES); ?>');">
                <?php echo finsec_icon('refresh', 15); ?> <?php echo htmlspecialchars(t('api_rotate')[0]); ?>
            </button>
            <button type="submit" name="api_action" value="revoke" class="btn-danger"
                onclick="return confirm('<?php echo htmlspecialchars(t('api_confirm_revoke')[0], ENT_QUOTES); ?>');">
                <?php echo finsec_icon('ban', 15); ?> <?php echo htmlspecialchars(t('api_revoke')[0]); ?>
            </button>
        <?php else: ?>
            <button type="submit" name="api_action" value="generate" class="btn-primary">
                <?php echo finsec_icon('plus', 15); ?> <?php echo htmlspecialchars(t('api_generate')[0]); ?>
            </button>
        <?php endif; ?>
    </form>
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
X-M4-Signature: sha256=&lt;hex&gt;

HMAC-SHA256( MÉTODO + "\n" + RUTA + "\n" + TIMESTAMP + "\n" + SHA256(cuerpo_crudo) )</pre>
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
