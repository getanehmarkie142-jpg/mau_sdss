<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/auth.php';
ensureRole('department_head');
$user = getCurrentUser();
$pdo = getPDO();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';
$message = trim((string) ($_GET['message'] ?? ''));
$messageType = ($_GET['type'] ?? 'success') === 'error' ? 'error' : 'success';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
	try {
		if (!verifyCsrfToken())
			throw new InvalidArgumentException('Invalid request token. Please refresh and try again.');
		$capacity = filter_var($_POST['capacity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
		if ($capacity === false)
			throw new InvalidArgumentException('Capacity must be a whole number from 0 to 100,000.');
		$assigned = $pdo->prepare('SELECT d.id, d.registrar_capacity_limit FROM departments d INNER JOIN department_heads dh ON dh.department_id = d.id WHERE dh.user_id = :user_id LIMIT 1');
		$assigned->execute([':user_id' => (int) $user['id']]);
		$department = $assigned->fetch(PDO::FETCH_ASSOC);
		if (!$department)
			throw new InvalidArgumentException('No department is assigned to this account.');
		$limit = $department['registrar_capacity_limit'];
		if ($limit !== null && $capacity > (int) $limit) {
			throw new InvalidArgumentException('The capacity cannot exceed the maximum capacity allowed by the Registrar. Maximum allowed capacity: ' . (int) $limit);
		}
		$update = $pdo->prepare('UPDATE departments d INNER JOIN department_heads dh ON dh.department_id = d.id SET d.capacity = :capacity WHERE dh.user_id = :user_id AND d.id = :department_id');
		$update->execute([':capacity' => $capacity, ':user_id' => (int) $user['id'], ':department_id' => (int) $department['id']]);
		header('Location: capacity.php?' . http_build_query(['message' => 'Department capacity updated successfully.', 'type' => 'success']));
		exit;
	} catch (InvalidArgumentException $exception) {
		$message = $exception->getMessage();
		$messageType = 'error';
	} catch (PDOException $exception) {
		error_log('Capacity update error: ' . $exception->getMessage());
		$message = 'Unable to update department capacity.';
		$messageType = 'error';
	}
}
$stmt = $pdo->prepare('SELECT d.id, d.department_name AS department_name, d.capacity, d.registrar_capacity_limit FROM departments d INNER JOIN department_heads dh ON dh.department_id = d.id WHERE dh.user_id = :user_id LIMIT 1');
$stmt->execute([':user_id' => (int) $user['id']]);
$department = $stmt->fetch();
function capacityEscape(mixed $value): string
{
	return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Manage Capacity | MAU SDSS</title>
	<link rel="stylesheet" href="../assets/css/dashboard.css?v=20260930-capacity-polish">
	<link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
		referrerpolicy="no-referrer">
</head>

<body class="department-head-page">
	<div class="layout">
		<?php require __DIR__ . '/includes/sidebar.php'; ?>
		<main class="main-area">
			<?php $pageTitle = 'Manage Capacity';
			require __DIR__ . '/includes/header.php'; ?><?php if ($message !== ''): ?>
				<div class="card capacity-feedback <?= $messageType === 'error' ? 'is-error' : 'is-success' ?>"
					role="<?= $messageType === 'error' ? 'alert' : 'status' ?>">
					<i class="fa-solid <?= $messageType === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check' ?>"
						aria-hidden="true"></i>
					<p><?= capacityEscape($message) ?></p>
				</div><?php endif; ?>
			<section class="card capacity-card">
				<?php if ($department): ?>
					<div class="capacity-card-heading">
						<div>
							<span class="capacity-eyebrow">Seat allocation</span>
							<h2><?= capacityEscape($department['department_name']) ?></h2>
						</div>
						<div class="capacity-current">
							<span>Current capacity</span>
							<strong><?= (int) $department['capacity'] ?><small>seats</small></strong>
						</div>
					</div>
					<p class="capacity-description">Set the number of placement seats available in your department.</p>
					<form method="post" class="capacity-form">
						<div class="capacity-form-field">
							<label for="capacity">Available capacity</label>
							<p class="capacity-help" id="capacity-help">Enter a whole number from 0 to
								100,000.<?php if ($department['registrar_capacity_limit'] !== null): ?> Registrar maximum:
									<?= (int) $department['registrar_capacity_limit'] ?> seats.<?php endif; ?></p>
							<div class="capacity-input-wrap">
								<input id="capacity" name="capacity" type="number" min="0"
									max="<?= $department['registrar_capacity_limit'] !== null ? (int) $department['registrar_capacity_limit'] : 100000 ?>"
									step="1" required aria-describedby="capacity-help"
									value="<?= (int) $department['capacity'] ?>">
								<span>seats</span>
							</div>
						</div>
						<button class="button primary capacity-submit" type="submit">
							<i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save Capacity
						</button>
						<?= csrfField() ?>
					</form>
				<?php else: ?>
					<div class="capacity-empty-state">
						<span class="capacity-empty-icon"><i class="fa-solid fa-building-circle-exclamation"
								aria-hidden="true"></i></span>
						<h2>Department not assigned</h2>
						<p>Your account has not been assigned to a department. Contact an administrator.</p>
					</div>
				<?php endif; ?>
			</section>
		</main>
		<?php require __DIR__ . '/includes/footer.php'; ?>
	</div>
</body>

</html>