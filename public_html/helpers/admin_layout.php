<?php
// Layout compartido del panel de administración (sidebar + cabecera).
// Evita duplicar ~120 líneas de estructura en cada página de `entrada/`.
include_once __DIR__ . '/session.php';
include_once __DIR__ . '/i18n.php';
include_once __DIR__ . '/icons.php';
include_once __DIR__ . '/csrf.php';
include_once __DIR__ . '/system.php';

// Cabecera + sidebar + apertura del contenedor principal.
// Opciones: title, logo, active (index|posts|widgets|settings|logs|update),
//           theme, user (nombre, muestra el chip), show_site_link,
//           logout_url, logout_confirm.
function adminLayoutHead(array $opts = []) {
    $title        = (string)($opts['title'] ?? '');
    $h1           = (string)($opts['h1'] ?? $title);
    $logo         = (string)($opts['logo'] ?? $title);
    $blogName     = function_exists('getSetting') ? (string)(getSetting('site_title') ?? '') : '';
    // t() devuelve [texto, idioma]: hay que quedarse con el texto
    if ($blogName === '') $blogName = (string)(t('page_m4_cms_header')[0] ?? 'M4 CMS');
    $active       = (string)($opts['active'] ?? '');
    $theme        = (string)($opts['theme'] ?? 'finsec');
    $themeToggle  = ($theme === 'finsec-dark') ? 'finsec' : 'finsec-dark';
    $user         = (string)($opts['user'] ?? ($_SESSION['admin_user'] ?? 'admin'));
    if ($user === '') $user = 'admin';
    $showSiteLink = $opts['show_site_link'] ?? true;
    $logoutUrl    = (string)($opts['logout_url'] ?? 'logout.php');
    $logoutConfirm = (bool)($opts['logout_confirm'] ?? false);
    $wide         = (bool)($opts['wide'] ?? false);
    $lang = $_SESSION['lang'] ?? 'es';

    list($nav_dashboard, ) = t('admin_dashboard_title');
    list($manage_posts, )  = t('admin_manage_posts');
    list($nav_settings, )  = t('admin_settings');
    list($nav_logs, )      = t('nav_logs');
    list($nav_stats, )     = t('nav_stats');
    list($nav_api, )       = t('nav_api');
    list($nav_widgets, )   = t('nav_widgets');
    list($btn_new_post, )  = t('btn_new_post');
    list($nav_update, )    = t('nav_update');
    list($sys_section, )   = t('admin_system_section');
    list($content_section, ) = t('admin_content_section');
    list($nav_site, )      = t('nav_go_to_site');
    list($nav_logout, )    = t('nav_logout');
    list($_lbl_lang, )     = t('lbl_lang');
    list($theme_lbl, )     = t('admin_theme_label');

    $act = function ($key) use ($active) {
        return $active === $key ? ' class="active"' : '';
    };
    ?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($lang); ?>" data-theme="<?php echo htmlspecialchars($theme); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($title); ?></title>
    <link rel="stylesheet" href="admin.css?v=<?php echo rawurlencode(app_version()); ?>">
</head>
<body class="theme-<?php echo htmlspecialchars($theme); ?>">
    <!-- Sidebar -->
    <aside class="admin-sidebar">
        <a class="logo" href="../index.php" title="<?php echo htmlspecialchars($nav_site); ?>">
            <span class="logo-mark"><?php echo finsec_icon('feather', 18); ?></span>
            <span><?php echo htmlspecialchars($blogName); ?></span>
        </a>
        <nav>
            <div class="admin-nav-section"><?php echo htmlspecialchars($content_section); ?></div>
            <a href="index.php"<?php echo $act('index'); ?>>
                <?php echo finsec_icon('layout', 18); ?>
                <span><?php echo htmlspecialchars($nav_dashboard); ?></span>
            </a>
            <a href="posts.php"<?php echo $act('posts'); ?>>
                <?php echo finsec_icon('posts', 18); ?>
                <span><?php echo htmlspecialchars($manage_posts); ?></span>
            </a>
            <a href="new-post.php"<?php echo $act('new'); ?>>
                <?php echo finsec_icon('pen', 18); ?>
                <span><?php echo htmlspecialchars($btn_new_post); ?></span>
            </a>
            <a href="widgets.php"<?php echo $act('widgets'); ?>>
                <?php echo finsec_icon('blocks', 18); ?>
                <span><?php echo htmlspecialchars($nav_widgets); ?></span>
            </a>

            <div class="admin-nav-section"><?php echo htmlspecialchars($sys_section); ?></div>
            <a href="stats.php"<?php echo $act('stats'); ?>>
                <?php echo finsec_icon('chart', 18); ?>
                <span><?php echo htmlspecialchars($nav_stats); ?></span>
            </a>
            <a href="logs.php"<?php echo $act('logs'); ?>>
                <?php echo finsec_icon('history', 18); ?>
                <span><?php echo htmlspecialchars($nav_logs); ?></span>
            </a>
            <a href="settings.php"<?php echo $act('settings'); ?>>
                <?php echo finsec_icon('settings', 18); ?>
                <span><?php echo htmlspecialchars($nav_settings); ?></span>
            </a>
            <a href="api-settings.php"<?php echo $act('api'); ?>>
                <?php echo finsec_icon('code', 18); ?>
                <span><?php echo htmlspecialchars($nav_api); ?></span>
            </a>
            <a href="update.php"<?php echo $act('update'); ?>>
                <?php echo finsec_icon('download', 18); ?>
                <span><?php echo htmlspecialchars($nav_update); ?></span>
            </a>
        </nav>

        <div class="admin-sidebar-footer">
            <div class="admin-user">
                <span class="user-avatar"><?php echo htmlspecialchars(strtoupper(substr($user, 0, 1))); ?></span>
                <span class="user-meta">
                    <strong><?php echo htmlspecialchars($user); ?></strong>
                    <span>admin</span>
                </span>
            </div>
            <a href="<?php echo htmlspecialchars($logoutUrl); ?>" class="admin-logout" title="<?php echo htmlspecialchars($nav_logout); ?>"<?php if ($logoutConfirm): ?> onclick="return confirm('<?php echo htmlspecialchars($nav_logout, ENT_QUOTES); ?>?');"<?php endif; ?>>
                <?php echo finsec_icon('logout', 18); ?>
            </a>
        </div>
    </aside>

    <!-- Overlay para mobile -->
    <div class="admin-sidebar-overlay"></div>

    <!-- Header -->
    <header class="admin-header">
        <div class="admin-header-left">
            <button class="admin-menu-toggle" onclick="toggleSidebar()" aria-label="Menu"><?php echo finsec_icon('menu', 20); ?></button>
            <div class="admin-header-titles">
                <span class="admin-breadcrumb">
                    <?php if ($active === 'index'): ?>
                        <?php echo htmlspecialchars($nav_dashboard); ?>
                    <?php else: ?>
                        <a href="index.php"><?php echo htmlspecialchars($nav_dashboard); ?></a>
                        <span aria-hidden="true">/</span>
                        <?php echo htmlspecialchars($title); ?>
                    <?php endif; ?>
                </span>
                <h1><?php echo htmlspecialchars($h1); ?></h1>
            </div>
        </div>
        <div class="admin-header-right">
            <a href="new-post.php" class="btn-primary admin-header-cta">
                <?php echo finsec_icon('pen', 15); ?>
                <span><?php echo htmlspecialchars($btn_new_post); ?></span>
            </a>
            <?php if ($showSiteLink): ?>
            <a href="../index.php" class="icon-btn" title="<?php echo htmlspecialchars($nav_site); ?>"><?php echo finsec_icon('globe', 18); ?></a>
            <?php endif; ?>
            <form method="GET" action="" style="display:inline;">
                <select name="lang" onchange="this.form.submit();" class="lang-selector" aria-label="<?php echo htmlspecialchars($_lbl_lang); ?>">
                    <option value="es"<?php echo $lang === 'es' ? ' selected' : ''; ?>>Español</option>
                    <option value="en"<?php echo $lang === 'en' ? ' selected' : ''; ?>>English</option>
                </select>
            </form>
            <form method="POST" action="" style="display:inline;">
                <?php echo csrfField(); ?>
                <input type="hidden" name="site_theme" value="<?php echo htmlspecialchars($themeToggle); ?>">
                <input type="hidden" name="theme_setting" value="<?php echo htmlspecialchars($themeToggle); ?>">
                <button type="submit" class="icon-btn" aria-label="<?php echo htmlspecialchars($theme_lbl); ?>" title="<?php echo htmlspecialchars($theme_lbl); ?>">
                    <?php echo finsec_icon($theme === 'finsec-dark' ? 'sun' : 'moon', 18); ?>
                </button>
            </form>
        </div>
    </header>

    <!-- Main -->
    <main class="admin-main">
        <div class="admin-container<?php echo $wide ? ' admin-container--wide' : ''; ?>">
    <?php
}

// Cierra el contenedor, pinta los scripts (JS extra + toggle de sidebar) y cierra el documento.
function adminLayoutFooter($scripts = '') {
    ?>
        </div>
    </main>

    <script>
    <?php echo $scripts; ?>
    function toggleSidebar() {
        const sidebar = document.querySelector('.admin-sidebar');
        const overlay = document.querySelector('.admin-sidebar-overlay');
        sidebar.classList.toggle('open');
        overlay.classList.toggle('active');
    }
    document.querySelector('.admin-sidebar-overlay')?.addEventListener('click', function() {
        document.querySelector('.admin-sidebar')?.classList.remove('open');
        this.classList.remove('active');
    });
    </script>
</body>
</html>
    <?php
}
