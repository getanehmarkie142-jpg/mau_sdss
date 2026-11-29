<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/username-validation.php';

function sendJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function getRequestData(): array
{
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            return $json;
        }
    }

    return $_POST;
}

try {
    $request = getRequestData();
    $action = trim((string) ($request['action'] ?? 'list'));

    $pdo = getPDO();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if ($action === 'create') {
        $fullName = trim((string) ($request['full_name'] ?? ''));
        $username = trim((string) ($request['username'] ?? ''));
        $email = trim((string) ($request['email'] ?? ''));
        $role = strtolower(trim((string) ($request['role'] ?? 'student')));
        $status = strtoupper(trim((string) ($request['status'] ?? 'ACTIVE')));

        if ($fullName === '' || $username === '' || $email === '') {
            sendJson([
                'success' => false,
                'message' => 'full_name, username, and email are required.',
            ], 400);
        }

        if (!isValidUsername($username)) {
            sendJson([
                'success' => false,
                'message' => 'Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.',
            ], 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            sendJson([
                'success' => false,
                'message' => 'The email address is not valid.',
            ], 400);
        }

        if (!in_array($role, ['student', 'admin', 'department_head', 'college_dean', 'registrar_officer'], true)) {
            sendJson([
                'success' => false,
                'message' => 'Invalid role selected.',
            ], 400);
        }

        if ($role === 'student') {
            sendJson([
                'success' => false,
                'message' => 'Student accounts can only be created through Registrar student upload.',
            ], 403);
        }

        if (!in_array($status, ['ACTIVE', 'INACTIVE', 'SUSPENDED'], true)) {
            sendJson([
                'success' => false,
                'message' => 'Invalid account status.',
            ], 400);
        }

        $passwordHash = password_hash((string) ($request['password'] ?? 'ChangeMe@123'), PASSWORD_BCRYPT);

        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, username, email, password, role, status)
                 VALUES (:full_name, :username, :email, :password, :role, :status)'
            );

            $stmt->execute([
                ':full_name' => $fullName,
                ':username' => $username,
                ':email' => $email,
                ':password' => $passwordHash,
                ':role' => $role,
                ':status' => $status,
            ]);

            $userId = (int) $pdo->lastInsertId();

            if ($role === 'student') {
                $studentId = trim((string) ($request['student_id'] ?? ''));
                $gender = strtolower(trim((string) ($request['gender'] ?? 'other')));
                $college = trim((string) ($request['college'] ?? ''));
                $academicYear = trim((string) ($request['academic_year'] ?? ''));
                $phone = trim((string) ($request['phone'] ?? ''));
                $eligibilityStatus = strtolower(trim((string) ($request['eligibility_status'] ?? 'pending')));

                if ($studentId === '') {
                    throw new InvalidArgumentException('Student ID is required for student accounts.');
                }

                if (!in_array($gender, ['male', 'female', 'other'], true)) {
                    throw new InvalidArgumentException('Invalid gender selected.');
                }

                if (!in_array($eligibilityStatus, ['pending', 'eligible', 'not_eligible'], true)) {
                    throw new InvalidArgumentException('Invalid eligibility status.');
                }

                $studentStmt = $pdo->prepare(
                    'INSERT INTO students (user_id, student_id, email, gender, college, academic_year, phone, eligibility_status)
                     VALUES (:user_id, :student_id, :email, :gender, :college, :academic_year, :phone, :eligibility_status)'
                );

                $studentStmt->execute([
                    ':user_id' => $userId,
                    ':student_id' => $studentId,
                    ':email' => $email,
                    ':gender' => $gender,
                    ':college' => $college !== '' ? $college : null,
                    ':academic_year' => $academicYear !== '' ? $academicYear : null,
                    ':phone' => $phone !== '' ? $phone : null,
                    ':eligibility_status' => $eligibilityStatus,
                ]);
            }

            $pdo->commit();

            sendJson([
                'success' => true,
                'message' => 'Record inserted successfully.',
                'data' => [
                    'id' => $userId,
                    'full_name' => $fullName,
                    'username' => $username,
                    'email' => $email,
                    'role' => $role,
                    'status' => $status,
                ],
            ]);
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    if ($action === 'get') {
        $id = isset($request['id']) ? filter_var($request['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;

        if ($id === false || $id === null) {
            sendJson([
                'success' => false,
                'message' => 'A valid integer id is required.',
            ], 400);
        }

        $stmt = $pdo->prepare(
            'SELECT id, full_name, username, email, role, status, created_at
             FROM users
             WHERE id = :id'
        );
        $stmt->execute([':id' => $id]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($record === false) {
            sendJson([
                'success' => false,
                'message' => 'Record not found.',
            ], 404);
        }

        sendJson([
            'success' => true,
            'data' => $record,
        ]);
    }

    if ($action === 'list') {
        $stmt = $pdo->prepare(
            'SELECT id, full_name, username, email, role, status, created_at
             FROM users
             ORDER BY created_at DESC'
        );
        $stmt->execute();
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        sendJson([
            'success' => true,
            'data' => $records,
        ]);
    }

    sendJson([
        'success' => false,
        'message' => 'Unsupported action specified.',
    ], 400);
} catch (PDOException $e) {
    sendJson([
        'success' => false,
        'message' => 'Database error occurred.',
        'error' => $e->getMessage(),
    ], 500);
} catch (Throwable $e) {
    sendJson([
        'success' => false,
        'message' => 'An unexpected error occurred.',
        'error' => $e->getMessage(),
    ], 500);
}
