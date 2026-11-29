<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/security.php';

ensureRole('registrar_officer');
$user = getCurrentUser();
$pdo = getPDO();

$message = '';
$messageType = 'success';
$errors = [];
$rules = [];
$academicYears = [];
$activeDepartmentCount = 0;
$selectedAcademicYearId = null;
$editingRuleId = null;
$editingRule = null;

try {
    $activeDepartmentCount = getActiveDepartmentCount($pdo);
    $configuredMaxChoices = $activeDepartmentCount;
    $academicYears = getAcademicYears($pdo);

    if (isset($_SESSION['placement_rules_message'])) {
        $message = (string) $_SESSION['placement_rules_message'];
        $messageType = (string) ($_SESSION['placement_rules_message_type'] ?? 'success');
        unset($_SESSION['placement_rules_message'], $_SESSION['placement_rules_message_type']);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['academic_year_id'])) {
        $selectedAcademicYearId = filter_var($_GET['academic_year_id'], FILTER_VALIDATE_INT) ?: null;
    }
    if (!$selectedAcademicYearId && $academicYears) {
        $selectedAcademicYearId = (int) $academicYears[0]['id'];
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireValidCsrf();

        if (isset($_POST['action'])) {
            $action = trim((string) $_POST['action']);
            $ruleId = filter_var($_POST['rule_id'] ?? '', FILTER_VALIDATE_INT);
            $academicYearId = filter_var($_POST['academic_year_id'] ?? '', FILTER_VALIDATE_INT);

            if (!$ruleId || !$academicYearId || !in_array($action, ['activate', 'deactivate', 'delete'], true)) {
                throw new InvalidArgumentException('Invalid placement rule request.');
            }

            $rule = getPlacementRuleById($pdo, (int) $ruleId);
            if (!$rule || (int) $rule['academic_year_id'] !== (int) $academicYearId) {
                throw new InvalidArgumentException('Placement rule not found.');
            }

            if ($action === 'activate') {
                activatePlacementRule($pdo, (int) $ruleId, (int) $academicYearId);
                auditLog($pdo, 'PLACEMENT_RULE_ACTIVATED', 'placement_rules', (int) $ruleId, 'Registrar activated placement rule for academic year ' . $academicYearId);
                $message = 'Placement rule activated successfully.';
            } elseif ($action === 'deactivate') {
                deactivatePlacementRule($pdo, (int) $ruleId);
                auditLog($pdo, 'PLACEMENT_RULE_DEACTIVATED', 'placement_rules', (int) $ruleId, 'Registrar deactivated placement rule for academic year ' . $academicYearId);
                $message = 'Placement rule deactivated successfully.';
            } else {
                deletePlacementRule($pdo, (int) $ruleId);
                auditLog($pdo, 'PLACEMENT_RULE_DELETED', 'placement_rules', (int) $ruleId, 'Registrar deleted placement rule for academic year ' . $academicYearId);
                $message = 'Placement rule deleted successfully.';
            }
        } else {
            $academicYearLabel = trim((string) ($_POST['academic_year_label'] ?? ''));
            $minCgpa = filter_var($_POST['min_cgpa'] ?? '', FILTER_VALIDATE_FLOAT);
            $maxChoices = $configuredMaxChoices;
            $tieBreaker = trim((string) ($_POST['tie_breaker'] ?? ''));
            $notes = trim((string) ($_POST['eligibility_notes'] ?? ''));
            $ruleId = filter_var($_POST['rule_id'] ?? '', FILTER_VALIDATE_INT);

            if ($academicYearLabel === '') {
                $errors[] = 'Please enter an academic record, for example 2026/2027.';
            }
            if ($minCgpa === false || $minCgpa < 0 || $minCgpa > 4.00) {
                $errors[] = 'Minimum CGPA must be a valid value between 0.00 and 4.00.';
            }
            if ($activeDepartmentCount < 1) {
                $errors[] = 'There are no active departments available for placement choices.';
            }
            if (!in_array($tieBreaker, ['highest_cgpa', 'earliest_submission', 'random'], true)) {
                $errors[] = 'Please select a valid tie breaker method.';
            }
            if (mb_strlen($notes) > 2000) {
                $errors[] = 'Eligibility notes must be 2000 characters or fewer.';
            }

            if (!$errors) {
                $academicYearId = findOrCreateAcademicYear($pdo, $academicYearLabel);
                $selectedAcademicYearId = $academicYearId;
                if ($ruleId) {
                    updatePlacementRule($pdo, (int) $ruleId, (float) $minCgpa, $maxChoices, $tieBreaker, $notes ?: null);
                    auditLog($pdo, 'PLACEMENT_RULE_UPDATED', 'placement_rules', (int) $ruleId, 'Registrar updated placement rule for academic record ' . $academicYearLabel);
                    $message = 'Placement rule updated successfully.';
                } else {
                    $newRuleId = createPlacementRule($pdo, $academicYearId, (float) $minCgpa, $maxChoices, $tieBreaker, $notes ?: null, (int) $user['id']);
                    auditLog($pdo, 'PLACEMENT_RULE_CREATED', 'placement_rules', $newRuleId, 'Registrar created placement rule for academic record ' . $academicYearLabel);
                    $message = 'Placement rule saved successfully.';
                }
            }
        }
    }

    if ($selectedAcademicYearId) {
        $rules = getPlacementRulesByAcademicYear($pdo, (int) $selectedAcademicYearId);
        if (isset($_GET['edit']) && $_GET['edit']) {
            $editingRuleId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
            if ($editingRuleId) {
                $editingRule = getPlacementRuleById($pdo, (int) $editingRuleId);
                if (!$editingRule || (int) $editingRule['academic_year_id'] !== (int) $selectedAcademicYearId) {
                    $errors[] = 'Rule not found or belongs to a different academic year.';
                    $editingRule = null;
                    $editingRuleId = null;
                }
            }
        }
    }
} catch (Throwable $exception) {
    error_log('Registrar placement rules error: ' . $exception->getMessage());
    $errors[] = $exception instanceof InvalidArgumentException
        ? $exception->getMessage()
        : 'Unable to save or load placement rules at this time.';
}

$activeRuleCount = array_reduce($rules, static fn(int $count, array $rule): int => $count + ($rule['status'] === 'active' ? 1 : 0), 0);
$selectedYearLabel = '';
foreach ($academicYears as $year) {
    if ((int) $year['id'] === (int) $selectedAcademicYearId) {
        $selectedYearLabel = (string) $year['year_label'];
        break;
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Placement Rules | Registrar | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        .rule-form {
            display: grid;
            gap: 1rem;
        }

        .rule-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 1rem;
        }

        .rule-field {
            display: grid;
            gap: .45rem;
        }

        .rule-field input,
        .rule-field select,
        .rule-field textarea {
            width: 100%;
            padding: .72rem;
            border: 1px solid #d1d9e2;
            border-radius: 6px;
        }

        .rule-field textarea {
            min-height: 100px;
            resize: vertical;
        }

        .rule-actions {
            display: flex;
            gap: .65rem;
            flex-wrap: wrap;
        }

        .table-wrap {
            overflow-x: auto;
        }

        .rules-table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
        }

        .rules-table th,
        .rules-table td {
            padding: .75rem;
            border-bottom: 1px solid #e6edf3;
            text-align: left;
        }

        .rules-table th {
            background: #f4f7fa;
        }

        .status-badge {
            display: inline-block;
            padding: .35rem .65rem;
            border-radius: 999px;
            font-weight: 700;
        }

        .status-badge.active {
            background: #d1fae5;
            color: #065f46;
        }

        .status-badge.inactive {
            background: #e5e7eb;
            color: #4b5563;
        }

        .button-small {
            padding: .48rem .7rem;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background: #fff;
            color: #1e3a5f;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
        }

        .button-danger {
            color: #991b1b;
            border-color: #fecaca;
        }

        .button-success {
            color: #166534;
            border-color: #bbf7d0;
        }

        .edit-banner {
            margin-bottom: 1rem;
            padding: .8rem 1rem;
            border-left: 4px solid #f59e0b;
            background: #fffbeb;
        }

        .rules-print-action {
            margin-left: auto;
        }

        @media(max-width:900px) {
            .rule-grid {
                grid-template-columns: 1fr;
            }
        }

        @media print {

            .sidebar,
            .rules-print-action,
            .rule-form,
            .rule-actions {
                display: none !important;
            }

            .main-area {
                margin: 0 !important;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Placement Rules';
            $pageEyebrow = 'Placement management';
            $registrarHeaderIcon = 'fa-gavel';
            include __DIR__ . '/includes/header.php'; ?>
            <div class="section-header" style="display:flex; align-items:center;">
                <div>
                    <h2>Define Placement Rules</h2>
                    <p>Configure eligibility and tie-breaking for academic records.</p>
                </div>
                <button class="button-small rules-print-action" type="button" onclick="window.print()"><i
                        class="fa-solid fa-file-pdf"></i> Print / Save PDF</button>
            </div>

            <?php if ($message): ?>
                <div class="alert <?= $messageType === 'success' ? 'success' : 'error' ?>"><?= e($message) ?></div>
            <?php endif; ?>
            <?php foreach ($errors as $error): ?>
                <div class="alert error"><?= e($error) ?></div><?php endforeach; ?>

            <?php if ($editingRule): ?>
                <div class="edit-banner">Editing rule #<?= e((string) $editingRule['id']) ?> for
                    <?= e($selectedYearLabel) ?></div><?php endif; ?>

            <section class="card">
                <form method="post" class="rule-form">
                    <?= csrfField() ?>
                    <?php if ($editingRule): ?><input type="hidden" name="rule_id"
                            value="<?= e((string) $editingRule['id']) ?>"><?php endif; ?>
                    <label class="rule-field">Academic Record
                        <input type="text" name="academic_year_label"
                            value="<?= e($editingRule ? $selectedYearLabel : $selectedYearLabel) ?>"
                            placeholder="Example: 2026/2027" <?= $editingRule ? 'readonly' : 'required' ?>>
                    </label>
                    <div class="rule-grid">
                        <label class="rule-field">Minimum CGPA
                            <input type="number" name="min_cgpa" step="0.01" min="0" max="4" required
                                value="<?= e((string) ($editingRule['min_cgpa'] ?? '2.00')) ?>">
                        </label>
                        <label class="rule-field">Maximum Choices
                            <input type="number" name="max_choices" value="<?= e((string) $configuredMaxChoices) ?>"
                                readonly>
                            <small>Includes all <?= e((string) $activeDepartmentCount) ?> active departments.</small>
                        </label>
                        <label class="rule-field">Tie Breaker
                            <select name="tie_breaker" required>
                                <option value="">Select tie breaker</option>
                                <option value="highest_cgpa" <?= ($editingRule['tie_breaker'] ?? '') === 'highest_cgpa' ? 'selected' : '' ?>>Highest CGPA</option>
                                <option value="earliest_submission" <?= ($editingRule['tie_breaker'] ?? '') === 'earliest_submission' ? 'selected' : '' ?>>Earliest Submission</option>
                                <option value="random" <?= ($editingRule['tie_breaker'] ?? '') === 'random' ? 'selected' : '' ?>>Random</option>
                            </select>
                        </label>
                    </div>
                    <label class="rule-field">Eligibility Notes
                        <textarea name="eligibility_notes" maxlength="2000"
                            placeholder="Optional eligibility notes..."><?= e($editingRule['eligibility_notes'] ?? '') ?></textarea>
                    </label>
                    <div class="rule-actions">
                        <button class="button primary"
                            type="submit"><?= $editingRule ? 'Update Rule' : 'Create Placement Rule' ?></button>
                        <?php if ($editingRule): ?><a class="button-small"
                                href="placement_rules.php?academic_year_id=<?= e((string) $selectedAcademicYearId) ?>">Cancel</a><?php endif; ?>
                    </div>
                </form>
            </section>

            <section class="card" style="margin-top:1.5rem">
                <div class="section-header">
                    <div>
                        <h2>Saved Rules</h2>
                        <p>Academic Record: <?= e($selectedYearLabel ?: 'None') ?></p>
                    </div><span><?= e((string) count($rules)) ?> rule(s), <?= e((string) $activeRuleCount) ?>
                        active</span>
                </div>
                <?php if (!$rules): ?>
                    <p>No placement rules configured for this academic record.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="rules-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Minimum CGPA</th>
                                    <th>Maximum Choices</th>
                                    <th>Tie Breaker</th>
                                    <th>Status</th>
                                    <th>Created By</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rules as $rule): ?>
                                    <tr>
                                        <td><?= e((string) $rule['id']) ?></td>
                                        <td><?= e(number_format((float) $rule['min_cgpa'], 2)) ?></td>
                                        <td><?= e((string) ($rule['status'] === 'active' ? $configuredMaxChoices : $rule['max_choices'])) ?>
                                        </td>
                                        <td><?= e(str_replace('_', ' ', ucfirst((string) $rule['tie_breaker']))) ?></td>
                                        <td><span
                                                class="status-badge <?= e((string) $rule['status']) ?>"><?= e(ucfirst((string) $rule['status'])) ?></span>
                                        </td>
                                        <td><?= e((string) ($rule['created_by_name'] ?? 'System')) ?></td>
                                        <td>
                                            <div class="rule-actions">
                                                <a class="button-small"
                                                    href="placement_rules.php?academic_year_id=<?= e((string) $selectedAcademicYearId) ?>&edit=<?= e((string) $rule['id']) ?>">Edit</a>
                                                <?php if ($rule['status'] === 'inactive'): ?>
                                                    <form method="post"><input type="hidden" name="csrf_token"
                                                            value="<?= e(getCsrfToken()) ?>"><input type="hidden" name="action"
                                                            value="activate"><input type="hidden" name="rule_id"
                                                            value="<?= e((string) $rule['id']) ?>"><input type="hidden"
                                                            name="academic_year_id"
                                                            value="<?= e((string) $selectedAcademicYearId) ?>"><button
                                                            class="button-small button-success" type="submit"
                                                            onclick="return confirm('Activate this rule?');">Activate</button>
                                                    </form>
                                                <?php else: ?>
                                                    <form method="post"><input type="hidden" name="csrf_token"
                                                            value="<?= e(getCsrfToken()) ?>"><input type="hidden" name="action"
                                                            value="deactivate"><input type="hidden" name="rule_id"
                                                            value="<?= e((string) $rule['id']) ?>"><input type="hidden"
                                                            name="academic_year_id"
                                                            value="<?= e((string) $selectedAcademicYearId) ?>"><button
                                                            class="button-small button-danger" type="submit"
                                                            onclick="return confirm('Deactivate this rule?');">Deactivate</button>
                                                    </form>
                                                <?php endif; ?>
                                                <form method="post"><input type="hidden" name="csrf_token"
                                                        value="<?= e(getCsrfToken()) ?>"><input type="hidden" name="action"
                                                        value="delete"><input type="hidden" name="rule_id"
                                                        value="<?= e((string) $rule['id']) ?>"><input type="hidden"
                                                        name="academic_year_id"
                                                        value="<?= e((string) $selectedAcademicYearId) ?>"><button
                                                        class="button-small button-danger" type="submit"
                                                        onclick="return confirm('Delete this rule permanently?');">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>