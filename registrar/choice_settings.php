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
$currentPeriod = null;
$activeDepartmentCount = getActiveDepartmentCount($pdo);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireValidCsrf();

        $isOpen = isset($_POST['is_open']) ? 1 : 0;
        $startDate = trim((string) ($_POST['start_date'] ?? '')) ?: null;
        $deadline = trim((string) ($_POST['deadline'] ?? '')) ?: null;
        $maxChoices = $activeDepartmentCount;

        if ($activeDepartmentCount < 1) {
            $errors[] = 'There are no active departments available for placement choices.';
        }

        $startDateObject = $startDate ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $startDate) : null;
        $deadlineObject = $deadline ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $deadline) : null;
        if (!$startDateObject || !$deadlineObject) {
            $errors[] = 'Start date and deadline are required and must be valid.';
        } elseif ($deadlineObject <= $startDateObject) {
            $errors[] = 'Deadline must be later than the start date.';
        }

        if (!$errors) {
            $startDate = $startDateObject->format('Y-m-d H:i:s');
            $deadline = $deadlineObject->format('Y-m-d H:i:s');
            $now = new DateTimeImmutable();
            $status = !$isOpen || $deadlineObject < $now
                ? 'choice_closed'
                : ($now < $startDateObject ? 'not_started' : 'choice_open');

            $stmt = $pdo->prepare('INSERT INTO placement_periods (is_open, start_date, deadline, max_choices, status, created_by) VALUES (:is_open, :start_date, :deadline, :max_choices, :status, :created_by)');
            $stmt->execute([
                ':is_open' => $isOpen,
                ':start_date' => $startDate,
                ':deadline' => $deadline,
                ':max_choices' => $maxChoices,
                ':status' => $status,
                ':created_by' => (int) $user['id'],
            ]);
            auditLog($pdo, 'CHOICE_SETTINGS_SAVED', 'placement_periods', (int) $pdo->lastInsertId(), 'Registrar saved choice settings: is_open=' . $isOpen . ', max_choices=' . $maxChoices);
            $message = 'Choice settings saved successfully.';
        }
    }

    $currentPeriod = $pdo->query('SELECT * FROM placement_periods ORDER BY created_at DESC, id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($currentPeriod) {
        $currentPeriod['max_choices'] = $activeDepartmentCount;
        $currentPeriod['start_date'] = $currentPeriod['start_date'] ? str_replace(' ', 'T', (string) $currentPeriod['start_date']) : '';
        $currentPeriod['deadline'] = $currentPeriod['deadline'] ? str_replace(' ', 'T', (string) $currentPeriod['deadline']) : '';
        $now = new DateTimeImmutable();
        $start = $currentPeriod['start_date'] ? new DateTimeImmutable((string) $currentPeriod['start_date']) : null;
        $deadline = $currentPeriod['deadline'] ? new DateTimeImmutable((string) $currentPeriod['deadline']) : null;
        $currentPeriod['display_status'] = !(int) $currentPeriod['is_open'] || ($deadline && $deadline < $now)
            ? 'choice_closed'
            : (($start && $now < $start) ? 'not_started' : 'choice_open');
    }
} catch (Throwable $exception) {
    error_log('Registrar choice settings error: ' . $exception->getMessage());
    $errors[] = 'Unable to save or load choice settings at this time.';
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choice Settings | Registrar | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        .settings-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1rem;
        }

        .settings-field {
            display: grid;
            gap: .45rem;
        }

        .settings-field input {
            width: 100%;
            padding: .72rem;
            border: 1px solid #d1d9e2;
            border-radius: 6px;
        }

        .settings-field input[type="checkbox"] {
            width: auto;
        }

        .settings-summary {
            width: 100%;
            border-collapse: collapse;
        }

        .settings-summary th,
        .settings-summary td {
            padding: .75rem;
            border-bottom: 1px solid #e6edf3;
            text-align: left;
        }

        .settings-summary th {
            width: 35%;
            background: #f4f7fa;
        }

        .settings-print-action {
            margin-left: auto;
        }

        @media(max-width:900px) {
            .settings-grid {
                grid-template-columns: 1fr;
            }
        }

        @media print {

            .sidebar,
            .settings-print-action,
            .settings-form-actions {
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
            <?php $pageTitle = 'Choice Settings';
            $pageEyebrow = 'Placement period control';
            $registrarHeaderIcon = 'fa-calendar-days';
            include __DIR__ . '/includes/header.php'; ?>
            <div class="section-header" style="display:flex; align-items:center;">
                <div>
                    <h2>Placement Period Settings</h2>
                    <p>Open or close the choice form and set its deadline.</p>
                </div><button class="button-small settings-print-action" type="button" onclick="window.print()"><i
                        class="fa-solid fa-file-pdf"></i> Print / Save PDF</button>
            </div>

            <?php if ($message): ?>
                <div class="alert success"><?= e($message) ?></div><?php endif; ?>
            <?php foreach ($errors as $error): ?>
                <div class="alert error"><?= e($error) ?></div><?php endforeach; ?>

            <section class="card">
                <form method="post" style="display:grid; gap:1rem">
                    <?= csrfField() ?>
                    <div class="settings-grid">
                        <label class="settings-field">Choice Form Open
                            <span><input type="checkbox" name="is_open" value="1" <?= $currentPeriod && (int) $currentPeriod['is_open'] === 1 ? 'checked' : '' ?>> Enable student submissions</span>
                        </label>
                        <label class="settings-field">Maximum Choices
                            <input type="number" value="<?= e((string) max(1, $activeDepartmentCount)) ?>" readonly>
                            <small>Automatically includes all <?= e((string) $activeDepartmentCount) ?> active
                                departments.</small>
                        </label>
                    </div>
                    <div class="settings-grid">
                        <label class="settings-field">Start Date
                            <input type="datetime-local" name="start_date"
                                value="<?= e($currentPeriod['start_date'] ?? '') ?>" required>
                        </label>
                        <label class="settings-field">Deadline
                            <input type="datetime-local" name="deadline"
                                value="<?= e($currentPeriod['deadline'] ?? '') ?>" required>
                        </label>
                    </div>
                    <div class="settings-form-actions"><button class="button primary" type="submit">Save
                            Settings</button></div>
                </form>
            </section>

            <section class="card" style="margin-top:1.5rem">
                <div class="section-header">
                    <h2>Latest Placement Period</h2>
                </div>
                <table class="settings-summary">
                    <tbody>
                        <tr>
                            <th>Current Status</th>
                            <td><?= e($currentPeriod ? (str_replace('_', ' ', ucfirst((string) ($currentPeriod['display_status'] ?? 'choice_closed')))) : 'No period configured') ?>
                            </td>
                        </tr>
                        <tr>
                            <th>Choice Form Open</th>
                            <td><?= e($currentPeriod ? ((int) $currentPeriod['is_open'] === 1 ? 'Yes' : 'No') : '-') ?>
                            </td>
                        </tr>
                        <tr>
                            <th>Start Date</th>
                            <td><?= e($currentPeriod['start_date'] ?? '-') ?></td>
                        </tr>
                        <tr>
                            <th>Deadline</th>
                            <td><?= e($currentPeriod['deadline'] ?? '-') ?></td>
                        </tr>
                        <tr>
                            <th>Maximum Choices</th>
                            <td><?= e((string) ($currentPeriod['max_choices'] ?? '-')) ?></td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>