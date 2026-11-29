<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

session_start();
requireAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    getJsonResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$action = trim($_POST['action'] ?? '');
$pdo = getPDO();

switch ($action) {
    case 'import_csv':
        if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            getJsonResponse(['success' => false, 'message' => 'CSV file upload failed.'], 400);
        }

        $tmpName = $_FILES['csv_file']['tmp_name'];
        if (($handle = fopen($tmpName, 'r')) === false) {
            getJsonResponse(['success' => false, 'message' => 'Unable to open uploaded CSV file.'], 500);
        }

        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);
            getJsonResponse(['success' => false, 'message' => 'CSV file appears empty.'], 400);
        }

        $expected = ['student_id', 'name', 'email', 'cgpa', 'batch', 'program'];
        $normalizedHeader = array_map(fn($col) => strtolower(trim((string) $col)), $header);
        if (array_diff($expected, $normalizedHeader)) {
            fclose($handle);
            getJsonResponse(['success' => false, 'message' => 'CSV header must include: ' . implode(', ', $expected)], 400);
        }

        $inserted = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $data = array_combine($normalizedHeader, $row);
            if (!$data) {
                continue;
            }
            $stmt = $pdo->prepare('INSERT INTO students (student_id, name, email, cgpa, batch, program) VALUES (:student_id, :name, :email, :cgpa, :batch, :program) ON DUPLICATE KEY UPDATE name = :name, email = :email, cgpa = :cgpa, batch = :batch, program = :program');
            $stmt->execute([
                ':student_id' => trim($data['student_id']),
                ':name' => trim($data['name']),
                ':email' => trim($data['email']),
                ':cgpa' => trim($data['cgpa']),
                ':batch' => trim($data['batch']),
                ':program' => trim($data['program']),
            ]);
            $inserted++;
        }
        fclose($handle);

        getJsonResponse(['success' => true, 'message' => 'CSV import completed.', 'rows_imported' => $inserted]);
        break;

    case 'run_placement':
        // Get students with their department choices, ordered by CGPA (merit) descending
        $stmt = $pdo->query('
            SELECT DISTINCT s.user_id, s.student_id, s.cgpa 
            FROM students s 
            INNER JOIN department_choices dc ON s.user_id = dc.student_id 
            WHERE dc.status = "submitted" 
            ORDER BY s.cgpa DESC, s.user_id ASC
        ');
        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$students) {
            getJsonResponse(['success' => false, 'message' => 'No student preferences submitted for placement.'], 400);
        }

        $placementStmt = $pdo->prepare('INSERT INTO placements (student_id, department_id, status) VALUES (:student_id, :assigned_department, :status) ON DUPLICATE KEY UPDATE department_id = :assigned_department, assigned_at = CURRENT_TIMESTAMP');
        $choicesStmt = $pdo->prepare('SELECT department_id FROM department_choices WHERE student_id = :student_id ORDER BY choice_order ASC');

        $assigned = [];
        foreach ($students as $student) {
            // Get this student's department choices in order
            $choicesStmt->execute([':student_id' => $student['user_id']]);
            $choices = $choicesStmt->fetchAll(PDO::FETCH_COLUMN);

            $assignedDept = null;
            foreach ($choices as $dept_id) {
                // Try to assign to this choice
                if (!empty($dept_id)) {
                    $assignedDept = $dept_id;
                    break;
                }
            }

            if ($assignedDept) {
                $placementStmt->execute([
                    ':student_id' => $student['user_id'],
                    ':assigned_department' => $assignedDept,
                    ':status' => 'assigned',
                ]);
                $assigned[] = ['student_id' => $student['student_id'], 'assigned_department' => $assignedDept];
            }
        }

        getJsonResponse(['success' => true, 'message' => 'Placement completed successfully.', 'assigned_count' => count($assigned), 'assigned' => $assigned]);
        break;

    case 'export_report':
        $reportType = trim($_POST['report_type'] ?? 'csv');
        $query = 'SELECT s.student_id, u.full_name, COALESCE(s.department, "Unassigned") AS program, s.cgpa, p.department_id, p.assigned_at FROM placements p JOIN students s ON p.student_id = s.user_id LEFT JOIN users u ON u.id = s.user_id ORDER BY s.student_id ASC';
        $stmt = $pdo->query($query);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($reportType === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="placement-report.csv"');
            $output = fopen('php://output', 'w');
            fputcsv($output, array_keys($rows[0] ?? []));
            foreach ($rows as $row) {
                fputcsv($output, $row);
            }
            fclose($output);
            exit;
        }

        getJsonResponse(['success' => true, 'report' => $rows]);
        break;

    default:
        getJsonResponse(['success' => false, 'message' => 'Unknown admin action.'], 400);
        break;
}
