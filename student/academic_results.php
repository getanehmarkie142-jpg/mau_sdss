<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/academic_results.php';

requireRole('student');
$user = getCurrentUser();
$errorMessage = '';
$studentRecord = null;
$academicResult = null;
$eligibleDepartments = [];

try {
    $pdo = getPDO();
    $studentRecord = getStudentProfile($pdo, $user['id']);
    if (!$studentRecord) {
        throw new RuntimeException('Student profile not found.');
    }

    $academicResult = getLatestAcademicResult($pdo, $user['id']);
    if ($academicResult && $academicResult['calculation_status'] === 'calculated') {
        $eligibleDepartments = getEligibleDepartments($pdo, (float) $academicResult['merit_score']);
    }
} catch (Throwable $e) {
    error_log('Academic results page error: ' . $e->getMessage());
    $errorMessage = 'Unable to load academic results. Please refresh the page or contact support.';
}

function formatValue(mixed $value, string $default = '0.00'): string
{
    if ($value === null || $value === '') {
        return $default;
    }
    return number_format((float) $value, 2, '.', '');
}

$currentStudentType = $academicResult['student_type'] ?? 'first_semester';
$currentEntranceType = $academicResult['entrance_type'] ?? 'esslce';
$currentFirstSemesterSgpa = formatValue($academicResult['first_semester_sgpa'] ?? 0.00);
$currentOtherFirstYearGpa = formatValue($academicResult['other_first_year_gpa'] ?? 0.00);
$currentEsslceResult = formatValue($academicResult['esslce_result'] ?? 0.00);
$currentRemedialResult = formatValue($academicResult['remedial_result'] ?? 0.00);
$currentCocResult = formatValue($academicResult['coc_result'] ?? 0.00);
$currentMeritScore = $academicResult['merit_score'] ?? null;
$officialMeritLabel = $currentMeritScore !== null ? number_format((float) $currentMeritScore, 2) : 'N/A';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Academic Results - MAU SDSS</title>
    <link rel="stylesheet" href="/mau_sdss/assets/css/dashboard.css?v=20260923-student-portal">
    <link rel="stylesheet" href="/mau_sdss/assets/css/academic-results.css">
</head>

<body>
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Academic Results</p>
                    <h1 class="page-title">Student Merit, Eligibility &amp; Departments</h1>
                </div>
            </header>

            <?php if ($errorMessage): ?>
                <div class="alert error"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <section class="card academic-grid">
                <div class="form-panel">
                    <div class="section-header">
                        <div>
                            <h2>Academic Record</h2>
                            <p>Fill your official academic and entrance values. The server will calculate the final
                                Merit Score.</p>
                        </div>
                        <span class="badge status-info">Official result stored on server</span>
                    </div>

                    <form id="academicForm" class="academic-form" autocomplete="off">
                        <input type="hidden" name="csrf_token"
                            value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">

                        <label for="studentType">Student Type</label>
                        <select id="studentType" name="student_type" required>
                            <option value="first_semester" <?= $currentStudentType === 'first_semester' ? 'selected' : '' ?>>First Semester Placed Student</option>
                            <option value="other_first_year" <?= $currentStudentType === 'other_first_year' ? 'selected' : '' ?>>Other First-Year Student</option>
                        </select>

                        <label for="entranceType">Entrance Result Type</label>
                        <select id="entranceType" name="entrance_type" required>
                            <option value="esslce" <?= $currentEntranceType === 'esslce' ? 'selected' : '' ?>>ESSLCE
                                Student</option>
                            <option value="remedial" <?= $currentEntranceType === 'remedial' ? 'selected' : '' ?>>Remedial
                                Student</option>
                        </select>

                        <div class="input-row">
                            <div class="field-group">
                                <label for="firstSemesterSgpa">First Semester SGPA</label>
                                <input id="firstSemesterSgpa" name="first_semester_sgpa" type="number" min="0" max="4"
                                    step="0.01" value="<?= $currentFirstSemesterSgpa ?>" required>
                                <small class="field-note">0.00 - 4.00. Only valid for First Semester students. Other
                                    First-Year students must keep this field at 0.00.</small>
                            </div>
                            <div class="field-group">
                                <label for="otherFirstYearGpa">Other First-Year GPA</label>
                                <input id="otherFirstYearGpa" name="other_first_year_gpa" type="number" min="0" max="4"
                                    step="0.01" value="<?= $currentOtherFirstYearGpa ?>" required>
                                <small class="field-note">0.00 - 4.00. Only valid for Other First-Year students. First
                                    Semester students must keep this field at 0.00.</small>
                            </div>
                        </div>

                        <div class="input-row">
                            <div class="field-group">
                                <label for="esslceResult">ESSLCE Result</label>
                                <input id="esslceResult" name="esslce_result" type="number" min="0" max="100"
                                    step="0.01" value="<?= $currentEsslceResult ?>" required>
                                <small class="field-note">0 - 100. Only valid for ESSLCE students. Remedial students
                                    must keep this field at 0.</small>
                            </div>
                            <div class="field-group">
                                <label for="remedialResult">Remedial Result</label>
                                <input id="remedialResult" name="remedial_result" type="number" min="0" max="100"
                                    step="0.01" value="<?= $currentRemedialResult ?>" required>
                                <small class="field-note">0 - 100. Only valid for Remedial students. ESSLCE students
                                    must keep this field at 0.</small>
                            </div>
                        </div>

                        <div class="field-group">
                            <label for="cocResult">CoC Result</label>
                            <input id="cocResult" name="coc_result" type="number" min="0" max="30" step="0.01"
                                value="<?= $currentCocResult ?>" required>
                            <small class="field-note">0 - 100. The official CoC contribution is 30% of your
                                score.</small>
                        </div>

                        <div id="formMessage" class="form-message"></div>
                        <div class="form-actions">
                            <button type="submit" class="button primary">Calculate Merit</button>
                            <button type="button" id="previewButton" class="button secondary">Preview Only</button>
                        </div>
                    </form>
                </div>

                <div class="result-panel">
                    <div class="result-card">
                        <div class="result-summary">
                            <div>
                                <span class="label">Official Merit Score</span>
                                <strong
                                    id="officialMerit"><?= htmlspecialchars($officialMeritLabel, ENT_QUOTES, 'UTF-8') ?>%</strong>
                            </div>
                            <div class="status-chip status-success">
                                <?= $academicResult ? htmlspecialchars(ucfirst(str_replace('_', ' ', $academicResult['calculation_status'])), ENT_QUOTES, 'UTF-8') : 'Awaiting Save' ?>
                            </div>
                        </div>

                        <div class="breakdown-card">
                            <div class="breakline"><span>GPA Contribution</span><span id="gpaContribution">0.00 /
                                    50</span></div>
                            <div class="breakline"><span>Entrance Contribution</span><span
                                    id="entranceContribution">0.00 / 20</span></div>
                            <div class="breakline"><span>CoC Contribution</span><span id="cocContribution">0.00 /
                                    30</span></div>
                            <div class="breakline total"><span>Total Merit</span><span id="previewTotal">0.00 /
                                    100</span></div>
                        </div>

                        <div class="eligibility-card">
                            <h3>Eligibility Rules</h3>
                            <ul>
                                <li>First Semester uses SGPA only; Other First-Year uses GPA only.</li>
                                <li>ESSLCE and Remedial are mutually exclusive.</li>
                                <li>CoC adds 30% to the final merit score.</li>
                                <li>The official score is always calculated on the server.</li>
                            </ul>
                        </div>
                    </div>

                    <div class="eligible-section" id="eligibleContainer">
                        <h3>Eligible Departments</h3>
                        <div id="eligibleDepartments">
                            <?php if ($eligibleDepartments): ?>
                                <?php foreach ($eligibleDepartments as $dept): ?>
                                    <div class="department-card">
                                        <div class="department-name">
                                            <?= htmlspecialchars($dept['department_name'], ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                        <div class="department-meta">
                                            <span><?= htmlspecialchars($dept['department_code'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <span><?= htmlspecialchars($dept['college_name'] ?: 'College not set', ENT_QUOTES, 'UTF-8') ?></span>
                                            <span>Min Merit: <?= number_format($dept['min_merit_score'], 2) ?>%</span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="empty-state">No eligible departments have been calculated yet.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </section>
        </main>
    </div>
    <?php include __DIR__ . '/_footer.php'; ?>

    <script src="/mau_sdss/assets/js/academic-results.js" type="module"></script>
</body>

</html>