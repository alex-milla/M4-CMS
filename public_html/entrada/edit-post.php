<?php
// Editar una publicación desde el panel de administración.
// Misma lógica que la antigua edit.php de la raíz, pero con el layout del
// panel (sidebar + cabecera) para no salir visualmente del modo admin.
include_once __DIR__ . '/../helpers/auth.php';
m4_session_start();
requireAdmin();

include_once __DIR__ . '/../config.php';
include_once __DIR__ . '/../db/functions.php';
include_once __DIR__ . '/../helpers/theme.php';
include_once __DIR__ . '/../helpers/i18n.php';
include_once __DIR__ . '/../helpers/icons.php';
include_once __DIR__ . '/../helpers/csrf.php';
include_once __DIR__ . '/../helpers/admin_layout.php';

createTable();

$theme = initTheme();
$lang  = $_SESSION['lang'] ?? 'es';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    header('Location: posts.php');
    exit;
}

$post = getPostById($id);
if (!$post) {
    header('Location: posts.php');
    exit;
}

$error = null;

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
        header('Location: posts.php?updated=1');
        exit;
    }
    $error = t('err_missing_fields')[0];
}

$categories = getCategories();
$usedTags = getUsedTags();

adminLayoutHead([
    'title'  => t('nav_edit_post')[0],
    'h1'     => t('nav_edit_post')[0],
    'active' => 'posts',
    'theme'  => $theme,
    'wide'   => true,
]);
?>
<?php if ($error !== null): ?>
<div class="msg-banner error">
    <?php echo finsec_icon('alert', 16); ?>
    <span><?php echo htmlspecialchars($error); ?></span>
</div>
<?php endif; ?>

<form method="POST" action="" class="editor-form">
    <?php echo csrfField(); ?>

    <div class="editor-grid">
        <div class="editor-main">
            <div class="admin-card editor-card">
                <input type="text" id="title" name="title" class="editor-title"
                       placeholder="<?php echo htmlspecialchars(t('field_title_ph')[0]); ?>"
                       value="<?php echo htmlspecialchars($post['title']); ?>" required>
                <div class="editor-permalink" id="permalinkPreview">/<?php echo htmlspecialchars($post['slug'] ?? ''); ?></div>

                <textarea id="content" name="content" class="editor-content" rows="18"
                          placeholder="<?php echo htmlspecialchars(t('field_content_ph')[0]); ?>" required><?php echo htmlspecialchars($post['content']); ?></textarea>

                <div class="editor-content-tools">
                    <button type="button" class="btn-link" onclick="insertCodeBlock()">
                        <?php echo finsec_icon('code', 14); ?> <?php echo htmlspecialchars(t('editor_insert_code')[0]); ?>
                    </button>
                    <span class="editor-hint"><?php echo htmlspecialchars(t('help_post_code')[0]); ?></span>
                </div>
            </div>
        </div>

        <aside class="editor-side">
            <div class="admin-card">
                <h3><?php echo finsec_icon('check', 16); ?> <?php echo htmlspecialchars(t('editor_publish_box')[0]); ?></h3>

                <div class="admin-form-group">
                    <label for="status"><?php echo htmlspecialchars(t('lbl_status')[0]); ?></label>
                    <select id="status" name="status">
                        <option value="published"<?php echo ($post['status'] ?? 'published') === 'published' ? ' selected' : ''; ?>><?php echo htmlspecialchars(t('lbl_published')[0]); ?></option>
                        <option value="draft"<?php echo ($post['status'] ?? '') === 'draft' ? ' selected' : ''; ?>><?php echo htmlspecialchars(t('lbl_draft')[0]); ?></option>
                    </select>
                </div>

                <div class="admin-form-group">
                    <label for="created_at"><?php echo htmlspecialchars(t('lbl_publish_date')[0]); ?></label>
                    <input type="datetime-local" id="created_at" name="created_at" value="<?php echo htmlspecialchars(substr(str_replace(' ', 'T', $post['created_at'] ?? ''), 0, 16)); ?>">
                    <p class="help-text" style="margin:6px 0 0;font-size:0.75rem;"><?php echo htmlspecialchars(t('help_publish_date')[0]); ?></p>
                </div>

                <button type="submit" class="btn-primary editor-submit"><?php echo finsec_icon('check', 16); ?> <?php echo htmlspecialchars(t('btn_update_post')[0]); ?></button>
            </div>

            <div class="admin-card">
                <h3><?php echo finsec_icon('tag', 16); ?> <?php echo htmlspecialchars(t('editor_organize_box')[0]); ?></h3>

                <div class="admin-form-group">
                    <label for="slug"><?php echo htmlspecialchars(t('lbl_slug')[0]); ?></label>
                    <input type="text" id="slug" name="slug" class="mono" placeholder="<?php echo htmlspecialchars(t('ph_slug')[0]); ?>" value="<?php echo htmlspecialchars($post['slug'] ?? ''); ?>">
                </div>

                <div class="admin-form-group">
                    <label for="category"><?php echo htmlspecialchars(t('lbl_category')[0]); ?></label>
                    <input type="text" id="category" name="category" placeholder="<?php echo htmlspecialchars(t('ph_category')[0]); ?>" list="category-list" value="<?php echo htmlspecialchars($post['category'] ?? ''); ?>">
                    <datalist id="category-list">
                        <?php foreach ($categories as $cat): ?><option value="<?php echo htmlspecialchars($cat); ?>"><?php endforeach; ?>
                    </datalist>
                </div>

                <div class="admin-form-group" style="margin-bottom:0;">
                    <label for="tags"><?php echo htmlspecialchars(t('lbl_tags')[0]); ?></label>
                    <input type="text" id="tags" name="tags" placeholder="<?php echo htmlspecialchars(t('ph_tags')[0]); ?>" list="tags-list" value="<?php echo htmlspecialchars($post['tags'] ?? ''); ?>">
                    <datalist id="tags-list">
                        <?php foreach ($usedTags as $tg): ?><option value="<?php echo htmlspecialchars($tg); ?>"><?php endforeach; ?>
                    </datalist>
                </div>
            </div>
        </aside>
    </div>
</form>
<?php
$editorJs = <<<'JS'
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
    (function () {
        var title = document.getElementById('title');
        var slug = document.getElementById('slug');
        var preview = document.getElementById('permalinkPreview');
        function refresh() {
            if (!preview) return;
            var value = (slug && slug.value) ? slug.value : (title ? title.value : '');
            value = value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
            preview.textContent = '/' + (value || 'slug-del-post');
        }
        if (title) title.addEventListener('input', refresh);
        if (slug) slug.addEventListener('input', refresh);
        refresh();
    })();
JS;
adminLayoutFooter($editorJs);
