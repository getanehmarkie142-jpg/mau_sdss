<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();

$pdo = getPDO();
$userId = validId($_GET['id'] ?? null);
$stmt = $pdo->prepare('SELECT id, full_name, username, email, phone, role, status, created_at, updated_at, last_login FROM users WHERE id = :id LIMIT 1');
$stmt->execute([':id' => $userId]);
$viewUser = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$viewUser) {
    http_response_code(404);
    exit('User not found.');
}

$pageTitle = 'View User';
$activePage = 'Users';
$user = getCurrentUser();
require __DIR__ . '/../includes/header.php';
$roleLabel = ucwords(str_replace('_', ' ', (string) $viewUser['role']));
$statusLabel = ucfirst(strtolower((string) $viewUser['status']));
?>
<section class="page-actions">
    <div>
        <p class="eyebrow">User directory</p>
        <h2><?= e($viewUser['full_name']) ?></h2>
    </div>
    <a class="button secondary" href="users.php"><i class="fa-solid fa-arrow-left"></i> Back to users</a>
</section>
<section class="panel" style="max-width: 760px;">
    <div class="profile-account-heading">
        <div>
            <p class="eyebrow">Account details</p>
            <h2><?= e($viewUser['full_name']) ?></h2>
        </div><span
            class="status-badge status-<?= e(strtolower((string) $viewUser['status'])) ?>"><?= e($statusLabel) ?></span>
    </div>
    <dl class="user-detail-list">
        <div>
            <dt>ID</dt>
            <dd><?= (int) $viewUser['id'] ?></dd>
        </div>
        <div>
            <dt>Username</dt>
            <dd><?= e($viewUser['username']) ?></dd>
        </div>
        <div>
            <dt>Email</dt>
            <dd><?= e($viewUser['email']) ?></dd>
        </div>
        <div>
            <dt>Phone</dt>
            <dd><?= e($viewUser['phone'] ?: 'Not provided') ?></dd>
        </div>
        <div>
            <dt>Role</dt>
            <dd><span class="role-badge role-<?= e($viewUser['role']) ?>"><?= e($roleLabel) ?></span></dd>
        </div>
        <div>
            <dt>Created</dt>
            <dd><?= e($viewUser['created_at']) ?></dd>
        </div>
        <div>
            <dt>Updated</dt>
            <dd><?= e($viewUser['updated_at'] ?: 'Not recorded') ?></dd>
        </div>
        <div>
            <dt>Last login</dt>
            <dd><?= e($viewUser['last_login'] ?: 'Not recorded') ?></dd>
        </div>
    </dl>
</section>
<style>
    .user-detail-list {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0;
        margin: 0;
    }

    .user-detail-list div {
        padding: 16px 0;
        border-bottom: 1px solid var(--border);
    }

    .user-detail-list dt {
        color: var(--muted);
        font-size: .82rem;
        font-weight: 700;
        text-transform: uppercase;
    }

    .user-detail-list dd {
        margin: 6px 0 0;
        font-weight: 600;
    }

    @media (max-width: 620px) {
        .user-detail-list {
            grid-template-columns: 1fr;
        }
    }
</style>
<?php require __DIR__ . '/../includes/footer.php'; ?>