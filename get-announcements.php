<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth/session.php';

/**
 * get-announcements.php
 * Supports optional GET params: search, cohort, category, status, page, per_page
 * Returns JSON: { success: true, data: [...], meta: { total, page, per_page } }
 */

function getJsonResponse(array $data, int $status = 200): void
{
	http_response_code($status);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
	header('Pragma: no-cache');
	header('Access-Control-Allow-Origin: *');
	echo json_encode($data);
	exit;
}

try {
	$pdo = getPDO();

	$search = trim((string) ($_GET['search'] ?? ''));
	$cohort = trim((string) ($_GET['cohort'] ?? 'all'));
	$category = trim((string) ($_GET['category'] ?? 'all'));
	$page = max(1, (int) ($_GET['page'] ?? 1));
	$perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 1000)));

	// Build WHERE clauses and params
	$wheres = [];
	$params = [];

	if ($search !== '') {
		$wheres[] = '(a.title LIKE :search_title OR a.message LIKE :search_message OR a.category LIKE :search_category OR a.cohort LIKE :search_cohort)';
		$searchValue = '%' . $search . '%';
		$params[':search_title'] = $searchValue;
		$params[':search_message'] = $searchValue;
		$params[':search_category'] = $searchValue;
		$params[':search_cohort'] = $searchValue;
	}

	if ($cohort !== '' && $cohort !== 'all') {
		$wheres[] = 'a.cohort = :cohort';
		$params[':cohort'] = $cohort;
	}

	if ($category !== '' && $category !== 'all') {
		$wheres[] = 'a.category = :category';
		$params[':category'] = $category;
	}

	$wheres[] = "a.status IN ('published', 'active')";

	$studentId = null;
	$studentType = null;
	$academicYear = null;
	ensureSessionStarted();
	if (normalizeRole((string) ($_SESSION['role'] ?? '')) === 'student' && !empty($_SESSION['user_id'])) {
		$studentStmt = $pdo->prepare('SELECT student_id, student_type, academic_year FROM students WHERE user_id = :user_id LIMIT 1');
		$studentStmt->execute([':user_id' => (int) $_SESSION['user_id']]);
		$student = $studentStmt->fetch(PDO::FETCH_ASSOC) ?: null;
		if ($student) {
			$studentId = (string) ($student['student_id'] ?? '');
			$studentType = (string) ($student['student_type'] ?? '');
			$academicYear = (string) ($student['academic_year'] ?? '');
		}
	}
	if ($studentId !== null) {
		$wheres[] = "(a.target_audience IN ('all', 'natural', 'social', 'freshman') OR (a.target_audience = 'academic_year' AND a.cohort = :academic_year))";
		$params[':academic_year'] = $academicYear;
	}

	$whereSql = '';
	if (!empty($wheres)) {
		$whereSql = 'WHERE ' . implode(' AND ', $wheres);
	}

	// Count total
	$countSql = "SELECT COUNT(*) as cnt FROM announcements a LEFT JOIN users u ON u.id = a.posted_by_user_id $whereSql";
	$countStmt = $pdo->prepare($countSql);
	$countStmt->execute($params);
	$totalRow = $countStmt->fetch(PDO::FETCH_ASSOC);
	$total = (int) ($totalRow['cnt'] ?? 0);

	// Pagination
	$offset = ($page - 1) * $perPage;

	$sql = "SELECT a.id, a.title, a.message, a.category, a.cohort, a.target_audience, a.status, a.priority, a.author,
			a.attachment_name, a.attachment_path, a.attachment_type,
				   a.created_at, a.published_at, a.expires_at, a.deadline_date, a.deadline_time, a.updated_at,
				   COALESCE(NULLIF(REPLACE(u.role, '_', ' '), ''), NULLIF(a.author, ''), 'University Administration') AS publisher_role
			FROM announcements a
			LEFT JOIN users u ON u.id = a.posted_by_user_id
			$whereSql
			ORDER BY COALESCE(a.published_at, a.created_at) DESC
			LIMIT :limit OFFSET :offset";

	$stmt = $pdo->prepare($sql);
	foreach ($params as $k => $v) {
		$stmt->bindValue($k, $v);
	}
	$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
	$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

	$stmt->execute();
	$announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

	getJsonResponse([
		'success' => true,
		'data' => $announcements,
		'meta' => [
			'total' => $total,
			'page' => $page,
			'per_page' => $perPage,
			'pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
		],
	]);
} catch (Throwable $e) {
	// Log server-side
	error_log('get-announcements error: ' . $e->getMessage());
	getJsonResponse(['success' => false, 'message' => 'Unable to load announcements.'], 500);
}
