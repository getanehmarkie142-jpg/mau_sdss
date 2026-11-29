<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/merit.php';

requireRole('student');
$user = getCurrentUser();

$pageTitle = 'Merit Calculator';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="stylesheet" href="/mau_sdss/assets/css/merit-calculator.css">
    <link rel="stylesheet" href="/mau_sdss/assets/css/dashboard.css?v=20260923-student-portal">
</head>

<body>
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Merit Calculator</p>
                    <h1 class="page-title">Mekdela Amba University - Merit Calculator</h1>
                </div>
            </header>

            <section class="card merit-card">
                <div class="merit-grid">
                    <form id="meritForm" class="merit-form">
                        <label>Student Type
                            <select id="studentType" name="student_type" aria-label="Student Type">
                                <option value="first_semester">First Semester Only</option>
                                <option value="full_first_year">Full First Year</option>
                            </select>
                        </label>

                        <div id="gpaGroup">
                            <label id="sgpaLabel">SGPA
                                <input id="gpaInput" name="gpa" type="number" min="0" max="4" step="0.01"
                                    placeholder="0.00 - 4.00" required>
                            </label>
                        </div>

                        <label>ESSLCE / Remedial
                            <input id="entranceInput" name="entrance" type="number" min="0" max="100" step="0.01"
                                placeholder="0 - 100" required>
                        </label>

                        <label>CoC
                            <input id="cocInput" name="coc" type="number" min="0" max="30" step="0.01"
                                placeholder="0 - 100" required>
                        </label>

                        <div class="form-actions">
                            <button id="calcBtn" type="button" class="button primary">Calculate Merit</button>
                            <button id="checkBtn" type="button" class="button" disabled>Check Eligible
                                Departments</button>
                        </div>
                    </form>

                    <div class="result-panel">
                        <div class="score-progress" id="scoreProgress" role="img" aria-label="Merit score progress">
                            <svg width="160" height="160" viewBox="0 0 100 100">
                                <circle cx="50" cy="50" r="45" class="bg" stroke-width="8" fill="none"></circle>
                                <circle cx="50" cy="50" r="45" class="fg" stroke-width="8" fill="none"
                                    stroke-dasharray="282.6" stroke-dashoffset="282.6"></circle>
                                <text x="50" y="55" text-anchor="middle" class="score-text" id="scoreText">0.00%</text>
                            </svg>
                        </div>

                        <div class="breakdown" id="breakdown">
                            <h3>Merit Breakdown</h3>
                            <div class="line"><span>GPA Contribution</span><span id="gpaCon">0.00 / 50</span></div>
                            <div class="line"><span>ESSLCE Contribution</span><span id="entranceCon">0.00 / 20</span>
                            </div>
                            <div class="line"><span>CoC Contribution</span><span id="cocCon">0.00 / 30</span></div>
                            <div class="total"><strong>Total</strong><strong id="totalCon">0.00 / 100</strong></div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="card" id="eligibleSection" style="display:none;">
                <h2>Departments You Are Eligible For</h2>
                <div id="departmentsList" class="departments-list"></div>
            </section>

        </main>
    </div>
    <?php include __DIR__ . '/_footer.php'; ?>

    <script src="/mau_sdss/assets/js/merit-calculator.js" type="module"></script>
</body>

</html>