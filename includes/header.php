<?php
// Этот файл содержит общий заголовок для всех страниц

$is_in_pages = strpos($_SERVER['PHP_SELF'] ?? '', '/pages/') !== false;
$base_path = $is_in_pages ? '../' : '';
$pages_path = $is_in_pages ? '' : 'pages/';

require_once $base_path . 'includes/i18n.php';

// Ensure we have a valid language code for the HTML tag
$lang_code = isset($_SESSION['lang']) ? (string) $_SESSION['lang'] : 'ru';
$csrf_token_val = isset($_SESSION['csrf_token']) ? (string) $_SESSION['csrf_token'] : '';

// Определяем активную страницу
$current_page = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$is_active = function(string $page) use ($current_page): string {
    return $current_page === $page ? 'active' : '';
};

// Базовый URL для переключения языка
$current_url = $_SERVER['REQUEST_URI'] ?? '';
$base_url = htmlspecialchars((string) strtok($current_url, '?'), ENT_QUOTES, 'UTF-8');

// Получаем количество подписок, которые заканчиваются
$expiring_soon = 0;
if (isset($conn) && $conn instanceof PDO) {
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM tv_clients WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 1 MONTH)");
        $stmt->execute();
        $expiring_soon = (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        $expiring_soon = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($lang_code, ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#060B11">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title>IPTV Dashboard</title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/png" href="<?= $base_path ?>favicon-96x96.png" sizes="96x96" />
    <link rel="icon" type="image/svg+xml" href="<?= $base_path ?>favicon.svg" />
    <link rel="shortcut icon" href="<?= $base_path ?>favicon.ico" />
    <link rel="apple-touch-icon" sizes="180x180" href="<?= $base_path ?>apple-touch-icon.png" />
    <meta name="apple-mobile-web-app-title" content="IPTV PANEL" />
    <link rel="manifest" href="<?= $base_path ?>site.webmanifest" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://unicons.iconscout.com/release/v3.0.6/css/line.css">
    <link rel="stylesheet" href="<?= $base_path ?>css/style.css">
</head>
<body class="iptv-luxury-theme">

<!-- Боковая панель -->
<aside class="sidebar position-fixed top-0 left-0 overflow-auto h-100 float-left" id="show-side-navigation1" aria-label="Sidebar navigation">
    <button type="button" class="close-aside d-md-none" data-close="show-side-navigation1" aria-label="<?= htmlspecialchars((string) t('close'), ENT_QUOTES, 'UTF-8') ?>">
        <i class="uil-times"></i>
    </button>
    <div class="sidebar-header d-flex align-items-center px-3 py-4">
        <a href="<?= $base_path ?>index.php" class="sidebar-brand-emblem text-decoration-none" aria-label="<?= htmlspecialchars((string) t('dashboard_brand'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="uil-tv-retro"></i>
        </a>
        <div class="ms-3 min-w-0">
            <h5 class="fs-6 mb-0 text-truncate">
                <a class="text-decoration-none sidebar-brand-name" href="<?= $base_path ?>index.php"><?= htmlspecialchars((string) (isset($_SESSION['username']) ? $_SESSION['username'] : t('dashboard_brand')), ENT_QUOTES, 'UTF-8') ?></a>
            </h5>
            <p class="mt-1 mb-0 sidebar-brand-sub text-truncate"><?= htmlspecialchars((string) t('subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </div>

    <div class="search position-relative text-center px-3 py-2 mt-1">
        <input type="search" id="global-search" class="form-control w-100" placeholder="<?= htmlspecialchars((string) t('search_clients_placeholder'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars((string) t('search_clients_placeholder'), ENT_QUOTES, 'UTF-8') ?>">
        <i class="uil uil-search position-absolute d-block fs-6" aria-hidden="true"></i>
    </div>

    <ul class="categories list-unstyled">
        <li class="<?= $is_active('index.php') ?>">
            <a href="<?= $base_path ?>index.php" class="text-decoration-none">
                <i class="uil-estate fa-fw"></i>
                <span><?= htmlspecialchars((string) t('home'), ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </li>
        <li class="<?= $is_active('add_client.php') ?>">
            <a href="<?= $pages_path ?>add_client.php" class="text-decoration-none">
                <i class="uil-user-plus"></i>
                <span><?= htmlspecialchars((string) t('add_client'), ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </li>
        <li class="<?= $is_active('tv_clients.php') ?>">
            <a href="<?= $pages_path ?>tv_clients.php" class="text-decoration-none">
                <i class="uil-tv-retro"></i>
                <span><?= htmlspecialchars((string) t('clients'), ENT_QUOTES, 'UTF-8') ?></span>
                <?php if ($expiring_soon > 0): ?>
                    <span class="badge bg-danger rounded-pill ms-auto"><?= (int) $expiring_soon ?></span>
                <?php endif; ?>
            </a>
        </li>
        <li class="<?= $is_active('engineer_visits.php') ?>">
            <a href="<?= $pages_path ?>engineer_visits.php" class="text-decoration-none">
                <i class="uil-wrench"></i>
                <span><?= htmlspecialchars((string) (t('engineer_visits_nav') ?? 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </li>
        <li class="<?= $is_active('tv_providers.php') ?>">
            <a href="<?= $pages_path ?>tv_providers.php" class="text-decoration-none">
                <i class="uil-briefcase-alt"></i>
                <span><?= htmlspecialchars((string) t('providers'), ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </li>
        <li class="<?= $is_active('map.php') ?>">
            <a href="<?= $pages_path ?>map.php" class="text-decoration-none">
                <i class="uil-map-marker"></i>
                <span><?= htmlspecialchars((string) t('map'), ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </li>
        <li class="<?= $is_active('security_logs.php') ?>">
            <a href="<?= $pages_path ?>security_logs.php" class="text-decoration-none">
                <i class="uil-shield-check"></i>
                <span><?= htmlspecialchars((string) t('security_logs'), ENT_QUOTES, 'UTF-8') ?></span>
            </a>
        </li>
        <li class="sidebar-item-backup">
            <form method="post" action="<?= $base_path ?>api/download_backup.php" class="m-0">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token_val, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="sidebar-action-btn">
                    <i class="uil-database"></i>
                    <span><?= htmlspecialchars((string) (t('download_db_backup') ?? 'Бэкап БД'), ENT_QUOTES, 'UTF-8') ?></span>
                </button>
            </form>
        </li>
    </ul>

    <!-- Мобильные настройки и аккаунт (скрыты на десктопе) -->
    <div class="sidebar-mobile-utilities d-md-none">
        <div class="sidebar-section-label"><?= htmlspecialchars((string) t('settings'), ENT_QUOTES, 'UTF-8') ?></div>
        <ul class="categories list-unstyled mb-0">
            <li class="<?= $is_active('account.php') ?>">
                <a href="<?= $pages_path ?>account.php" class="text-decoration-none">
                    <i class="uil-user-circle"></i>
                    <span><?= htmlspecialchars((string) t('account'), ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            </li>
            <li class="<?= $is_active('sms_settings.php') ?>">
                <a href="<?= $pages_path ?>sms_settings.php" class="text-decoration-none">
                    <i class="uil-envelope-alt"></i>
                    <span><?= htmlspecialchars((string) t('sms_settings'), ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            </li>
            <li class="<?= $is_active('system_health.php') ?>">
                <a href="<?= $pages_path ?>system_health.php" class="text-decoration-none">
                    <i class="uil-heart-medical"></i>
                    <span><?= htmlspecialchars((string) (t('system_health_title') ?? 'System Health'), ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            </li>
        </ul>

        <div class="sidebar-lang-box">
            <span class="sidebar-lang-label"><?= htmlspecialchars((string) (t('language') ?? 'Язык'), ENT_QUOTES, 'UTF-8') ?>:</span>
            <div class="sidebar-lang-pills">
                <a href="<?= $base_url ?>?lang=ru" class="sidebar-lang-pill <?= $lang_code === 'ru' ? 'active' : '' ?>">RU</a>
                <a href="<?= $base_url ?>?lang=lv" class="sidebar-lang-pill <?= $lang_code === 'lv' ? 'active' : '' ?>">LV</a>
                <a href="<?= $base_url ?>?lang=en" class="sidebar-lang-pill <?= $lang_code === 'en' ? 'active' : '' ?>">EN</a>
            </div>
        </div>

        <div class="px-3 pb-4 pt-2">
            <a href="<?= $base_path ?>logout.php" class="btn btn-outline-danger w-100 sidebar-logout-btn">
                <i class="uil-signout me-1"></i> <?= htmlspecialchars((string) t('logout'), ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>
    </div>

    <div class="sidebar-footer d-none d-md-block">
        <strong>IPTV Hub</strong> &middot; <?= htmlspecialchars((string) t('subtitle'), ENT_QUOTES, 'UTF-8') ?>
    </div>
</aside>

<!-- Затемнение фона при открытом мобильном меню -->
<div class="sidebar-backdrop d-md-none" id="sidebar-backdrop" aria-hidden="true"></div>

<!-- Компактная верхняя панель для мобильных устройств -->
<header class="mobile-topbar d-md-none">
    <a class="mobile-topbar-brand text-decoration-none" href="<?= $base_path ?>index.php">
        <i class="uil-tv-retro me-2"></i>
        <span><?= htmlspecialchars((string) t('dashboard_brand'), ENT_QUOTES, 'UTF-8') ?></span>
    </a>
    <div class="mobile-topbar-actions">
        <a class="mobile-topbar-btn text-decoration-none" href="<?= $pages_path ?>tv_clients.php" aria-label="<?= htmlspecialchars((string) t('subscriptions_expiring_header'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="uil-user-exclamation"></i>
            <?php if ($expiring_soon > 0): ?>
                <span class="badge bg-danger rounded-pill"><?= (int) $expiring_soon ?></span>
            <?php endif; ?>
        </a>
        <div class="dropdown">
            <button class="mobile-topbar-btn" type="button" id="mobileUserDropdown" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= htmlspecialchars((string) t('settings'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="uil-setting"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end mobile-topbar-dropdown" aria-labelledby="mobileUserDropdown">
                <li class="dropdown-header fw-semibold"><?= htmlspecialchars((string) (isset($_SESSION['username']) ? $_SESSION['username'] : t('settings')), ENT_QUOTES, 'UTF-8') ?></li>
                <li><a class="dropdown-item" href="<?= $pages_path ?>account.php"><i class="uil-user-circle me-2"></i><?= htmlspecialchars((string) t('account'), ENT_QUOTES, 'UTF-8') ?></a></li>
                <li><a class="dropdown-item" href="<?= $pages_path ?>sms_settings.php"><i class="uil-envelope-alt me-2"></i><?= htmlspecialchars((string) t('sms_settings'), ENT_QUOTES, 'UTF-8') ?></a></li>
                <li><a class="dropdown-item" href="<?= $pages_path ?>system_health.php"><i class="uil-heart-medical me-2"></i><?= htmlspecialchars((string) (t('system_health_title') ?? 'System Health'), ENT_QUOTES, 'UTF-8') ?></a></li>
                <li>
                    <form method="post" action="<?= $base_path ?>api/download_backup.php" class="m-0">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token_val, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="dropdown-item dropdown-item-teal"><i class="uil-database me-2"></i><?= htmlspecialchars((string) (t('download_db_backup') ?? 'Скачать бэкап'), ENT_QUOTES, 'UTF-8') ?></button>
                    </form>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li class="px-3 py-1 small text-muted"><?= htmlspecialchars((string) (t('language') ?? 'Язык'), ENT_QUOTES, 'UTF-8') ?>:</li>
                <li><a class="dropdown-item <?= $lang_code === 'ru' ? 'active' : '' ?>" href="<?= $base_url ?>?lang=ru">RU - Русский</a></li>
                <li><a class="dropdown-item <?= $lang_code === 'lv' ? 'active' : '' ?>" href="<?= $base_url ?>?lang=lv">LV - Latviešu</a></li>
                <li><a class="dropdown-item <?= $lang_code === 'en' ? 'active' : '' ?>" href="<?= $base_url ?>?lang=en">EN - English</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item text-danger" href="<?= $base_path ?>logout.php"><i class="uil-signout me-2"></i><?= htmlspecialchars((string) t('logout'), ENT_QUOTES, 'UTF-8') ?></a></li>
            </ul>
        </div>
        <button type="button" class="mobile-topbar-btn" data-toggle-sidebar="show-side-navigation1" aria-label="<?= htmlspecialchars((string) t('menu'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="uil-bars"></i>
        </button>
    </div>
</header>

<!-- Навигационная панель (Десктоп) -->
<nav class="navbar navbar-expand-md">
    <div class="container-fluid mx-2">
        <div class="navbar-header d-flex align-items-center gap-2">
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#toggle-navbar" aria-controls="toggle-navbar" aria-expanded="false" aria-label="Toggle navigation">
                <i class="uil-bars text-white"></i>
            </button>
            <a class="navbar-brand" href="<?= $base_path ?>index.php">
                <?= htmlspecialchars((string) t('dashboard_brand'), ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>
        <div class="collapse navbar-collapse" id="toggle-navbar">
            <ul class="navbar-nav ms-auto align-items-center">
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle text-decoration-none" href="#" id="navbarDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="uil-user-circle me-1 nav-gold-icon"></i>
                        <?= htmlspecialchars((string) (isset($_SESSION['username']) ? $_SESSION['username'] : t('settings')), ENT_QUOTES, 'UTF-8') ?>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="navbarDropdown">
                        <li><a class="dropdown-item text-decoration-none" href="<?= $pages_path ?>account.php"><i class="uil-user-circle me-2"></i><?= htmlspecialchars((string) t('account'), ENT_QUOTES, 'UTF-8') ?></a></li>
                        <li><a class="dropdown-item text-decoration-none" href="<?= $pages_path ?>sms_settings.php"><i class="uil-envelope-alt me-2"></i><?= htmlspecialchars((string) t('sms_settings'), ENT_QUOTES, 'UTF-8') ?></a></li>
                        <li><a class="dropdown-item text-decoration-none" href="<?= $pages_path ?>system_health.php"><i class="uil-heart-medical me-2"></i><?= htmlspecialchars((string) (t('system_health_title') ?? 'System Health'), ENT_QUOTES, 'UTF-8') ?></a></li>
                        <li>
                            <form method="post" action="<?= $base_path ?>api/download_backup.php" class="m-0">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token_val, ENT_QUOTES, 'UTF-8') ?>">
                                <button type="submit" class="dropdown-item dropdown-item-teal"><i class="uil-database me-2"></i><?= htmlspecialchars((string) (t('download_db_backup') ?? 'Скачать бэкап'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-decoration-none text-danger" href="<?= $base_path ?>logout.php"><i class="uil-signout me-2"></i><?= htmlspecialchars((string) t('logout'), ENT_QUOTES, 'UTF-8') ?></a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li class="px-3 py-1 small text-muted"><?= htmlspecialchars((string) (t('language') ?? 'Язык'), ENT_QUOTES, 'UTF-8') ?>:</li>
                        <li><a class="dropdown-item <?= $lang_code === 'ru' ? 'active' : '' ?>" href="<?= $base_url ?>?lang=ru">RU - Русский</a></li>
                        <li><a class="dropdown-item <?= $lang_code === 'lv' ? 'active' : '' ?>" href="<?= $base_url ?>?lang=lv">LV - Latviešu</a></li>
                        <li><a class="dropdown-item <?= $lang_code === 'en' ? 'active' : '' ?>" href="<?= $base_url ?>?lang=en">EN - English</a></li>
                    </ul>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-decoration-none" href="<?= $pages_path ?>tv_clients.php" style="position: relative;" aria-label="<?= htmlspecialchars((string) t('subscriptions_expiring_header'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="uil-user-exclamation"></i>
                        <?php if ($expiring_soon > 0): ?>
                            <span class="badge bg-danger rounded-pill"><?= (int) $expiring_soon ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link text-decoration-none" href="#" aria-label="<?= htmlspecialchars((string) t('menu'), ENT_QUOTES, 'UTF-8') ?>">
                        <i data-show="show-side-navigation1" class="uil-bars show-side-btn"></i>
                    </a>
                </li>
            </ul>
        </div>
    </div>
</nav>

<!-- Основной контент -->
<section id="wrapper">
