<?php
$currentPage = basename((string) ($_SERVER['PHP_SELF'] ?? ''));
require_once __DIR__ . '/../includes/dashboard-navigation.php';
$registrarSidebarUser = $user ?? getCurrentUser();
$registrarSidebarPhoto = '';
try {
    $registrarSidebarStmt = getPDO()->prepare('SELECT profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
    $registrarSidebarStmt->execute([':id' => (int) ($registrarSidebarUser['id'] ?? $_SESSION['user_id'] ?? 0), ':role' => 'registrar_officer']);
    $registrarSidebarPhoto = trim((string) ($registrarSidebarStmt->fetchColumn() ?: ''));
} catch (Throwable $exception) {
    error_log('Registrar sidebar profile photo error: ' . $exception->getMessage());
    $registrarSidebarPhoto = trim((string) ($registrarSidebarUser['profile_photo'] ?? ''));
}
$registrarSidebarPhotoFile = $registrarSidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($registrarSidebarPhoto, '/\\') : '';
$navigation = array_map(static fn(array $item): array => [$item[0], $item[2], $item[1]], getDashboardNavigation(getPDO(), 'registrar'));
?>
<aside class="sidebar">
    <div class="brand">
        <?php if ($registrarSidebarPhoto !== '' && is_file($registrarSidebarPhotoFile)): ?>
            <img src="../<?= htmlspecialchars($registrarSidebarPhoto, ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) (@filemtime($registrarSidebarPhotoFile) ?: time()) ?>"
                alt="Registrar profile photo" />
        <?php else: ?>
            <img src="../image/logo.png" alt="MAU Logo" />
        <?php endif; ?>
        <div>
            <h2>Registrar Office</h2>
        </div>
    </div>
    <button class="sidebar-scroll-button" type="button" data-sidebar-scroll="up" aria-label="Move sidebar up"
        title="Move sidebar up">
        <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
    </button>
    <nav id="registrarSidebarNav" aria-label="Registrar navigation">
        <?php foreach ($navigation as [$page, $icon, $label]): ?>
            <a href="<?= htmlspecialchars($page, ENT_QUOTES, 'UTF-8') ?>"
                class="nav-link nav-link-<?= htmlspecialchars(pathinfo($page, PATHINFO_FILENAME), ENT_QUOTES, 'UTF-8') ?><?= $currentPage === basename((string) parse_url($page, PHP_URL_PATH)) ? ' active' : '' ?>">
                <i class="fa-solid <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i>
                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <button class="sidebar-scroll-button" type="button" data-sidebar-scroll="down" aria-label="Move sidebar down"
        title="Move sidebar down">
        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
    </button>
</aside>
<script src="/mau_sdss/js/dashboard-content.js"></script>
<script>
    (() => {
        const sidebarNav = document.getElementById('registrarSidebarNav');
        const scrollButtons = document.querySelectorAll('[data-sidebar-scroll]');
        if (!sidebarNav || !scrollButtons.length) return;

        const updateScrollButtons = () => {
            const atTop = sidebarNav.scrollTop <= 1;
            const atBottom = sidebarNav.scrollTop + sidebarNav.clientHeight >= sidebarNav.scrollHeight - 1;
            scrollButtons.forEach((button) => {
                button.disabled = button.dataset.sidebarScroll === 'up' ? atTop : atBottom;
            });
        };

        scrollButtons.forEach((button) => {
            button.addEventListener('click', () => {
                sidebarNav.scrollBy({
                    top: button.dataset.sidebarScroll === 'up' ? -180 : 180,
                    behavior: 'smooth'
                });
            });
        });
        sidebarNav.addEventListener('scroll', updateScrollButtons, { passive: true });
        window.addEventListener('resize', updateScrollButtons);
        updateScrollButtons();
    })();
</script>