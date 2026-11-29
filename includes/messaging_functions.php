<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const MESSAGING_PERMISSION_ROLES = ['registrar_officer'];

function messagingRoleConfig(string $role): array
{
    return ['counterpart' => 'registrar_officer', 'label' => 'Registrar Office'];
}

function requireMessagingRole(): array
{
    requireLogin();
    $role = normalizeRole((string) ($_SESSION['role'] ?? ''));
    if (!in_array($role, MESSAGING_PERMISSION_ROLES, true)) {
        http_response_code(403);
        header('Location: ' . getRelativeBasePath() . 'auth/unauthorized.php');
        exit;
    }
    return messagingRoleConfig($role) + ['role' => $role, 'user_id' => (int) $_SESSION['user_id']];
}

function getUnreadMessageCount(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE receiver_id = :receiver_id AND is_read = 0');
    $stmt->execute([':receiver_id' => $userId]);
    return (int) $stmt->fetchColumn();
}