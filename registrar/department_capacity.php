<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/auth.php';

requireRegistrarOfficer();
$user = getCurrentUser();
$pdo = getPDO();
$canEdit = hasPermission('department_capacity_restriction_edit');
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$canEdit) {
            http_response_code(403);
            throw new RuntimeException('You do not have permission to edit Registrar capacity restrictions.');
        }
        if (!verifyCsrfToken()) {
            throw new InvalidArgumentException('Invalid request token. Please refresh and try again.');
        }

        $departmentId = filter_var($_POST['department_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $action = (string) ($_POST['action'] ?? 'update_limit');
        if ($departmentId === false || !in_array($action, ['update_dh_capacity', 'update_limit'], true)) {
            throw new InvalidArgumentException('Invalid department capacity request.');
        }

        if ($action === 'update_dh_capacity') {
            $capacity = filter_var($_POST['dh_capacity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
            if ($capacity === false) {
                throw new InvalidArgumentException('Department Head capacity must be a whole number from 0 to 100,000.');
            }
            $stmt = $pdo->prepare('UPDATE departments SET capacity = :capacity WHERE id = :id');
            $stmt->execute([':capacity' => $capacity, ':id' => (int) $departmentId]);
        } else {
            $rawLimit = trim((string) ($_POST['registrar_capacity_limit'] ?? ''));
            $limit = $rawLimit === '' ? null : filter_var($rawLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
            if ($rawLimit !== '' && $limit === false) {
                throw new InvalidArgumentException('Maximum capacity must be blank or a whole number from 0 to 100,000.');
            }
            $stmt = $pdo->prepare('UPDATE departments SET registrar_capacity_limit = :capacity WHERE id = :id');
            $stmt->execute([':capacity' => $limit, ':id' => (int) $departmentId]);
        }
        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM departments WHERE id = :id LIMIT 1');
            $exists->execute([':id' => (int) $departmentId]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('The selected department does not exist.');
            }
        }
        $message = $action === 'update_dh_capacity'
            ? 'Department Head capacity updated successfully.'
            : 'Registrar capacity restriction updated successfully.';
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
        $messageType = 'error';
    } catch (InvalidArgumentException $exception) {
        $message = $exception->getMessage();
        $messageType = 'error';
    } catch (Throwable $exception) {
        error_log('Registrar department capacity error: ' . $exception->getMessage());
        $message = 'Unable to update department capacity restriction.';
        $messageType = 'error';
    }
}

$departments = $pdo->query(
    'SELECT d.id, COALESCE(d.department_name, d.name) AS department_name,
            d.capacity AS dh_capacity, d.registrar_capacity_limit,
            LEAST(d.capacity, COALESCE(d.registrar_capacity_limit, d.capacity)) AS effective_capacity,
            COUNT(p.id) AS assigned_count
     FROM departments d
     LEFT JOIN placements p ON p.department_id = d.id AND p.status = "assigned"
     GROUP BY d.id, d.department_name, d.name, d.capacity, d.registrar_capacity_limit
     ORDER BY department_name'
)->fetchAll(PDO::FETCH_ASSOC);

function registrarCapacityEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Department Capacity | Registrar | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        .registrar-capacity-page {
            --capacity-ink: #102a43;
            --capacity-line: #dce8ef;
        }

        body.registrar-dashboard-page.registrar-capacity-page .registrar-page-title {
            border-top-color: #0d9ca6;
            background: linear-gradient(110deg, #fff 0%, #f1f9fc 60%, #e3f3f6 100%);
        }

        body.registrar-dashboard-page.registrar-capacity-page .registrar-page-title .header-mark {
            color: #087f8c;
            background: linear-gradient(135deg, #e2f5f7, #d8eefa);
        }

        body.registrar-dashboard-page.registrar-capacity-page .capacity-table-card {
            padding: 0;
            overflow: hidden;
            border: 1px solid var(--capacity-line);
            border-top: 3px solid #0d9ca6;
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 16px 36px rgba(16, 42, 67, .08);
        }

        .capacity-table-scroll {
            overflow-x: auto;
        }

        .capacity-table {
            width: 100%;
            min-width: 1060px;
            border-collapse: separate;
            border-spacing: 0;
        }

        body.registrar-dashboard-page.registrar-capacity-page .capacity-table thead th {
            padding: 16px 18px;
            border-bottom: 1px solid var(--capacity-line);
            background: #edf6f9;
            color: #426176;
            font-size: .75rem;
            font-weight: 800;
            letter-spacing: .07em;
            line-height: 1.35;
            text-transform: uppercase;
            vertical-align: middle;
        }

        body.registrar-dashboard-page.registrar-capacity-page .capacity-table tbody td {
            padding: 16px 18px;
            border-bottom: 1px solid #eaf0f4;
            color: var(--capacity-ink);
            font-size: .92rem;
            vertical-align: middle;
        }

        body.registrar-dashboard-page.registrar-capacity-page .capacity-table tbody tr:nth-child(even) {
            background: #f8fbfc;
        }

        body.registrar-dashboard-page.registrar-capacity-page .capacity-table tbody tr:hover {
            background: #eef8fa;
        }

        body.registrar-dashboard-page.registrar-capacity-page .capacity-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .capacity-department-name {
            min-width: 190px;
            color: #102a43;
            font-weight: 750;
        }

        .capacity-number {
            color: #304b60;
            font-variant-numeric: tabular-nums;
            font-weight: 650;
        }

        .capacity-pill {
            display: inline-flex;
            min-width: 38px;
            align-items: center;
            justify-content: center;
            padding: 5px 10px;
            border: 1px solid transparent;
            border-radius: 999px;
            font-size: .82rem;
            font-variant-numeric: tabular-nums;
            font-weight: 800;
        }

        .capacity-pill--effective {
            border-color: #b8e2e5;
            background: #e8f7f7;
            color: #08727c;
        }

        .capacity-pill--assigned {
            border-color: #d8e4ec;
            background: #f1f5f8;
            color: #536a7d;
        }

        .capacity-pill--remaining {
            border-color: #c3e8d6;
            background: #eaf8f0;
            color: #18794e;
        }

        .capacity-pill--full {
            border-color: #f3d5bd;
            background: #fff4eb;
            color: #a85416;
        }

        .capacity-edit-form {
            display: grid;
            grid-template-columns: 88px minmax(125px, 1fr);
            align-items: center;
            gap: 8px;
        }

        .capacity-edit-form+.capacity-edit-form {
            margin-top: 9px;
        }

        .capacity-edit-form input[type="number"] {
            width: 100%;
            min-width: 0;
            height: 38px;
            padding: 7px 10px;
            border: 1px solid #c8d9e3;
            border-radius: 8px;
            background: #fff;
            color: var(--capacity-ink);
            font: inherit;
            font-size: .88rem;
            font-variant-numeric: tabular-nums;
            transition: border-color .18s ease, box-shadow .18s ease;
        }

        .capacity-edit-form input[type="number"]:focus {
            border-color: #0b94a0;
            outline: 0;
            box-shadow: 0 0 0 3px rgba(13, 156, 166, .15);
        }

        .registrar-capacity-page .capacity-edit-form .capacity-save-button {
            min-height: 38px;
            padding: 8px 10px;
            border: 1px solid #c4dce4;
            border-radius: 8px;
            background: #f0f8fa;
            color: #075d69;
            font-size: .78rem;
            font-weight: 750;
            line-height: 1.2;
            white-space: nowrap;
            transition: background .18s ease, border-color .18s ease, color .18s ease;
        }

        .registrar-capacity-page .capacity-edit-form .capacity-save-button:hover {
            border-color: #087f8c;
            background: #087f8c;
            color: #fff;
        }

        .registrar-capacity-page .capacity-edit-form .capacity-save-button:focus-visible {
            outline: 2px solid #0d9ca6;
            outline-offset: 2px;
        }

        .capacity-notice {
            padding: 14px 18px;
            border: 1px solid;
            border-radius: 12px;
            font-weight: 700;
        }

        .capacity-notice p {
            margin: 0;
        }

        .capacity-notice--success {
            border-color: #b8e2d0;
            background: #edf9f3;
            color: #176b49;
        }

        .capacity-notice--error {
            border-color: #f2c6c6;
            background: #fff3f2;
            color: #a52b2b;
        }

        @media (max-width: 640px) {

            body.registrar-dashboard-page.registrar-capacity-page .capacity-table thead th,
            body.registrar-dashboard-page.registrar-capacity-page .capacity-table tbody td {
                padding: 13px 12px;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page registrar-capacity-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'View Department Capacity';
            require __DIR__ . '/includes/header.php'; ?>
            <?php if ($message !== ''): ?>
                <div class="capacity-notice capacity-notice--<?= $messageType === 'error' ? 'error' : 'success' ?>">
                    <p><?= registrarCapacityEscape($message) ?></p>
                </div>
            <?php endif; ?>
            <section class="card table-card capacity-table-card">
                <div class="capacity-table-scroll">
                    <table class="capacity-table">
                        <thead>
                            <tr>
                                <th>Department</th>
                                <th>Department Head Capacity</th>
                                <th>Registrar Maximum</th>
                                <th>Effective Capacity</th>
                                <th>Assigned</th>
                                <th>Remaining</th><?php if ($canEdit): ?>
                                    <th>Action</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($departments as $department): ?>
                                <?php $remaining = max(0, (int) $department['effective_capacity'] - (int) $department['assigned_count']); ?>
                                <tr>
                                    <td class="capacity-department-name">
                                        <?= registrarCapacityEscape($department['department_name']) ?></td>
                                    <td><span class="capacity-number"><?= (int) $department['dh_capacity'] ?></span></td>
                                    <td><span
                                            class="capacity-number"><?= $department['registrar_capacity_limit'] === null ? 'No restriction' : (int) $department['registrar_capacity_limit'] ?></span>
                                    </td>
                                    <td><span
                                            class="capacity-pill capacity-pill--effective"><?= (int) $department['effective_capacity'] ?></span>
                                    </td>
                                    <td><span
                                            class="capacity-pill capacity-pill--assigned"><?= (int) $department['assigned_count'] ?></span>
                                    </td>
                                    <td><span
                                            class="capacity-pill <?= $remaining > 0 ? 'capacity-pill--remaining' : 'capacity-pill--full' ?>"><?= $remaining ?></span>
                                    </td>
                                    <?php if ($canEdit): ?>
                                        <td class="capacity-actions-cell">
                                            <form method="post" class="capacity-edit-form">
                                                <input type="hidden" name="department_id"
                                                    value="<?= (int) $department['id'] ?>">
                                                <input type="hidden" name="action" value="update_dh_capacity">
                                                <input type="number" name="dh_capacity" min="0" max="100000"
                                                    value="<?= (int) $department['dh_capacity'] ?>"
                                                    aria-label="Department Head capacity">
                                                <button class="button secondary capacity-save-button" type="submit">Save DH
                                                    Capacity</button><?= csrfField() ?>
                                            </form>
                                            <form method="post" class="capacity-edit-form">
                                                <input type="hidden" name="department_id"
                                                    value="<?= (int) $department['id'] ?>">
                                                <input type="hidden" name="action" value="update_limit">
                                                <input type="number" name="registrar_capacity_limit" min="0" max="100000"
                                                    value="<?= $department['registrar_capacity_limit'] === null ? '' : (int) $department['registrar_capacity_limit'] ?>"
                                                    placeholder="No limit" aria-label="Registrar maximum capacity">
                                                <button class="button secondary capacity-save-button" type="submit">Save
                                                    Registrar Limit</button><?= csrfField() ?>
                                            </form>
                                        </td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$departments): ?>
                                <tr>
                                    <td colspan="<?= $canEdit ? 7 : 6 ?>">No departments found.</td>
                                </tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>