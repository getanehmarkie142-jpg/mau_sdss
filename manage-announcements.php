<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

ensureSessionStarted();
$role = normalizeRole((string) ($_SESSION['role'] ?? ''));
$allowedRoles = ['admin', 'registrar_officer'];
if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    require __DIR__ . '/auth/unauthorized.php';
    exit;
}

$pdo = getPDO();
$editId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$edit = null;
if ($editId > 0) {
    $editSql = 'SELECT a.*, u.full_name AS posted_by_name FROM announcements a LEFT JOIN users u ON u.id = a.posted_by_user_id WHERE a.id = :id';
    if ($role !== 'admin') {
        $editSql .= ' AND a.posted_by_user_id = :user_id';
    }
    $editSql .= ' LIMIT 1';
    $stmt = $pdo->prepare($editSql);
    $editParams = [':id' => $editId];
    if ($role !== 'admin') {
        $editParams[':user_id'] = (int) $_SESSION['user_id'];
    }
    $stmt->execute($editParams);
    $edit = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$condition = $role === 'admin' ? ' WHERE status <> :archived_status' : ' WHERE posted_by_user_id = :user_id AND status <> :archived_status';
$sql = 'SELECT id, title, category, target_audience, status, priority, author, attachment_name, attachment_path, published_at, updated_at FROM announcements' . $condition . ' ORDER BY updated_at DESC LIMIT 50';
$stmt = $pdo->prepare($sql);
$params = [':archived_status' => 'archived'];
if ($role !== 'admin') {
    $params[':user_id'] = (int) $_SESSION['user_id'];
}
$stmt->execute($params);
$announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);
$saved = isset($_GET['saved']);
$errorMessage = trim((string) ($_GET['error'] ?? ''));

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Announcement Management | MAU SDSS</title>
    <link rel="stylesheet" href="assets/css/dashboard.css">
    <style>
        :root {
            --bg-soft: #eef4f8;
            --panel: #ffffff;
            --panel-alt: #f7f9fc;
            --primary: #1d4ed8;
            --primary-strong: #163ea8;
            --primary-soft: rgba(29, 78, 216, 0.08);
            --success: #1f9d60;
            --warning: #f59e0b;
            --danger: #dc2626;
            --text: #1f2937;
            --muted: #6b7280;
            --border: #dfe7f1;
            --shadow: 0 12px 30px rgba(15, 23, 42, 0.08);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: linear-gradient(180deg, #eaf3fa 0%, #edf2f7 100%);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
        }

        .manage-shell {
            max-width: 1100px;
            margin: 24px auto 60px;
            padding: 0 18px;
        }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 20px;
            padding: 18px 20px;
            background: rgba(255, 255, 255, 0.7);
            border: 1px solid rgba(255, 255, 255, 0.6);
            border-radius: 18px;
            box-shadow: var(--shadow);
            backdrop-filter: blur(4px);
        }

        .topbar>div {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .page-icon {
            width: 52px;
            height: 52px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 16px;
            background: linear-gradient(135deg, var(--primary), #3b82f6);
            color: #fff;
            font-size: 26px;
            box-shadow: 0 10px 22px rgba(29, 78, 216, 0.2);
        }

        .helper-text {
            margin: 0 0 4px;
            font-size: 12px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--muted);
        }

        .page-title {
            margin: 0;
            font-size: clamp(1.8rem, 3vw, 2.5rem);
            font-weight: 800;
        }

        .card {
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: 18px;
            box-shadow: var(--shadow);
            padding: 22px 22px 18px;
        }

        .alert {
            margin-bottom: 16px;
            border-radius: 12px;
            padding: 12px 14px;
            font-weight: 600;
        }

        .alert-success {
            background: rgba(31, 157, 96, 0.1);
            color: var(--success);
            border: 1px solid rgba(31, 157, 96, 0.2);
        }

        .alert-danger {
            background: rgba(220, 38, 38, 0.08);
            color: var(--danger);
            border: 1px solid rgba(220, 38, 38, 0.18);
        }

        .panel-header {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 18px;
        }

        .panel-header .header-icon {
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            background: var(--primary-soft);
            color: var(--primary-strong);
            font-size: 18px;
        }

        h2 {
            margin: 0;
            font-size: 1.6rem;
        }

        .announcement-form {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            column-gap: 20px;
            row-gap: 16px;
            align-items: start;
        }

        .announcement-form label:has([name="title"]),
        .announcement-form label:has([name="message"]),
        .announcement-form label:has([name="attachment"]),
        .announcement-form .form-actions,
        .announcement-form .current-file-box {
            grid-column: 1 / -1;
        }

        .announcement-form label {
            display: grid;
            gap: 7px;
            font-weight: 700;
            color: var(--text);
        }

        .announcement-form input,
        .announcement-form select,
        .announcement-form textarea {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--panel-alt);
            font: inherit;
            color: var(--text);
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .announcement-form input:focus,
        .announcement-form select:focus,
        .announcement-form textarea:focus {
            outline: none;
            border-color: rgba(29, 78, 216, 0.5);
            box-shadow: 0 0 0 4px rgba(29, 78, 216, 0.08);
            background: #fff;
        }

        .announcement-form textarea {
            min-height: 170px;
            resize: vertical;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            flex-wrap: wrap;
            margin-top: 6px;
        }

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 0;
            border-radius: 10px;
            padding: 11px 18px;
            cursor: pointer;
            text-decoration: none;
            font-weight: 700;
            transition: transform 0.2s ease, box-shadow 0.2s ease, filter 0.2s ease;
        }

        .button:hover {
            transform: translateY(-1px);
            filter: brightness(0.98);
        }

        .button.primary {
            background: linear-gradient(135deg, var(--primary), #3a7bff);
            color: #fff;
            box-shadow: 0 8px 18px rgba(29, 78, 216, 0.25);
        }

        .button.secondary {
            background: #e5e7eb;
            color: var(--text);
        }

        .table-wrap {
            overflow-x: auto;
            margin-top: 10px;
        }

        .table-wrap table {
            width: 100%;
            border-collapse: collapse;
            min-width: 700px;
        }

        .table-wrap th,
        .table-wrap td {
            padding: 14px 12px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            white-space: nowrap;
        }

        .table-wrap th {
            background: #f8fafc;
            color: var(--muted);
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
        }

        .table-wrap tbody tr {
            transition: background 0.2s ease;
        }

        .table-wrap tbody tr:hover {
            background: rgba(29, 78, 216, 0.03);
        }

        .attachment-link {
            max-width: 230px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            vertical-align: middle;
        }

        .actions-cell {
            min-width: 190px;
        }

        .inline-form {
            display: inline-flex;
            align-items: center;
            margin-left: 8px;
        }

        .action-link,
        .inline-form button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 7px 10px;
            border-radius: 8px;
            border: 1px solid rgba(29, 78, 216, 0.3);
            background: rgba(29, 78, 216, 0.04);
            color: var(--primary-strong);
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
        }

        .inline-form button {
            background: rgba(220, 38, 38, 0.06);
            border-color: rgba(220, 38, 38, 0.2);
            color: var(--danger);
        }

        .status-pill {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: capitalize;
            background: rgba(31, 157, 96, 0.1);
            color: var(--success);
        }

        .current-file-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #f8fafc;
        }

        .checkbox-label {
            display: inline-flex !important;
            align-items: center;
            gap: 7px !important;
            color: var(--danger) !important;
            font-size: .9rem;
            white-space: nowrap;
        }

        .checkbox-label input {
            width: auto;
        }

        @media (max-width: 760px) {
            .announcement-form {
                grid-template-columns: 1fr;
            }

            .announcement-form label,
            .announcement-form label:has([name="title"]),
            .announcement-form label:has([name="message"]),
            .announcement-form label:has([name="attachment"]),
            .announcement-form .form-actions,
            .announcement-form .current-file-box {
                grid-column: 1;
            }

            .form-actions {
                justify-content: stretch;
            }

            .form-actions .button {
                flex: 1;
            }
        }

        @media (max-width: 640px) {
            .topbar {
                flex-direction: column;
                align-items: flex-start;
            }

            .topbar>div {
                align-items: flex-start;
                flex-direction: column;
            }

            .card {
                padding: 16px;
            }
        }
    </style>
</head>

<body>
    <main class="main-area manage-shell">
        <header class="topbar">
            <div>
                <span class="page-icon" aria-hidden="true">📣</span>
                <div>
                    <p class="helper-text"><?php echo e(str_replace('_', ' ', ucfirst($role))); ?></p>
                    <h1 class="page-title">Announcement Management</h1>
                </div>
            </div>
            <a class="button secondary" href="<?php echo e(getDashboardByRole($role)); ?>">← Back to Dashboard</a>
        </header>
        <?php if ($saved): ?>
            <div class="alert alert-success" role="status">Announcement saved successfully.</div><?php endif; ?>
        <?php if ($errorMessage): ?>
            <div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>

        <section class="card" id="announcement-composer">
            <div class="panel-header">
                <span class="header-icon" aria-hidden="true"><?php echo $edit ? '✏️' : '📝'; ?></span>
                <h2><?php echo $edit ? 'Edit Announcement' : 'Create Announcement'; ?></h2>
            </div>
            <form class="announcement-form" method="post" action="post-announcement.php" enctype="multipart/form-data">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="<?php echo $edit ? 'update' : 'create'; ?>">
                <?php if ($edit): ?><input type="hidden" name="id"
                        value="<?php echo (int) $edit['id']; ?>"><?php endif; ?>
                <label>Title<input name="title" maxlength="255" required
                        value="<?php echo e($edit['title'] ?? ''); ?>"></label>
                <label>Category<select name="category" required>
                        <?php foreach (['general', 'placement', 'department_selection', 'deadline', 'reminder', 'result', 'verification', 'important'] as $category): ?>
                            <option value="<?php echo $category; ?>" <?php echo (($edit['category'] ?? '') === $category) ? 'selected' : ''; ?>><?php echo e(ucwords(str_replace('_', ' ', $category))); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label>Target Audience<select name="target_audience" required>
                        <?php foreach (['all', 'natural', 'social', 'freshman', 'academic_year'] as $target): ?>
                            <option value="<?php echo $target; ?>" <?php echo (($edit['target_audience'] ?? $edit['cohort'] ?? 'all') === $target) ? 'selected' : ''; ?>>
                                <?php echo e(ucwords(str_replace('_', ' ', $target))); ?>
                            </option><?php endforeach; ?>
                    </select></label>
                <label>Target value (academic year when selected)<input name="cohort" maxlength="80"
                        value="<?php echo e($edit['cohort'] ?? ''); ?>" placeholder="Example: 2026/2027"></label>
                <label>Priority<select name="priority">
                        <option value="normal">Normal</option>
                        <option value="important" <?php echo (($edit['priority'] ?? '') === 'important') ? 'selected' : ''; ?>>Important</option>
                        <option value="urgent" <?php echo (($edit['priority'] ?? '') === 'urgent') ? 'selected' : ''; ?>>
                            Urgent</option>
                    </select></label>
                <label>Deadline date<input type="date" name="deadline_date"
                        value="<?php echo e($edit['deadline_date'] ?? ''); ?>"></label>
                <label>Deadline time<input type="time" name="deadline_time"
                        value="<?php echo e($edit['deadline_time'] ?? ''); ?>"></label>
                <label>Content<textarea name="message"
                        maxlength="10000"><?php echo e($edit['message'] ?? ''); ?></textarea></label>
                <label>Attach PDF or Excel file
                    <input type="file" name="attachment"
                        accept=".pdf,.xls,.xlsx,.csv,application/pdf,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv">
                    <small class="muted">Allowed: PDF, XLS, XLSX, or CSV. Maximum size: 10 MB.</small>
                </label>
                <?php if (!empty($edit['attachment_path'])): ?>
                    <div class="current-file-box">
                        <span>Current file: <a href="<?php echo e($edit['attachment_path']); ?>" target="_blank"
                                rel="noopener"><?php echo e($edit['attachment_name']); ?></a></span>
                        <label class="checkbox-label"><input type="checkbox" name="remove_attachment" value="1"> Remove
                            current file</label>
                    </div>
                <?php endif; ?>
                <div class="form-actions">
                    <button class="button primary" name="status" value="published" type="submit">✅ Publish</button>
                    <button class="button secondary" name="status" value="draft" type="submit">💾 Save Draft</button>
                </div>
            </form>
        </section>

        <section class="card" style="margin-top: 20px;">
            <div class="panel-header">
                <span class="header-icon" aria-hidden="true">📋</span>
                <h2>Announcements</h2>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Audience</th>
                            <th>Status</th>
                            <th>Priority</th>
                            <th>File</th>
                            <th class="actions-cell">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$announcements): ?>
                            <tr>
                                <td colspan="7">No announcements created yet.</td>
                            </tr><?php else:
                            foreach ($announcements as $announcement): ?>
                                <tr>
                                    <td><?php echo e($announcement['title']); ?></td>
                                    <td><?php echo e($announcement['category']); ?></td>
                                    <td><?php echo e($announcement['target_audience']); ?></td>
                                    <td><span class="status-pill"><?php echo e($announcement['status']); ?></span></td>
                                    <td><?php echo e($announcement['priority']); ?></td>
                                    <td>
                                        <?php if (!empty($announcement['attachment_path'])): ?>
                                            <a class="action-link attachment-link"
                                                href="<?php echo e($announcement['attachment_path']); ?>" target="_blank"
                                                rel="noopener">
                                                📎 <?php echo e($announcement['attachment_name']); ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="muted">No file</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="actions-cell">
                                        <a class="action-link" href="?id=<?php echo (int) $announcement['id']; ?>">✏️ Edit</a>
                                        <form class="inline-form" method="post" action="post-announcement.php">
                                            <?php echo csrfField(); ?><input type="hidden" name="action" value="delete"><input
                                                type="hidden" name="id" value="<?php echo (int) $announcement['id']; ?>"><button
                                                type="submit">🗑️ Delete</button>
                                        </form>
                                    </td>
                                </tr><?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</body>

</html>