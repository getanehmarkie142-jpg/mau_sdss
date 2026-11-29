<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';

$settings = [];
try {
    $stmt = getPDO()->query('SELECT setting_key, setting_value FROM system_settings');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
        $settings[(string) $setting['setting_key']] = (string) $setting['setting_value'];
    }
} catch (Throwable $exception) {
    error_log('Homepage settings load failed: ' . $exception->getMessage());
}

$defaults = [
    'university_name' => 'Mekdela Amba University',
    'home_title_line_1' => 'Welcome to Mekdela Amba University',
    'home_title_line_2' => 'Students Department Placement System',
    'home_hero_eyebrow' => 'Student Placement Portal',
    'home_title_subtitle' => 'Empowering students with a transparent, efficient, and merit-based department placement process.',
    'home_about_kicker' => 'ABOUT THE SYSTEM',
    'home_explore_label' => 'Explore Departments',
    'home_login_label' => 'Login',
    'home_explore_url' => 'departments.php',
    'home_login_url' => 'login.html?show=1',
    'home_about_title' => 'About the System',
    'home_about_text' => 'The MAU Student Department Placement System helps undergraduate students apply for their preferred departments in a transparent, fair, and merit-based way using academic performance, CGPA, and university placement rules.',
    'home_feature_1' => 'Transparent and merit-based placement',
    'home_feature_2' => 'Fair department selection based on CGPA and rules',
    'home_feature_3' => 'Student-friendly guidance and secure access',
    'home_get_started_title' => 'GET STARTED',
    'home_get_started_step_1_label' => 'Login',
    'home_get_started_step_1_text' => 'Use your student ID and password to log into your account.',
    'home_get_started_step_2_label' => 'View Choices',
    'home_get_started_step_2_text' => 'Check available departments and their requirements.',
    'home_get_started_step_3_label' => 'Submit Preferences',
    'home_get_started_step_3_text' => 'Select your choices in order of priority and submit before the deadline.',
    'home_get_started_title' => 'Get Started',
    'home_get_started_1' => 'Use your student ID and password to log into your account.',
    'home_get_started_2' => 'Check available departments and their requirements.',
    'home_get_started_3' => 'Select your choices in order of priority and submit before the deadline.',
    'home_footer_text' => 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science',
    'dashboard_copyright_text' => '© 2026 Mekdela Amba University. All Rights Reserved.',
    'home_nav_home' => 'Home',
    'home_nav_guide' => 'User Guide',
    'home_nav_announcements' => 'Announcements',
    'home_nav_faq' => 'FAQ',
    'home_nav_contact' => 'Contact Us',
    'home_nav_login' => 'Login',
    'home_nav_home_url' => 'index.php',
    'home_nav_guide_url' => 'user-guide.php',
    'home_nav_announcements_url' => 'announcment.html',
    'home_nav_faq_url' => 'FAQ.html',
    'home_nav_contact_url' => 'contact.html',
    'home_nav_login_url' => 'login.html?show=1',
    'home_slide_1' => 'image/home.jpg',
    'home_slide_2' => 'image/ho.jpg',
    'home_slide_3' => 'image/hom.jpg',
    'home_slide_4' => 'image/homes.jpg',
    'home_slide_5' => 'image/h.jpg',
];
$settings = array_merge($defaults, $settings);
foreach (['home_nav_home_url', 'home_nav_guide_url', 'home_nav_announcements_url', 'home_nav_faq_url', 'home_nav_contact_url', 'home_nav_login_url'] as $urlKey) {
    [$path, $query] = array_pad(explode('?', $settings[$urlKey], 2), 2, null);
    $path = preg_replace('/(?:%20|\s)+/i', '', $path);
    $settings[$urlKey] = $path . ($query === null ? '' : '?' . $query);
}
$settings['home_footer_text'] = 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science';
$e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$slides = array_map(static fn(int $number): string => $settings['home_slide_' . $number], range(1, 5));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= $e($settings['university_name']) ?> Student Department Placement System</title>
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css" />
    <link rel="stylesheet" href="style.css?v=20260930-continuous-motion" />
</head>

<body class="home-page">
    <header class="site-header">
        <div class="nav-container">
            <a href="index.php" class="brand"><img src="<?= $e(getDashboardHeaderLogoUrl()) ?>"
                    alt="Mekdela Amba University Logo" />
                <div class="brand-text"><strong><?= $e($settings['university_name']) ?></strong><span>Student Department
                        Placement System</span></div>
            </a>
            <button class="nav-toggle" type="button" aria-label="Toggle navigation"
                aria-expanded="false"><span></span><span></span><span></span></button>
            <nav class="nav-links" aria-label="Primary navigation">
                <a href="<?= $e($settings['home_nav_home_url']) ?>" class="active"><i
                        class="nav-icon fa-solid fa-house"></i><span><?= $e($settings['home_nav_home']) ?></span></a><a
                    href="<?= $e($settings['home_nav_guide_url']) ?>"><i
                        class="nav-icon fa-solid fa-book-open"></i><span><?= $e($settings['home_nav_guide']) ?></span></a><a
                    href="<?= $e($settings['home_nav_announcements_url']) ?>"><i
                        class="nav-icon fa-solid fa-bullhorn"></i><span><?= $e($settings['home_nav_announcements']) ?></span></a><a
                    href="<?= $e($settings['home_nav_faq_url']) ?>"><i
                        class="nav-icon fa-solid fa-circle-question"></i><span><?= $e($settings['home_nav_faq']) ?></span></a><a
                    href="<?= $e($settings['home_nav_contact_url']) ?>"><i
                        class="nav-icon fa-solid fa-phone"></i><span><?= $e($settings['home_nav_contact']) ?></span></a><a
                    href="<?= $e($settings['home_nav_login_url']) ?>" class="login-btn"><i
                        class="nav-icon fa-solid fa-right-to-bracket"></i><span><?= $e($settings['home_nav_login']) ?></span></a>
            </nav>
        </div>
    </header>
    <main class="home-main">
        <section class="hero-section">
            <div class="hero-slider" aria-label="Mekdela Amba University campus gallery" tabindex="0">
                <?php foreach ($slides as $index => $slide): ?>
                    <div class="slide <?= $index === 0 ? 'active' : '' ?>"><img src="<?= $e($slide) ?>"
                            alt="Mekdela Amba University campus image <?= $index + 1 ?>" /></div><?php endforeach; ?>
                <div class="slider-overlay"></div>
                <div class="hero-copy animate">
                    <span class="eyebrow"><?= $e($settings['home_hero_eyebrow']) ?></span>
                    <h2 class="hero-title"><span
                            class="hero-title-line"><?= $e($settings['home_title_line_1']) ?></span><span
                            class="hero-title-line"><?= $e($settings['home_title_line_2']) ?></span></h2>
                    <p class="hero-subtitle"><?= $e($settings['home_title_subtitle']) ?></p>
                </div>
                <button class="slider-button prev" type="button" aria-label="Previous slide">‹</button><button
                    class="slider-button next" type="button" aria-label="Next slide">›</button>
                <div class="slider-dots" aria-label="Slider navigation">
                    <?php foreach ($slides as $index => $_): ?><button
                            class="slider-dot <?= $index === 0 ? 'active' : '' ?>" type="button"
                            aria-label="Show slide <?= $index + 1 ?>"></button><?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="home-insights" aria-label="About and guide sections">
            <article class="info-panel showcase-panel">
                <div class="showcase-header">
                    <span class="section-kicker"><?= $e($settings['home_about_kicker']) ?></span>
                    <h3><?= $e($settings['home_about_title']) ?></h3>
                </div>
                <p class="showcase-intro"><?= $e($settings['home_about_text']) ?></p>

                <ul class="feature-list">
                    <li><i class="fa-solid fa-circle-check"></i> <?= $e($settings['home_feature_1']) ?></li>
                    <li><i class="fa-solid fa-chart-line"></i> <?= $e($settings['home_feature_2']) ?></li>
                    <li><i class="fa-solid fa-shield-heart"></i> <?= $e($settings['home_feature_3']) ?></li>
                </ul>
            </article>
        </section>

        <section class="home-cta-panel" aria-label="Get started and quick access">
            <div class="home-panel home-start-panel">
                <h2><?= $e($settings['home_get_started_title']) ?></h2>
                <ol class="steps-list">
                    <li><strong><?= $e($settings['home_get_started_step_1_label']) ?>:</strong>
                        <?= $e($settings['home_get_started_step_1_text']) ?>
                    </li>
                    <li><strong><?= $e($settings['home_get_started_step_2_label']) ?>:</strong>
                        <?= $e($settings['home_get_started_step_2_text']) ?>
                    </li>
                    <li><strong><?= $e($settings['home_get_started_step_3_label']) ?>:</strong>
                        <?= $e($settings['home_get_started_step_3_text']) ?>
                    </li>
                </ol>
            </div>

            <div class="action-row">
                <a href="<?= $e($settings['home_explore_url']) ?>"
                    class="action-box primary"><?= $e($settings['home_explore_label']) ?></a>
                <a href="<?= $e($settings['home_login_url']) ?>"
                    class="action-box secondary"><?= $e($settings['home_login_label']) ?></a>
            </div>
        </section>
    </main>
    <footer class="site-footer">
        <div class="footer-grid">
            <div class="footer-brand-block"><img src="<?= $e(getDashboardLogoUrl()) ?>"
                    alt="Mekdela Amba University Logo" />
                <p class="footer-copyright"><?= $e($settings['dashboard_copyright_text']) ?></p>
                <p class="footer-developer-credit"><?= $e($settings['home_footer_text']) ?></p>
            </div>
        </div>
        <div class="footer-bottom"></div>
    </footer>
    <script src="home.js"></script>
</body>

</html>