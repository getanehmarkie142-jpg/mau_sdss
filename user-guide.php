<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$errorMessage = '';
$prerequisite = null;
$rules = [];
$period = null;
$colleges = [];
$choiceStatus = 'NOT STARTED';
$startDateLabel = 'Not scheduled';
$deadlineLabel = 'Not scheduled';
$maxChoicesLabel = 'Not configured';
$remainingLabel = 'Not scheduled';
$remainingSeconds = null;
$guideText = [
    'guide_hero_title' => 'Student User Guide',
    'guide_hero_subtitle' => 'Mekdela Amba University Student Department Selection System',
    'guide_hero_text' => 'Learn how to access the system, review departments, submit your preferences, and check placement results.',
    'guide_tab_overview' => 'Overview',
    'guide_tab_prerequisites' => 'Prerequisites',
    'guide_tab_how_to_use' => 'How to Use',
    'guide_tab_allocation' => 'Allocation Process',
    'guide_tab_rules' => 'Rules & Guidelines',
    'guide_overview_label' => '1. System Overview',
    'guide_overview_title' => 'What this system does',
    'guide_overview_text' => 'This portal helps first-year students securely review department options, rank academic preferences, and track final placement results.',
    'guide_card_1_title' => 'Secure Login',
    'guide_card_1_text' => 'Students access the portal with assigned credentials and protected university accounts.',
    'guide_card_2_title' => 'Department Review',
    'guide_card_2_text' => 'Review available colleges and active departments before ranking your choices.',
    'guide_card_3_title' => 'Rank Preferences',
    'guide_card_3_text' => 'Rank the departments that best match your academic goals in order of priority.',
    'guide_card_4_title' => 'Automated Allocation',
    'guide_card_4_text' => 'The system evaluates eligibility, availability, and choice order to assign students fairly.',
    'guide_card_5_title' => 'Result Tracking',
    'guide_card_5_text' => 'View your assignment outcome and official placement status once results are published.',
];

try {
    $pdo = getPDO();
    $maxChoicesLabel = (string) getActiveDepartmentCount($pdo);
    $period = $pdo->query('SELECT * FROM placement_periods ORDER BY created_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;

    $guideStmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'guide_%'");
    foreach ($guideStmt->fetchAll(PDO::FETCH_ASSOC) as $guideSetting) {
        if (array_key_exists((string) $guideSetting['setting_key'], $guideText)) {
            $guideText[(string) $guideSetting['setting_key']] = (string) $guideSetting['setting_value'];
        }
    }

    $prerequisite = $pdo->query('SELECT * FROM placement_rules ORDER BY created_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $rules = $pdo->query('SELECT * FROM placement_rules ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC);

    $collegeStmt = $pdo->prepare('SELECT college_id, college_name, college_code, description FROM colleges WHERE status = :status ORDER BY college_name ASC');
    $collegeStmt->execute([':status' => 'active']);
    $colleges = $collegeStmt->fetchAll(PDO::FETCH_ASSOC);

    $deptStmt = $pdo->prepare(
        'SELECT id, college_id, name AS department_name, code AS department_code, NULL AS description, status
         FROM departments
         WHERE college_id = :college_id
         ORDER BY department_name ASC'
    );

    foreach ($colleges as &$college) {
        $deptStmt->execute([':college_id' => $college['college_id']]);
        $college['departments'] = array_values(array_filter($deptStmt->fetchAll(PDO::FETCH_ASSOC), static fn(array $dept): bool => strtolower((string) ($dept['status'] ?? '')) === 'active'));
    }
    unset($college);

    if ($period) {
        $start = $period['start_date'] ? new DateTimeImmutable($period['start_date']) : null;
        $deadline = $period['deadline'] ? new DateTimeImmutable($period['deadline']) : null;
        $now = new DateTimeImmutable('now');

        if ($start !== null && $now < $start) {
            $choiceStatus = 'NOT STARTED';
            if ($start) {
                $remainingSeconds = (int) $start->getTimestamp() - (int) $now->getTimestamp();
            }
        } elseif ($deadline !== null && $now > $deadline) {
            $choiceStatus = 'CLOSED';
        } elseif ($start !== null && $deadline !== null && $now >= $start && $now <= $deadline) {
            $choiceStatus = 'OPEN';
            $remainingSeconds = (int) $deadline->getTimestamp() - (int) $now->getTimestamp();
        } elseif ($period['is_open'] === '1') {
            $choiceStatus = 'OPEN';
        } else {
            $choiceStatus = 'CLOSED';
        }

        if ($start !== null) {
            $startDateLabel = $start->format('F j, Y, g:i A');
        }
        if ($deadline !== null) {
            $deadlineLabel = $deadline->format('F j, Y, g:i A');
        }
        if ($choiceStatus === 'CLOSED' && $deadline !== null && $now <= $deadline) {
            $choiceStatus = 'OPEN';
        }
        if ($choiceStatus === 'NOT STARTED' && $start === null && $period['is_open'] === '1') {
            $choiceStatus = 'OPEN';
        }
    }
} catch (Throwable $e) {
    error_log('User guide page load error: ' . $e->getMessage());
    $errorMessage = 'Unable to load guide content at this time. Please try again later.';
}

function formatRuleValue(string $label, ?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '<strong>' . e($label) . '</strong>: Not configured';
    }
    return '<strong>' . e($label) . '</strong>: ' . e($value);
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Mekdela Amba University Student User Guide</title>
    <link rel="stylesheet" href="style.css" />
</head>

<body>
    <header class="site-header">
        <div class="nav-container">
            <a href="home.html" class="brand">
                <img src="<?= e(getDashboardHeaderLogoUrl()) ?>" alt="Mekdela Amba University Logo" />
                <div class="brand-text">
                    <strong>MAU Placement Portal</strong>
                    <span>Student Department Placement System</span>
                </div>
            </a>

            <nav class="nav-links">
                <a href="home.html">Home</a>
                <a href="user-guide.php" class="active">User Guide</a>
                <a href="announcment.html">Announcements</a>
                <a href="FAQ.html">FAQ</a>
                <a href="contact.html">Contact Us</a>
                <a href="login.html?show=1" class="login-btn">Login</a>
            </nav>
        </div>
    </header>

    <main class="main-content user-guide-page">
        <section class="guide-hero">
            <div class="guide-hero-meta">
                <span class="guide-breadcrumb"><strong>User Guide</strong></span>
                <div class="guide-hero-icon" aria-hidden="true">📘</div>
            </div>
            <div class="guide-hero-body">
                <h1 class="guide-hero-title"><?= e($guideText['guide_hero_title']) ?></h1>
                <p class="guide-hero-subtitle"><?= e($guideText['guide_hero_subtitle']) ?></p>
                <p class="guide-hero-text"><?= e($guideText['guide_hero_text']) ?></p>
            </div>
        </section>

        <nav class="guide-nav" aria-label="User guide navigation">
            <button type="button" class="guide-nav-button active"
                data-target="overview"><?= e($guideText['guide_tab_overview']) ?></button>
            <button type="button" class="guide-nav-button"
                data-target="prerequisites"><?= e($guideText['guide_tab_prerequisites']) ?></button>
            <button type="button" class="guide-nav-button"
                data-target="how-to-use"><?= e($guideText['guide_tab_how_to_use']) ?></button>
            <button type="button" class="guide-nav-button"
                data-target="allocation-process"><?= e($guideText['guide_tab_allocation']) ?></button>
            <button type="button" class="guide-nav-button"
                data-target="rules-guidelines"><?= e($guideText['guide_tab_rules']) ?></button>
            <button type="button" class="guide-nav-button" data-target="choice-status">Choice Status</button>
            <button type="button" class="guide-nav-button" data-target="departments">Colleges & Departments</button>
        </nav>

        <?php if ($errorMessage): ?>
            <section class="guide-section">
                <div class="guide-alert guide-alert-warning">
                    <h3>Data unavailable</h3>
                    <p><?= e($errorMessage) ?></p>
                </div>
            </section>
        <?php endif; ?>

        <section id="overview" class="guide-section guide-section-active">
            <div class="guide-section-header">
                <div>
                    <span class="section-label"><?= e($guideText['guide_overview_label']) ?></span>
                    <h2><?= e($guideText['guide_overview_title']) ?></h2>
                </div>
                <p><?= e($guideText['guide_overview_text']) ?></p>
            </div>

            <div class="guide-card-grid">
                <article class="guide-card guide-card-compact">
                    <span class="guide-card-icon">🔒</span>
                    <h3><?= e($guideText['guide_card_1_title']) ?></h3>
                    <p><?= e($guideText['guide_card_1_text']) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <span class="guide-card-icon">📚</span>
                    <h3><?= e($guideText['guide_card_2_title']) ?></h3>
                    <p><?= e($guideText['guide_card_2_text']) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <span class="guide-card-icon">⭐</span>
                    <h3><?= e($guideText['guide_card_3_title']) ?></h3>
                    <p><?= e($guideText['guide_card_3_text']) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <span class="guide-card-icon">⚙️</span>
                    <h3><?= e($guideText['guide_card_4_title']) ?></h3>
                    <p><?= e($guideText['guide_card_4_text']) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <span class="guide-card-icon">📄</span>
                    <h3><?= e($guideText['guide_card_5_title']) ?></h3>
                    <p><?= e($guideText['guide_card_5_text']) ?></p>
                </article>
            </div>
        </section>

        <section id="prerequisites" class="guide-section">
            <div class="guide-section-header">
                <div>
                    <span class="section-label">2. Prerequisites</span>
                    <h2>What you need before you begin</h2>
                </div>
                <p>This section shows the current eligibility criteria configured by the Registrar.</p>
            </div>

            <?php if (!$prerequisite): ?>
                <div class="guide-alert">
                    <p>No prerequisite information is currently available.</p>
                </div>
            <?php else: ?>
                <div class="guide-table-wrap">
                    <table class="guide-table">
                        <tbody>
                            <tr>
                                <th>Minimum CGPA</th>
                                <td><?= e($prerequisite['min_cgpa'] ?? 'Not configured') ?></td>
                            </tr>
                            <tr>
                                <th>Maximum Choices</th>
                                <td><?= e($prerequisite['max_choices'] ?? 'Not configured') ?></td>
                            </tr>
                            <tr>
                                <th>Tie Breaker</th>
                                <td><?= e($prerequisite['tie_breaker'] ?? 'Not configured') ?></td>
                            </tr>
                            <tr>
                                <th>Eligibility Notes</th>
                                <td><?= e($prerequisite['eligibility_notes'] ?: 'No eligibility notes provided.') ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section id="how-to-use" class="guide-section">
            <div class="guide-section-header">
                <div>
                    <span class="section-label">3. How to Use</span>
                    <h2>Student workflow</h2>
                </div>
                <p>Follow these steps to submit your department preferences correctly.</p>
            </div>

            <div class="guide-step-list">
                <article class="guide-step">
                    <div class="guide-step-badge">1</div>
                    <div>
                        <h3>Secure Login</h3>
                        <p>Log in with your student account to access the department selection portal.</p>
                    </div>
                </article>
                <article class="guide-step">
                    <div class="guide-step-badge">2</div>
                    <div>
                        <h3>Review available departments</h3>
                        <p>Open the department catalog and review active colleges and departments before choosing.</p>
                    </div>
                </article>
                <article class="guide-step">
                    <div class="guide-step-badge">3</div>
                    <div>
                        <h3>Check eligibility</h3>
                        <p>Confirm you meet the configured requirements before submitting your department preferences.
                        </p>
                    </div>
                </article>
                <article class="guide-step">
                    <div class="guide-step-badge">4</div>
                    <div>
                        <h3>Rank department choices</h3>
                        <p>Select your preferred departments and rank them honestly based on your academic goals.</p>
                    </div>
                </article>
                <article class="guide-step">
                    <div class="guide-step-badge">5</div>
                    <div>
                        <h3>Review selections</h3>
                        <p>Verify your ranking order and eligible departments before submitting the form.</p>
                    </div>
                </article>
                <article class="guide-step">
                    <div class="guide-step-badge">6</div>
                    <div>
                        <h3>Submit choices</h3>
                        <p>Submit your department preferences while the form status is OPEN and before the deadline.</p>
                    </div>
                </article>
                <article class="guide-step">
                    <div class="guide-step-badge">7</div>
                    <div>
                        <h3>Track placement result</h3>
                        <p>After the allocation process completes, view your assigned department in the announcements
                            section.</p>
                    </div>
                </article>
            </div>
        </section>

        <section id="allocation-process" class="guide-section">
            <div class="guide-section-header">
                <div>
                    <span class="section-label">4. Allocation Process</span>
                    <h2>How the system performs placement</h2>
                </div>
                <p>The placement process is automated, transparent, and based on configured rules and capacity.</p>
            </div>

            <div class="guide-flow">
                <div class="flow-step">Student submits preferences</div>
                <div class="flow-arrow">↓</div>
                <div class="flow-step">System validates eligibility</div>
                <div class="flow-arrow">↓</div>
                <div class="flow-step">Students are ranked</div>
                <div class="flow-arrow">↓</div>
                <div class="flow-step">Placement algorithm processes choices</div>
                <div class="flow-arrow">↓</div>
                <div class="flow-step">Department capacity is checked</div>
                <div class="flow-arrow">↓</div>
                <div class="flow-step">Student is assigned to highest possible preference</div>
                <div class="flow-arrow">↓</div>
                <div class="flow-step">Result is reviewed and published</div>
            </div>
        </section>

        <section id="rules-guidelines" class="guide-section">
            <div class="guide-section-header">
                <div>
                    <span class="section-label">5. Rules & Guidelines</span>
                    <h2>Current selection rules</h2>
                </div>
                <p>These guidelines reflect the configured eligibility and submission policies for department selection.
                </p>
            </div>

            <?php if (empty($rules)): ?>
                <div class="guide-alert">
                    <p>No active rules are currently available.</p>
                </div>
            <?php else: ?>
                <div class="guide-card" style="padding:1.25rem;">
                    <h3>Active placement rules</h3>
                    <ul class="guide-list">
                        <li>Submit your department choices only when the choice form status is OPEN and before the deadline.
                        </li>
                        <li>Students must satisfy the configured eligibility criteria before submission.</li>
                        <li>Department placement depends on active available capacity, not just preference order.</li>
                        <li>Rank departments in your true order of preference.</li>
                        <li>Final published results are official unless an approved appeal is granted.</li>
                    </ul>
                </div>
                <div class="guide-card" style="margin-top:1rem; padding:1.25rem;">
                    <h3>Configured eligibility details</h3>
                    <p><?= e($prerequisite ? sprintf('Minimum CGPA: %s, Maximum choices: %s, Tie breaker: %s.', $prerequisite['min_cgpa'] ?? 'Not configured', $prerequisite['max_choices'] ?? 'Not configured', $prerequisite['tie_breaker'] ?? 'Not configured') : 'No eligibility configuration is available.') ?>
                    </p>
                    <p><?= e($prerequisite['eligibility_notes'] ?: 'No additional notes have been configured.') ?></p>
                </div>
            <?php endif; ?>
        </section>

        <section id="choice-status" class="guide-section">
            <div class="guide-section-header">
                <div>
                    <span class="section-label">6. Choice Form Status</span>
                    <h2>Current submission status and deadline</h2>
                </div>
                <p>This section displays the latest configured choice form period and remaining time.</p>
            </div>

            <div class="guide-card-grid">
                <article class="guide-card guide-card-compact">
                    <h3>Choice Form Status</h3>
                    <p class="status-text"><?= e($choiceStatus) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <h3>Start Date</h3>
                    <p><?= e($startDateLabel) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <h3>Deadline</h3>
                    <p><?= e($deadlineLabel) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <h3>Maximum Choices</h3>
                    <p><?= e($maxChoicesLabel) ?></p>
                </article>
                <article class="guide-card guide-card-compact">
                    <h3>Remaining Time</h3>
                    <p id="remaining-time">
                        <?= e($remainingSeconds !== null ? ($remainingSeconds > 0 ? gmdate('H:i:s', $remainingSeconds) : 'Closing soon') : 'Not scheduled') ?>
                    </p>
                </article>
            </div>
        </section>

        <section id="departments" class="guide-section">
            <div class="guide-section-header">
                <div>
                    <span class="section-label">7. Colleges & Departments</span>
                    <h2>Active academic options</h2>
                </div>
                <p>The list below shows active colleges and their available departments from the current database
                    catalog.</p>
            </div>

            <?php if (!$colleges): ?>
                <div class="guide-alert">
                    <p>No active colleges are currently available.</p>
                </div>
            <?php else: ?>
                <div class="college-list">
                    <?php foreach ($colleges as $index => $college): ?>
                        <?php $collegeClass = ['blue', 'purple', 'orange'][$index % 3]; ?>
                        <details class="college-item <?= e($collegeClass) ?>">
                            <summary class="college-button"><?= e($college['college_name']) ?></summary>
                            <?php if (!empty($college['description'])): ?>
                                <p class="college-description"><?= e($college['description']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($college['departments'])): ?>
                                <ul class="department-list">
                                    <?php foreach ($college['departments'] as $department): ?>
                                        <li>
                                            <?= e($department['department_name']) ?>
                                            <?php if (!empty($department['department_code'])): ?>
                                                <span class="department-code">(<?= e($department['department_code']) ?>)</span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <div class="department-list empty">No active departments are currently available for this college.
                                </div>
                            <?php endif; ?>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <footer class="footer">
        <div class="footer-grid">
            <div class="footer-brand">
                <div class="footer-brand-logo">
                    <img src="<?= e(getDashboardLogoUrl()) ?>" alt="Mekdela Amba University Logo" />
                </div>
                <p class="footer-copyright"><?= e(getDashboardCopyrightText()) ?></p>
                <p class="footer-developer-credit">Developed by:- Getaneh Markie Yeshanew | Department of Computer
                    Science</p>
            </div>
        </div>
    </footer>

    <script src="user-guide.js"></script>
    <script>
        (function () {
            const remainingEl = document.getElementById('remaining-time');
            const status = <?= json_encode($choiceStatus) ?>;
            const startDate = <?= json_encode($period['start_date'] ?? null) ?>;
            const deadline = <?= json_encode($period['deadline'] ?? null) ?>;
            let target = null;

            if (status === 'OPEN' && deadline) {
                target = new Date(deadline.replace(' ', 'T'));
            } else if (status === 'NOT STARTED' && startDate) {
                target = new Date(startDate.replace(' ', 'T'));
            }

            if (!target || !remainingEl) {
                return;
            }

            function updateCountdown() {
                const now = new Date();
                const delta = Math.floor((target.getTime() - now.getTime()) / 1000);
                if (delta <= 0) {
                    remainingEl.textContent = 'Deadline has passed';
                    return;
                }
                const hours = String(Math.floor(delta / 3600)).padStart(2, '0');
                const minutes = String(Math.floor((delta % 3600) / 60)).padStart(2, '0');
                const seconds = String(delta % 60).padStart(2, '0');
                remainingEl.textContent = hours + ':' + minutes + ':' + seconds;
            }

            updateCountdown();
            window.setInterval(updateCountdown, 1000);
        })();
    </script>
</body>

</html>