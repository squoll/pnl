<?php
// Определяем базовый путь
$is_in_pages = strpos($_SERVER['PHP_SELF'] ?? '', '/pages/') !== false;
$base_path = $is_in_pages ? '../' : '';
$pages_path = $is_in_pages ? '' : 'pages/';
$current_page = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$bottom_active = function(string $page) use ($current_page): string {
    return $current_page === $page ? 'active' : '';
};
?>
</section>

<!-- Нижняя панель навигации для мобильных устройств -->
<nav class="mobile-bottom-nav d-md-none" aria-label="Mobile navigation">
    <a href="<?= $base_path ?>index.php" class="mobile-bottom-nav-item <?= $bottom_active('index.php') ?>">
        <i class="uil-estate"></i>
        <span><?= htmlspecialchars((string) t('home'), ENT_QUOTES, 'UTF-8') ?></span>
    </a>
    <a href="<?= $pages_path ?>tv_clients.php" class="mobile-bottom-nav-item <?= $bottom_active('tv_clients.php') ?>">
        <span class="mobile-bottom-nav-icon-wrap">
            <i class="uil-tv-retro"></i>
            <?php if (!empty($expiring_soon) && $expiring_soon > 0): ?>
                <span class="mobile-bottom-badge"><?= $expiring_soon > 99 ? '99+' : (int) $expiring_soon ?></span>
            <?php endif; ?>
        </span>
        <span><?= htmlspecialchars((string) t('clients'), ENT_QUOTES, 'UTF-8') ?></span>
    </a>
    <a href="<?= $pages_path ?>add_client.php" class="mobile-bottom-nav-item mobile-bottom-nav-add <?= $bottom_active('add_client.php') ?>">
        <i class="uil-user-plus"></i>
        <span><?= htmlspecialchars((string) t('add_short'), ENT_QUOTES, 'UTF-8') ?></span>
    </a>
    <a href="<?= $pages_path ?>map.php" class="mobile-bottom-nav-item <?= $bottom_active('map.php') ?>">
        <i class="uil-map-marker"></i>
        <span><?= htmlspecialchars((string) t('map'), ENT_QUOTES, 'UTF-8') ?></span>
    </a>
    <button type="button" id="mobile-menu-toggle" class="mobile-bottom-nav-item" data-toggle-sidebar="show-side-navigation1" aria-label="<?= htmlspecialchars((string) t('menu'), ENT_QUOTES, 'UTF-8') ?>">
        <i class="uil-bars"></i>
        <span><?= htmlspecialchars((string) t('menu'), ENT_QUOTES, 'UTF-8') ?></span>
    </button>
</nav>

<!-- JavaScript (Chart.js 4.4.7 + Bootstrap 5) -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= $base_path ?>js/script.js"></script>
<script src="<?= $base_path ?>js/pwa.js"></script>

</body>
</html>
