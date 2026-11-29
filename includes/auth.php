<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/session.php';

function requireAdmin(): void
{
    requireRole('admin');
}

function requireStudent(): void
{
    requireRole('student');
}

function requireCollegeDean(): void
{
    requireRole('college_dean');
}

function requireDepartmentHead(): void
{
    requireRole('department_head');
}

function requireRegistrarOfficer(): void
{
    requireRole('registrar_officer');
}

function hasPermission(string $permission): bool
{
    requireLogin();
    try {
        $stmt = getPDO()->prepare('SELECT 1 FROM user_permissions WHERE user_id = :user_id AND permission = :permission LIMIT 1');
        $stmt->execute([
            ':user_id' => (int) ($_SESSION['user_id'] ?? 0),
            ':permission' => $permission,
        ]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $exception) {
        error_log('Permission check failed: ' . $exception->getMessage());
        return false;
    }
}
