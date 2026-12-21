<?php
// Formulario para editar publicación existente
include_once 'config.php';
include_once 'db/functions.php';
include_once __DIR__ . '/helpers/session.php';
m4_session_start();
include_once 'helpers/theme.php';
include_once 'helpers/i18n.php';
include_once 'helpers/icons.php';
include_once __DIR__ . '/helpers/csrf.php';
include_once __DIR__ . '/helpers/auth.php';

// Theme (FinSec claro/oscuro) for admin session
if (isset($_POST['theme_setting']) && !empty($_POST['theme_setting'])) {
    $_SESSION['theme'] = normalizeTheme($_POST['theme_setting']);
    saveSetting('site_theme', $_SESSION['theme']);
} elseif (!isset($_SESSION['theme'])) {
    $_SESSION['theme'] = getSiteTheme();
}

$theme = normalizeTheme($_SESSION['theme']);
$lang  = $_SESSION['lang'] ?? 'es';

// Crear la tabla si no existe
createTable();

// Solo administradores autenticados pueden editar publicaciones.
requireAdmin(adminUrl('login.php'));

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    header('Location: index.php');
    exit;
}

$post = getPostById($id);

if (!$post) {
    header('Location: index.php');
    exit;
}

list($lbl_title_label, )     = t('field_title_label');
list($ph_title_val, )         = t('field_title_ph');
list($lbl_content_label, )   = t('field_content_label');
list($ph_content_val, )       = t('field_content_ph');
list($btn_update_post, )      = t('btn_update_post');
list($btn_back, )             = t('page_return');
list($cms_header, )           = t('page_m4_cms_header');
list($_footer_cms, )          = t('footer_cms');
list($_lbl_lang, )            = t('lbl_lang');
list($lbl_status, )           = t('lbl_status');
list($lbl_published, )        = t('lbl_published');
list($lbl_draft, )            = t('lbl_draft');
list($lbl_slug, )             = t('lbl_slug');
list($ph_slug, )              = t('ph_slug');
list($lbl_category, )         = t('lbl_category');
list($ph_category, )          = t('ph_category');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidate()) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
    $title = trim(html_entity_decode((string)($_POST['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $content = trim((string)($_POST['content'] ?? ''));
    $status = ($_POST['status'] ?? 'published') === 'draft' ? 'draft' : 'published';
    $slug = trim((string)($_POST['slug'] ?? ''));
    $category = trim((string)($_POST['category'] ?? ''));
    $tags = (string)($_POST['tags'] ?? '');
    $createdAt = normalizePublishDate($_POST['created_at'] ?? '');

    if (!empty($title) && !empty($content)) {
        updatePost($id, $title, $content, $status, $slug, $category, $tags, $createdAt);
        logAdminEvent('post_updated', $title);
        header('Location: index.php');
        exit;
    } else {
        list($err_missing_fields, ) = t('err_missing_fields');
        $error = $err_missing_fields;
    }
}
$categories = getCategories();
$usedTags = getUsedTags();
?>

<!DOCTYPE html>
<html lang="<?php echo $lang; ?>" data-theme="<?php echo htmlspecialchars($theme); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php list($edit_post_title_key, ) = t('nav_edit_post'); ?><title><?php echo htmlspecialchars($edit_post_title_key); ?></title>
    <link rel="stylesheet" href="assets/finsec.css">
    <style>
        .edit-container { max-width: 1480px; }
        .edit-grid { display: grid; grid-template-columns: minmax(0, 1fr) clamp(300px, 26vw, 360px); gap: 24px; align-items: start; }
        .edit-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-lg); padding: 20px; margin-bottom: 20px; }
        .edit-card h3 { font-size: 0.95rem; margin-bottom: 14px; color: var(--text-1); display: flex; align-items: center; gap: 6px; }
        .edit-form label { display: block; font-size: 0.8125rem; font-weight: 500; margin-bottom: 4px; color: var(--text-1); }
        .edit-form input, .edit-form select, .edit-form textarea { width: 100%; padding: 8px 12px; border: 1px solid var(--input-border); border-radius: var(--radius-md); background: var(--input-bg); color: var(--text-1); font-family: inherit; font-size: 0.875rem; }
        .edit-form input:focus, .edit-form select:focus, .edit-form textarea:focus { outline: none; border-color: transparent; box-shadow: 0 0 0 2px var(--brand-500); }
        .edit-form input.edit-title { font-size: 1.375rem; font-weight: 700; padding: 8px 0 12px; border: none; border-bottom: 1px solid var(--border); border-radius: 0; background: transparent; }
        .edit-form input.edit-title:focus { box-shadow: none; border-bottom-color: var(--brand-500); }
        .edit-permalink { font-family: var(--font-mono); font-size: 0.75rem; color: var(--text-3); margin: 8px 0 16px; }
        .edit-form textarea.edit-content { min-height: clamp(420px, 62vh, 880px); font-family: var(--font-mono); line-height: 1.6; }
        .edit-field { margin-bottom: 14px; }
        .edit-submit { width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 16px; border: none; border-radius: var(--radius-md); background: var(--brand-500); color: #ffffff; font-weight: 600; cursor: pointer; }
        .edit-submit:hover { background: var(--brand-600); }
        .edit-tools { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-top: 10px; }
        .edit-tool { padding: 6px 10px; border: 1px solid var(--border); border-radius: var(--radius-md); background: var(--surface); color: var(--text-1); font-size: 0.75rem; cursor: pointer; }
        .edit-tool:hover { background: var(--muted); }
        .edit-help { font-size: 0.75rem; color: var(--text-3); }
        @media (min-width: 1025px) { .edit-side { position: sticky; top: 16px; max-height: calc(100vh - 32px); overflow-y: auto; } }
        @media (max-width: 1024px) { .edit-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="<?php echo themeClass($theme); ?>">
    <div class="container edit-container">
        <header class="site-header">
            <div>
                <h1 class="site-title"><?php echo htmlspecialchars($cms_header); ?></h1>
            </div>
            <nav style="margin-bottom:0;">
                <a href="<?php echo htmlspecialchars(adminUrl('posts.php')); ?>"><?php echo finsec_icon('arrow-left', 14); ?> <?php echo htmlspecialchars($btn_back); ?></a>
            </nav>
        </header>

        <main>
            <?php list($edit_post_h2, ) = t('nav_edit_post'); ?><h2><?php echo htmlspecialchars($edit_post_h2); ?></h2>

            <?php if (isset($error)): ?>
                <div class="msg-banner error">
                    <?php echo finsec_icon('alert', 16); ?>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="" class="edit-form">
                <?php echo csrfField(); ?>
                <div class="edit-grid">
                    <div class="edit-main">
                        <div class="edit-card">
                            <input type="text" id="title" name="title" class="edit-title" placeholder="<?php echo htmlspecialchars($ph_title_val); ?>" value="<?php echo htmlspecialchars($post['title']); ?>" required>
                            <div class="edit-permalink" id="permalinkPreview">/<?php echo htmlspecialchars($post['slug'] ?? ''); ?></div>

                            <textarea id="content" name="content" class="edit-content" rows="18" placeholder="<?php echo htmlspecialchars($ph_content_val); ?>" required><?php echo htmlspecialchars($post['content']); ?></textarea>

                            <div class="edit-tools">
                                <button type="button" class="edit-tool" onclick="insertCodeBlock()"><?php echo finsec_icon('code', 14); ?> Insertar bloque de código</button>
                                <span class="edit-help"><?php echo htmlspecialchars(t('help_post_code')[0]); ?></span>
                            </div>
                        </div>
                    </div>

                    <aside class="edit-side">
                        <div class="edit-card">
                            <h3><?php echo finsec_icon('check', 16); ?> <?php echo htmlspecialchars(t('editor_publish_box')[0]); ?></h3>

                            <div class="edit-field">
                                <label for="status"><?php echo htmlspecialchars($lbl_status); ?></label>
                                <select id="status" name="status">
                                    <option value="published"<?php echo ($post['status'] ?? 'published') === 'published' ? ' selected' : ''; ?>><?php echo htmlspecialchars($lbl_published); ?></option>
                                    <option value="draft"<?php echo ($post['status'] ?? '') === 'draft' ? ' selected' : ''; ?>><?php echo htmlspecialchars($lbl_draft); ?></option>
                                </select>
                            </div>

                            <div class="edit-field">
                                <label for="created_at"><?php echo htmlspecialchars(t('lbl_publish_date')[0]); ?></label>
                                <input type="datetime-local" id="created_at" name="created_at" value="<?php echo htmlspecialchars(substr(str_replace(' ', 'T', $post['created_at'] ?? ''), 0, 16)); ?>">
                                <small class="edit-help"><?php echo htmlspecialchars(t('help_publish_date')[0]); ?></small>
                            </div>

                            <button type="submit" class="edit-submit"><?php echo finsec_icon('check', 16); ?> <?php echo htmlspecialchars($btn_update_post); ?></button>
                        </div>

                        <div class="edit-card">
                            <h3><?php echo finsec_icon('tag', 16); ?> <?php echo htmlspecialchars(t('editor_organize_box')[0]); ?></h3>

                            <div class="edit-field">
                                <label for="slug"><?php echo htmlspecialchars($lbl_slug); ?></label>
                                <input type="text" id="slug" name="slug" class="mono" placeholder="<?php echo htmlspecialchars($ph_slug); ?>" value="<?php echo htmlspecialchars($post['slug'] ?? ''); ?>">
                            </div>

                            <div class="edit-field">
                                <label for="category"><?php echo htmlspecialchars($lbl_category); ?></label>
                                <input type="text" id="category" name="category" placeholder="<?php echo htmlspecialchars($ph_category); ?>" list="category-list" value="<?php echo htmlspecialchars($post['category'] ?? ''); ?>">
                                <datalist id="category-list">
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo htmlspecialchars($cat); ?>">
                                    <?php endforeach; ?>
                                </datalist>
                            </div>

                            <div class="edit-field" style="margin-bottom:0;">
                                <label for="tags"><?php echo htmlspecialchars(t('lbl_tags')[0]); ?></label>
                                <input type="text" id="tags" name="tags" placeholder="<?php echo htmlspecialchars(t('ph_tags')[0]); ?>" list="tags-list" value="<?php echo htmlspecialchars($post['tags'] ?? ''); ?>">
                                <datalist id="tags-list">
                                    <?php foreach ($usedTags as $tg): ?>
                                        <option value="<?php echo htmlspecialchars($tg); ?>">
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                        </div>
                    </aside>
                </div>
            </form>
        </main>

        <footer>
            <p><?php echo htmlspecialchars($_footer_cms); ?></p>
        </footer>
    </div>
    <script>
    function insertCodeBlock() {
        var ta = document.getElementById('content');
        if (!ta) return;
        var start = ta.selectionStart || 0;
        var end = ta.selectionEnd || 0;
        var selected = ta.value.slice(start, end);
        var snippet = "[code]\n" + selected + (selected ? "\n" : "") + "[/code]";
        if (typeof ta.setRangeText === 'function') {
            ta.setRangeText(snippet, start, end, 'end');
        } else {
            ta.value = ta.value.slice(0, start) + snippet + ta.value.slice(end);
        }
        ta.focus();
    }
    </script>
</body>
</html>