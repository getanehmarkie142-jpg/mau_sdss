<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

ensureSessionStarted();
$role = normalizeRole((string) ($_SESSION['role'] ?? ''));
if (!in_array($role, ['admin', 'registrar_officer'], true)) {
    http_response_code(403);
    exit('Unauthorized.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken()) {
    http_response_code(419);
    exit('Invalid request.');
}

$action = trim((string) ($_POST['action'] ?? 'create'));
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$pdo = getPDO();

try {
    if ($action === 'delete' || $action === 'archive') {
        if ($id < 1)
            throw new InvalidArgumentException('Invalid announcement ID.');

        if ($action === 'delete') {
            $sql = 'DELETE FROM announcements WHERE id = :id';
        } else {
            $sql = 'UPDATE announcements SET status = "archived", updated_at = CURRENT_TIMESTAMP WHERE id = :id';
        }

        if ($role !== 'admin')
            $sql .= ' AND posted_by_user_id = :user_id';

        $stmt = $pdo->prepare($sql);
        $params = [':id' => $id];
        if ($role !== 'admin')
            $params[':user_id'] = (int) $_SESSION['user_id'];
        $stmt->execute($params);
        if ($stmt->rowCount() < 1)
            throw new RuntimeException('Announcement not found or not authorized.');
    } else {
        $title = trim((string) ($_POST['title'] ?? ''));
        $message = trim((string) ($_POST['message'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? 'general'));
        $target = trim((string) ($_POST['target_audience'] ?? 'all'));
        $cohort = trim((string) ($_POST['cohort'] ?? '')) ?: $target;
        $priority = trim((string) ($_POST['priority'] ?? 'normal'));
        $status = trim((string) ($_POST['status'] ?? 'draft'));
        if ($status === 'active') {
            $status = 'published';
        }
        $categories = ['general', 'placement', 'department_selection', 'deadline', 'reminder', 'result', 'verification', 'important'];
        $targets = ['all', 'natural', 'social', 'freshman', 'academic_year'];
        if ($title === '' || mb_strlen($title) > 255 || mb_strlen($message) > 10000)
            throw new InvalidArgumentException('A valid title and content are required.');
        if (!in_array($category, $categories, true) || !in_array($target, $targets, true) || !in_array($priority, ['normal', 'important', 'urgent'], true) || !in_array($status, ['draft', 'published'], true))
            throw new InvalidArgumentException('Invalid announcement values.');
        $date = trim((string) ($_POST['deadline_date'] ?? '')) ?: null;
        $time = trim((string) ($_POST['deadline_time'] ?? '')) ?: null;
        if ($date !== null && !DateTime::createFromFormat('Y-m-d', $date))
            throw new InvalidArgumentException('Invalid deadline date.');
        if ($time !== null && !DateTime::createFromFormat('H:i', $time))
            throw new InvalidArgumentException('Invalid deadline time.');
        $publishedAt = $status === 'published' ? date('Y-m-d H:i:s') : null;
        $attachmentName = null;
        $attachmentPath = null;
        $attachmentType = null;
        $oldAttachmentPath = null;
        $uploadedFile = $_FILES['attachment'] ?? null;
        if (is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (($uploadedFile['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || (int) ($uploadedFile['size'] ?? 0) > 10 * 1024 * 1024) {
                throw new InvalidArgumentException('File upload failed or exceeds the 10 MB limit.');
            }
            $allowedExtensions = ['pdf', 'xls', 'xlsx', 'csv'];
            $extension = strtolower(pathinfo((string) ($uploadedFile['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($extension, $allowedExtensions, true)) {
                throw new InvalidArgumentException('Only PDF, XLS, XLSX, and CSV files are allowed.');
            }
            $uploadDirectory = __DIR__ . '/uploads/announcements';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true) && !is_dir($uploadDirectory)) {
                throw new RuntimeException('Unable to create the announcement file directory.');
            }
            $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
            $storedFile = $uploadDirectory . '/' . $storedName;
            if (!move_uploaded_file((string) $uploadedFile['tmp_name'], $storedFile)) {
                throw new RuntimeException('Unable to save the uploaded file.');
            }
            $attachmentName = basename((string) $uploadedFile['name']);
            $attachmentPath = 'uploads/announcements/' . $storedName;
            $attachmentType = (string) ($uploadedFile['type'] ?? 'application/octet-stream');
        }
        if ($message === '' && $attachmentPath === null) {
            throw new InvalidArgumentException('Add a text message or attach a PDF/Excel file.');
        }
        $params = [':title' => $title, ':message' => $message, ':category' => $category, ':cohort' => $cohort, ':target_audience' => $target, ':status' => $status, ':priority' => $priority, ':author' => (string) ($_SESSION['username'] ?? $role), ':user_id' => (int) $_SESSION['user_id'], ':deadline_date' => $date, ':deadline_time' => $time, ':published_at' => $publishedAt, ':attachment_name' => $attachmentName, ':attachment_path' => $attachmentPath, ':attachment_type' => $attachmentType];
        if ($action === 'update') {
            if ($id < 1)
                throw new InvalidArgumentException('Invalid announcement ID.');
            $ownerStmt = $pdo->prepare('SELECT posted_by_user_id, attachment_path FROM announcements WHERE id = :id LIMIT 1');
            $ownerStmt->execute([':id' => $id]);
            $existing = $ownerStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing || ($role !== 'admin' && (int) $existing['posted_by_user_id'] !== (int) $_SESSION['user_id'])) {
                throw new RuntimeException('Announcement not found or not authorized.');
            }
            $oldAttachmentPath = (string) ($existing['attachment_path'] ?? '');
            if (isset($_POST['remove_attachment']) && $_POST['remove_attachment'] === '1') {
                $attachmentName = '';
                $attachmentPath = '';
                $attachmentType = '';
            }
            $sql = 'UPDATE announcements SET title=:title, message=:message, category=:category, cohort=:cohort, target_audience=:target_audience, status=:status, priority=:priority, author=:author, deadline_date=:deadline_date, deadline_time=:deadline_time, attachment_name=COALESCE(:attachment_name, attachment_name), attachment_path=COALESCE(:attachment_path, attachment_path), attachment_type=COALESCE(:attachment_type, attachment_type), published_at=CASE WHEN :publish_status="published" THEN COALESCE(published_at,:published_at) ELSE published_at END, updated_at=CURRENT_TIMESTAMP WHERE id=:id';
            if ($role !== 'admin')
                $sql .= ' AND posted_by_user_id=:owner_id';
            $params[':publish_status'] = $status;
            $params[':id'] = $id;
            if ($role !== 'admin')
                $params[':owner_id'] = (int) $_SESSION['user_id'];
        } else {
            $sql = 'INSERT INTO announcements (title,message,category,cohort,target_audience,status,priority,author,posted_by_user_id,deadline_date,deadline_time,attachment_name,attachment_path,attachment_type,published_at) VALUES (:title,:message,:category,:cohort,:target_audience,:status,:priority,:author,:user_id,:deadline_date,:deadline_time,:attachment_name,:attachment_path,:attachment_type,:published_at)';
        }
        $pdo->prepare($sql)->execute($params);
        if ($action === 'update' && ($attachmentPath !== null || ($attachmentName === '' && $oldAttachmentPath !== ''))) {
            $oldFile = $oldAttachmentPath !== '' ? realpath(__DIR__ . '/' . ltrim($oldAttachmentPath, '/\\')) : false;
            $uploadRoot = realpath(__DIR__ . '/uploads/announcements');
            if ($oldFile !== false && $uploadRoot !== false && strpos($oldFile, $uploadRoot . DIRECTORY_SEPARATOR) === 0 && is_file($oldFile)) {
                @unlink($oldFile);
            }
        }
    }
    header('Location: manage-announcements.php?saved=1');
    exit;
} catch (Throwable $exception) {
    error_log('Announcement management error: ' . $exception->getMessage());
    header('Location: manage-announcements.php?error=' . urlencode($exception->getMessage()));
    exit;
}
