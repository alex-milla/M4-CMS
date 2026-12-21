<?php
// Panel de gestion de publicaciones
include_once __DIR__ . '/../helpers/auth.php';
m4_session_start();
requireAdmin();

include_once '../config.php';
include_once '../helpers/theme.php';
include_once '../helpers/i18n.php';
include_once '../helpers/icons.php';
include_once __DIR__ . '/../helpers/csrf.php';
include_once __DIR__ . '/../helpers/admin_layout.php';

// Cadenas de traduccion
list($page_title, )        = t('page_manage_posts_title');
list($manage_posts, )      = t('admin_manage_posts');
list($btn_new_post, )      = t('btn_new_post');
list($nav_site, )          = t('nav_go_to_site');
list($nav_logout, )        = t('nav_logout');
list($post_deleted_msg, )  = t('post_deleted_msg');
list($post_bulk_deleted_msg, ) = t('post_bulk_deleted_msg');
list($tbl_col_title, )     = t('tbl_col_title');
list($tbl_col_date, )      = t('tbl_col_date');
list($tbl_col_actions, )   = t('tbl_col_actions');
list($tbl_col_id, )        = t('tbl_col_id');
list($tbl_col_select, )    = t('tbl_col_select');
list($btn_edit, )          = t('btn_edit');
list($btn_view, )          = t('btn_view');
list($btn_delete, )        = t('btn_delete');
list($no_posts_msg, )      = t('no_posts_msg');
list($confirm_delete, )    = t('confirm_delete_post');
list($confirm_bulk, )      = t('confirm_bulk_delete');
list($lbl_select_all, )    = t('btn_select_all');
list($btn_delete_sel, )    = t('btn_delete_selected');
list($nav_logs, )          = t('nav_logs');
list($nav_settings, )      = t('admin_settings');
list($nav_update, )        = t('nav_update');
list($sys_section, )       = t('admin_system_section');
list($nav_dashboard, )     = t('admin_dashboard_title');
list($_lbl_lang, )         = t('lbl_lang');
list($theme_lbl, )         = t('admin_theme_label');
list($tbl_col_status, )    = t('tbl_col_status');
list($tbl_col_category, )  = t('tbl_col_category');
list($lbl_published, )     = t('lbl_published');
list($lbl_draft, )          = t('lbl_draft');
list($lbl_no_cat, )        = t('lbl_no_category');
list($btn_publish, )       = t('btn_publish_post');
list($post_published_msg, ) = t('post_published_msg');
list($lbl_scheduled, )     = t('lbl_scheduled');
list($nav_widgets, )   = t('nav_widgets');
list($lbl_pinned, )        = t('lbl_pinned');
list($pinned_badge, )      = t('pinned_badge');
list($btn_pin, )           = t('btn_pin');
list($btn_unpin, )         = t('btn_unpin');
list($btn_move_up, )       = t('btn_move_up');
list($btn_move_down, )     = t('btn_move_down');
list($post_pinned_msg, )   = t('post_pinned_msg');
list($post_unpinned_msg, ) = t('post_unpinned_msg');
list($post_pin_order_msg, ) = t('post_pin_order_msg');
list($err_pin_limit, )     = t('err_pin_limit');
list($confirm_unpin, )     = t('confirm_unpin');
list($filter_all, )        = t('filter_all');
list($bulk_selected, )     = t('bulk_selected');
$lang = $_SESSION['lang'] ?? 'es';

// Theme (FinSec claro/oscuro) — initTheme persiste en DB + sesión
$theme = initTheme();
$themeToggle = ($theme === 'finsec-dark') ? 'finsec' : 'finsec-dark';
$class = 'theme-' . htmlspecialchars($theme);

createTable();

// CSRF: toda escritura admin pasa por POST con token de sesión
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrfValidate()) {
    http_response_code(403);
    exit('Invalid CSRF token');
}

// Eliminar publicacion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    $id = (int)$_POST['delete_id'];
    $post = getPostById($id);
    deletePost($id);
    logAdminEvent('post_deleted', $post['title'] ?? "id=$id");
    header('Location: posts.php?deleted=1');
    exit;
}

// Publicar borrador rapidamente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['publish_id'])) {
    $id = (int)$_POST['publish_id'];
    $post = getPostById($id);
    if ($post && ($post['status'] ?? '') === 'draft') {
        updatePost($id, $post['title'], $post['content'], 'published', $post['slug'] ?? '', $post['category'] ?? '');
        logAdminEvent('post_published', $post['title'] ?? "id=$id");
    }
    header('Location: posts.php?published=1');
    exit;
}

// Anclar una publicacion (maximo 3)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pin_id'])) {
    $id = (int)$_POST['pin_id'];
    $post = getPostById($id);
    if ($post && pinPost($id)) {
        logAdminEvent('post_pinned', $post['title'] ?? "id=$id");
        header('Location: posts.php?pinned=1');
    } else {
        header('Location: posts.php?pin_limit=1');
    }
    exit;
}

// Desanclar una publicacion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unpin_id'])) {
    $id = (int)$_POST['unpin_id'];
    $post = getPostById($id);
    if ($post) {
        unpinPost($id);
        logAdminEvent('post_unpinned', $post['title'] ?? "id=$id");
    }
    header('Location: posts.php?unpinned=1');
    exit;
}

// Reordenar anclados: subir (up) o bajar (down)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['move_id'], $_POST['dir'])) {
    $id = (int)$_POST['move_id'];
    $dir = ($_POST['dir'] === 'down') ? 1 : -1;
    $post = getPostById($id);
    if ($post && movePinnedPost($id, $dir)) {
        logAdminEvent('post_pin_reordered', $post['title'] ?? "id=$id");
        header('Location: posts.php?pin_moved=1');
    } else {
        header('Location: posts.php?pin_moved=0');
    }
    exit;
}

// Eliminar publicaciones masivas
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete'])) {
    $selected = $_POST['selected_posts'] ?? [];
    if (!empty($selected)) {
        foreach ($selected as $id) {
            deletePost((int)$id);
        }
        logAdminEvent('post_deleted', 'bulk: ' . count($selected) . ' posts');
        header('Location: posts.php?bulk_deleted=1');
        exit;
    }
}

// Filtro por estado (lista blanca) y paginación: 15 posts por página en admin
$statusFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'published', 'draft', 'scheduled'], true)) $statusFilter = 'all';
$perPage = 15;
$currentPage = max(1, (int)($_GET['page'] ?? 1));
$offset = ($currentPage - 1) * $perPage;
$posts = getAllPostsPaginatedFiltered($statusFilter, $perPage, $offset);
$totalPosts = countAllPostsFiltered($statusFilter);
$totalPages = max(1, (int)ceil($totalPosts / $perPage));
$stateCounts = countPostsByState();
$pinnedCount = countPinnedPosts();
$filterUrl = function ($status, $page = null) {
    $q = ['status' => $status];
    if ($page !== null && $page > 1) $q['page'] = $page;
    return '?' . http_build_query($q);
};

// Safe truncation (works without mbstring)
$truncFunc = function_exists('mb_substr') ? 'mb_substr' : 'substr';
$lenFunc = function_exists('mb_strlen') ? 'mb_strlen' : 'strlen';
?>
<?php adminLayoutHead([
    'title'  => $page_title,
    'logo'   => $manage_posts,
    'active' => 'posts',
    'theme'  => $theme,
]); ?>
            <div class="admin-toolbar">
                <div class="admin-filters">
                    <?php
                    $filters = [
                        'all'       => $filter_all,
                        'published' => $lbl_published,
                        'draft'     => $lbl_draft,
                        'scheduled' => $lbl_scheduled,
                    ];
                    foreach ($filters as $fKey => $fLabel): ?>
                        <a class="filter-tab<?php echo $statusFilter === $fKey ? ' active' : ''; ?>" href="<?php echo htmlspecialchars($filterUrl($fKey)); ?>">
                            <?php echo htmlspecialchars($fLabel); ?>
                            <span class="filter-count"><?php echo (int)($stateCounts[$fKey] ?? 0); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php
            $toastType = 'success';
            $toastMsg = null;
            if (isset($_GET['deleted']) && $_GET['deleted'] == 1) {
                $toastMsg = $post_deleted_msg;
            } elseif (isset($_GET['bulk_deleted']) && $_GET['bulk_deleted'] == 1) {
                $toastMsg = $post_bulk_deleted_msg;
            } elseif (isset($_GET['published']) && $_GET['published'] == 1) {
                $toastMsg = $post_published_msg;
            } elseif (isset($_GET['pinned']) && $_GET['pinned'] == 1) {
                $toastMsg = $post_pinned_msg;
            } elseif (isset($_GET['unpinned']) && $_GET['unpinned'] == 1) {
                $toastMsg = $post_unpinned_msg;
            } elseif (isset($_GET['pin_moved']) && $_GET['pin_moved'] == 1) {
                $toastMsg = $post_pin_order_msg;
            } elseif (isset($_GET['pin_limit']) && $_GET['pin_limit'] == 1) {
                $toastMsg = $err_pin_limit;
                $toastType = 'error';
            }
            if ($toastMsg):
                $toastClass = ($toastType === 'error') ? 'error' : 'success';
                $toastIcon = ($toastType === 'error') ? 'alert' : 'check';
                echo '<div class="admin-toast ' . $toastClass . '" onclick="this.style.display=\'none\'">' . finsec_icon($toastIcon, 16) . ' ' . htmlspecialchars($toastMsg) . '</div>';
            endif;
            ?>

            <?php if (!empty($posts)): ?>
                <div class="admin-table-container posts-table-container">
                    <table class="admin-table posts-table">
                        <thead>
                            <tr>
                                <th class="col-check"><input type="checkbox" id="selectAllBox" onchange="toggleSelectAll(this.checked)" aria-label="<?php echo htmlspecialchars($tbl_col_select); ?>"></th>
                                <th class="col-title"><?php echo htmlspecialchars($tbl_col_title); ?></th>
                                <th class="col-status"><?php echo htmlspecialchars($tbl_col_status); ?></th>
                                <th class="col-date"><?php echo htmlspecialchars($tbl_col_date); ?></th>
                                <th class="col-actions"><?php echo htmlspecialchars($tbl_col_actions); ?></th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($posts as $post): ?>
                            <?php
                            $st = $post['status'] ?? 'published';
                            $isScheduled = strcmp($post['created_at'], nowLocalString()) > 0;
                            $stateKey = $st === 'draft' ? 'draft' : ($isScheduled ? 'scheduled' : 'published');
                            $stateLabel = $st === 'draft' ? $lbl_draft : ($isScheduled ? $lbl_scheduled : $lbl_published);
                            $pinOrder = (int)($post['pinned_order'] ?? 0);
                            ?>
                            <tr>
                                <td class="col-check"><input type="checkbox" name="selected_posts[]" value="<?php echo (int)$post['id']; ?>" form="bulkForm" onchange="updateBulk()"></td>
                                <td class="col-title">
                                    <div class="post-cell">
                                        <div class="post-cell-title-row">
                                            <?php if ($pinOrder > 0): ?>
                                            <span class="pin-flag" title="<?php echo htmlspecialchars($pinned_badge); ?>"><?php echo finsec_icon('pin', 12); ?></span>
                                            <?php endif; ?>
                                            <a class="post-cell-title" href="edit-post.php?id=<?php echo (int)$post['id']; ?>"><?php echo htmlspecialchars($truncFunc($post['title'], 0, 60)); ?><?php echo $lenFunc($post['title']) > 60 ? '…' : ''; ?></a>
                                        </div>
                                        <span class="post-cell-meta">
                                            <?php if (!empty($post['slug'])): ?>/<?php echo htmlspecialchars($post['slug']); ?><?php endif; ?>
                                            <?php if (!empty($post['category'])): ?><span class="dot-sep">·</span><?php echo htmlspecialchars($post['category']); ?><?php endif; ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="col-status">
                                    <span class="status-pill <?php echo $stateKey; ?>"><span class="status-dot"></span><?php echo htmlspecialchars($stateLabel); ?></span>
                                </td>
                                <td class="mono post-date col-date"><?php echo htmlspecialchars($post['created_at']); ?></td>
                                <td class="col-actions">
                                    <div class="row-actions">
                                        <?php if ($pinOrder > 0): ?>
                                            <?php if ($pinOrder > 1): ?>
                                            <form method="POST" action="" class="inline-form">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="move_id" value="<?php echo (int)$post['id']; ?>">
                                                <input type="hidden" name="dir" value="up">
                                                <button type="submit" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_move_up); ?>" aria-label="<?php echo htmlspecialchars($btn_move_up); ?>"><?php echo finsec_icon('arrow-up', 14); ?></button>
                                            </form>
                                            <?php endif; ?>
                                            <?php if ($pinOrder < $pinnedCount): ?>
                                            <form method="POST" action="" class="inline-form">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="move_id" value="<?php echo (int)$post['id']; ?>">
                                                <input type="hidden" name="dir" value="down">
                                                <button type="submit" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_move_down); ?>" aria-label="<?php echo htmlspecialchars($btn_move_down); ?>"><?php echo finsec_icon('arrow-down', 14); ?></button>
                                            </form>
                                            <?php endif; ?>
                                            <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars($confirm_unpin, ENT_QUOTES); ?>');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="unpin_id" value="<?php echo (int)$post['id']; ?>">
                                                <button type="submit" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_unpin); ?>" aria-label="<?php echo htmlspecialchars($btn_unpin); ?>"><?php echo finsec_icon('pin', 14); ?></button>
                                            </form>
                                        <?php else: ?>
                                            <form method="POST" action="" class="inline-form">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="pin_id" value="<?php echo (int)$post['id']; ?>">
                                                <button type="submit" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_pin); ?>" aria-label="<?php echo htmlspecialchars($btn_pin); ?>"><?php echo finsec_icon('pin', 14); ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($st === 'draft'): ?>
                                        <form method="POST" action="" class="inline-form">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="publish_id" value="<?php echo (int)$post['id']; ?>">
                                            <button type="submit" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_publish); ?>" aria-label="<?php echo htmlspecialchars($btn_publish); ?>"><?php echo finsec_icon('eye', 14); ?></button>
                                        </form>
                                        <?php endif; ?>
                                        <a href="<?php echo htmlspecialchars(postUrl($post['slug'] ?? $post['id'])); ?>" target="_blank" rel="noopener noreferrer" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_view); ?>" aria-label="<?php echo htmlspecialchars($btn_view); ?>"><?php echo finsec_icon('external-link', 14); ?></a>
                                        <a href="edit-post.php?id=<?php echo (int)$post['id']; ?>" class="action-btn icon-only" title="<?php echo htmlspecialchars($btn_edit); ?>" aria-label="<?php echo htmlspecialchars($btn_edit); ?>"><?php echo finsec_icon('pencil', 14); ?></a>
                                        <form method="POST" action="" class="inline-form" onsubmit="return confirm('<?php echo htmlspecialchars($confirm_delete, ENT_QUOTES); ?>');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="delete_id" value="<?php echo (int)$post['id']; ?>">
                                            <button type="submit" class="action-btn icon-only delete" title="<?php echo htmlspecialchars($btn_delete); ?>" aria-label="<?php echo htmlspecialchars($btn_delete); ?>"><?php echo finsec_icon('trash', 14); ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <form method="POST" action="" id="bulkForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="bulk_delete" value="1">
                <div class="admin-bulk-actions is-hidden" id="bulkBar">
                    <span class="bulk-info"><strong id="bulkCount">0</strong> <?php echo htmlspecialchars($bulk_selected); ?></span>
                    <button type="submit" id="bulkDeleteBtn" class="btn-danger" disabled onclick="return confirm('<?php echo htmlspecialchars($confirm_bulk, ENT_QUOTES); ?>');"><?php echo finsec_icon('trash', 14); ?> <?php echo htmlspecialchars($btn_delete_sel); ?></button>
                </div>
            </form>
            <?php else: ?>
            <div class="admin-table-container">
                <div class="admin-empty">
                    <?php echo finsec_icon('posts', 32); ?>
                    <p><?php echo htmlspecialchars($no_posts_msg); ?></p>
                    <a class="btn-primary admin-empty-cta" href="new-post.php"><?php echo finsec_icon('pen', 15); ?> <?php echo htmlspecialchars($btn_new_post); ?></a>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($totalPages > 1): ?>
            <div class="admin-pagination">
                <?php if ($currentPage > 1): ?>
                    <a href="<?php echo htmlspecialchars($filterUrl($statusFilter, $currentPage - 1)); ?>"><?php echo finsec_icon('chevron-left', 14); ?> <?php echo t('btn_prev')[0]; ?></a>
                <?php endif; ?>
                <span><?php echo t('lbl_page')[0]; ?> <?php echo $currentPage; ?> <?php echo t('lbl_of')[0]; ?> <?php echo $totalPages; ?></span>
                <?php if ($currentPage < $totalPages): ?>
                    <a href="<?php echo htmlspecialchars($filterUrl($statusFilter, $currentPage + 1)); ?>"><?php echo t('btn_next')[0]; ?> <?php echo finsec_icon('chevron-right', 14); ?></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
<?php
$postListJs = <<<'JS'
    function updateBulk() {
        var checkboxes = document.querySelectorAll('input[name="selected_posts[]"]');
        var count = 0;
        for (var i = 0; i < checkboxes.length; i++) {
            if (checkboxes[i].checked) count++;
        }
        var bar = document.getElementById('bulkBar');
        if (bar) bar.classList.toggle('is-hidden', count === 0);
        var counter = document.getElementById('bulkCount');
        if (counter) counter.textContent = count;
        var btn = document.getElementById('bulkDeleteBtn');
        if (btn) btn.disabled = count === 0;
        var all = document.getElementById('selectAllBox');
        if (all) all.checked = checkboxes.length > 0 && count === checkboxes.length;
    }
    function toggleSelectAll(checked) {
        var checkboxes = document.querySelectorAll('input[name="selected_posts[]"]');
        for (var i = 0; i < checkboxes.length; i++) {
            checkboxes[i].checked = checked;
        }
        updateBulk();
    }
JS;
adminLayoutFooter($postListJs);
?>
