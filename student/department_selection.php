<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/functions.php';
ensureRole('student');
$user = getCurrentUser();

$message = '';
$messageType = 'success';
$errors = [];
$departments = [];
$existingChoice = [];
$avail = [];
$colleges = [];
$selectedStream = '';
$initialSelectionsAll = [];
$initialSelectionsByStream = ['Natural Science' => [], 'Social Science' => []];
$alreadySubmitted = false;
$placementRule = null;
$currentAcademicYearId = null;
$maxChoices = 0;
$minCgpa = null;
$choicePeriodOpen = false;
$choicePeriod = null;

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (isset($_SESSION['student_selection_message'])) {
  $message = (string) $_SESSION['student_selection_message'];
  $messageType = (string) ($_SESSION['student_selection_message_type'] ?? 'success');
  unset($_SESSION['student_selection_message'], $_SESSION['student_selection_message_type']);
}

try {
  $pdo = getPDO();

  $choicePeriod = $pdo->query('SELECT * FROM placement_periods ORDER BY created_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
  if ($choicePeriod && (int) ($choicePeriod['is_open'] ?? 0) === 1) {
    $now = new DateTimeImmutable();
    $start = !empty($choicePeriod['start_date']) ? new DateTimeImmutable($choicePeriod['start_date']) : null;
    $deadline = !empty($choicePeriod['deadline']) ? new DateTimeImmutable($choicePeriod['deadline']) : null;
    $choicePeriodOpen = (!$start || $now >= $start) && (!$deadline || $now->format('Y-m-d H:i') <= $deadline->format('Y-m-d H:i'));
  }
  if (!$choicePeriodOpen) {
    $errors[] = 'Department choice submission is currently closed or outside the allowed dates.';
  }

  $currentAcademicYearId = getCurrentAcademicYearId($pdo);
  if ($currentAcademicYearId !== null) {
    $placementRule = getActivePlacementRule($pdo, $currentAcademicYearId);
  }
  if ($placementRule) {
    $minCgpa = (float) $placementRule['min_cgpa'];
  } else {
    $errors[] = 'Department selection is not open because no active placement rule is configured.';
  }

  // Load student record by session user id
  $stmt = $pdo->prepare('SELECT * FROM students WHERE user_id = :uid LIMIT 1');
  $stmt->execute([':uid' => $user['id']]);
  $student = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$student) {
    $errors[] = 'Student profile not found. Please complete your profile first.';
    error_log('Department selection: no students row for user_id=' . (int) $user['id']);
  }

  // Load the live department catalog with its college and saved stream values.
  $deptQuery = 'SELECT d.id, d.code, d.name,
                       COALESCE(NULLIF(d.department_name, ""), d.name) AS department_name,
                       COALESCE(NULLIF(d.department_code, ""), d.code) AS department_code,
                       d.college_id, c.college_name AS college, c.stream,
                       d.capacity, d.registrar_capacity_limit, d.status
                FROM departments d
                INNER JOIN colleges c ON c.college_id = d.college_id
                WHERE d.status = "active"
                  AND c.status = "active"
                  AND c.stream IN (:natural_stream, :social_stream)
                ORDER BY c.stream, c.college_name, department_name';

  $deptStmt = $pdo->prepare($deptQuery);
  $deptStmt->execute([
    ':natural_stream' => 'Natural Science',
    ':social_stream' => 'Social Science',
  ]);
  $allDepts = $deptStmt->fetchAll(PDO::FETCH_ASSOC);
  $activeDepartmentCount = count($allDepts);
  $maxChoices = min(255, $activeDepartmentCount);
  if ($activeDepartmentCount < 1) {
    $errors[] = 'No active departments are currently available for selection.';
  }
  foreach ($allDepts as $d) {
    $dStatus = strtolower((string) ($d['status'] ?? ''));
    $d['__state'] = $dStatus === 'active' ? 'ACTIVE' : 'CLOSED';
    $d['name'] = trim((string) ($d['department_name'] ?? $d['name'] ?? '')) ?: (string) ($d['name'] ?? '');
    $departments[$d['id']] = $d;
  }

  // compute available slots per department (capacity - assigned placements)
  if (!empty($departments)) {
    $placeStmt = $pdo->prepare('SELECT department_id, COUNT(*) AS cnt FROM placements WHERE status = "assigned" AND department_id IN (' . implode(',', array_map('intval', array_keys($departments))) . ') GROUP BY department_id');
    $placeStmt->execute();
    $placed = [];
    while ($r = $placeStmt->fetch(PDO::FETCH_ASSOC)) {
      $placed[(int) $r['department_id']] = (int) $r['cnt'];
    }
    foreach ($departments as $id => $d) {
      $capacity = (int) min(
        (int) ($d['capacity'] ?? 0),
        (int) ($d['registrar_capacity_limit'] ?? $d['capacity'] ?? 0)
      );
      $assigned = $placed[$id] ?? 0;
      $avail[$id] = max(0, $capacity - $assigned);
    }
  }

  // Load the student's saved order; submitted rows remain permanently locked.
  $choiceStmt = $pdo->prepare(
    'SELECT dc.id, dc.department_id, dc.choice_order, dc.status, dc.submitted_at,
            COALESCE(NULLIF(d.department_name, ""), d.name) AS department_name,
            c.college_name, c.stream
     FROM department_choices dc
     INNER JOIN departments d ON d.id = dc.department_id
     INNER JOIN colleges c ON c.college_id = d.college_id
     WHERE dc.student_id = :sid
     ORDER BY dc.choice_order ASC'
  );
  $choiceStmt->execute([':sid' => $user['id']]);
  $rows = $choiceStmt->fetchAll(PDO::FETCH_ASSOC);
  if ($rows) {
    foreach ($rows as $r) {
      $ord = (int) ($r['choice_order'] ?? 0);
      if ($ord >= 1) {
        $existingChoice[$ord] = $r;
        if (strtolower((string) ($r['status'] ?? '')) === 'submitted') {
          $alreadySubmitted = true;
        }
        if (isset($initialSelectionsByStream[$r['stream']])) {
          $initialSelectionsByStream[$r['stream']][] = (int) $r['department_id'];
        }
        $initialSelectionsAll[] = (int) $r['department_id'];
      }
    }
  }

  // POST handling
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
      $errors[] = 'Invalid request token. Please refresh the page and try again.';
    }

    if (!$student) {
      $errors[] = 'Student profile not found.';
    } elseif (trim((string) ($student['phone'] ?? '')) === '') {
      $errors[] = 'Please add your phone number in your profile before selecting departments.';
    }

    $action = 'submit';
    if (isset($_POST['action']) && $_POST['action'] !== 'submit') {
      $errors[] = 'Invalid selection action.';
    }

    if ($alreadySubmitted) {
      $errors[] = 'Your department choices have already been submitted and are permanently locked. No further changes are allowed.';
    }
    if (!$choicePeriodOpen) {
      $errors[] = 'Department choice submission is currently closed or outside the allowed dates.';
    }

    $selectedStream = trim((string) ($_POST['stream'] ?? ''));
    $allActiveDepartmentsSelected = $selectedStream === 'All Active Departments';
    if (!in_array($selectedStream, ['Natural Science', 'Social Science', 'All Active Departments'], true)) {
      $errors[] = 'Select a valid department group.';
    }
    if ($selectedStream === 'All Active Departments') {
      $streamDepartmentCount = count($allDepts);
    } elseif (in_array($selectedStream, ['Natural Science', 'Social Science'], true)) {
      $streamDepartmentCount = count(array_filter(
        $allDepts,
        static fn(array $department): bool => ($department['stream'] ?? '') === $selectedStream
      ));
    } else {
      $streamDepartmentCount = 0;
    }

    $rawDepartmentIds = $_POST['department_ids'] ?? null;
    $rawRanks = $_POST['preference_ranks'] ?? null;
    $selected = [];
    $selectedDepartmentIds = [];
    if (!is_array($rawDepartmentIds) || !is_array($rawRanks) || count($rawDepartmentIds) !== count($rawRanks)) {
      $errors[] = 'The submitted preference order is invalid. Please review your choices and try again.';
    } elseif ($maxChoices < 1) {
      $errors[] = 'No valid placement rule is available.';
    } elseif ($streamDepartmentCount < 1 || count($rawDepartmentIds) !== $streamDepartmentCount) {
      $errors[] = 'You must select all ' . $streamDepartmentCount . ' active departments in the selected group.';
    } else {
      $departmentIdsInOrder = array_values($rawDepartmentIds);
      $ranksInOrder = array_values($rawRanks);
      foreach ($departmentIdsInOrder as $index => $rawId) {
        $departmentId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $rank = filter_var($ranksInOrder[$index] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($departmentId === false || $rank === false || $rank !== $index + 1) {
          $errors[] = 'Preference ranks must be unique and sequential, starting from 1.';
          break;
        }
        $selected[$rank] = $departmentId;
        $selectedDepartmentIds[] = $departmentId;
      }
    }

    if (count($selectedDepartmentIds) !== count(array_unique($selectedDepartmentIds))) {
      $errors[] = 'Please select different departments.';
    }

    if ($selectedDepartmentIds) {
      if ($allActiveDepartmentsSelected) {
        $initialSelectionsAll = $selectedDepartmentIds;
      } elseif (in_array($selectedStream, ['Natural Science', 'Social Science'], true)) {
        $initialSelectionsByStream[$selectedStream] = $selectedDepartmentIds;
      }
      $idPlaceholders = [];
      $params = [];
      $streamFilter = '';
      if (!$allActiveDepartmentsSelected) {
        $params[':stream'] = $selectedStream;
        $streamFilter = ' AND c.stream = :stream';
      }
      foreach ($selectedDepartmentIds as $index => $departmentId) {
        $placeholder = ':department_' . $index;
        $idPlaceholders[] = $placeholder;
        $params[$placeholder] = $departmentId;
      }
      $validStmt = $pdo->prepare(
        'SELECT d.id, d.status
         FROM departments d
         INNER JOIN colleges c ON c.college_id = d.college_id
         WHERE d.id IN (' . implode(',', $idPlaceholders) . ')
           AND d.status = "active" AND c.status = "active"' . $streamFilter
      );
      $validStmt->execute($params);
      $validRows = $validStmt->fetchAll(PDO::FETCH_ASSOC);
      $validById = [];
      foreach ($validRows as $validRow) {
        $validById[(int) $validRow['id']] = $validRow;
      }

      if (count($validById) !== count($selectedDepartmentIds)) {
        $errors[] = 'One or more selected departments are not active in the selected group.';
      } else {
        foreach ($selectedDepartmentIds as $departmentId) {
          $validRow = $validById[$departmentId];
          if (strtolower((string) $validRow['status']) !== 'active') {
            $errors[] = 'One or more selected departments are no longer active.';
            break;
          }
        }
      }
    }

    $elig = strtolower((string) ($student['eligibility_status'] ?? 'pending'));
    $allowedEligibility = ['pending', 'eligible', 'approved'];
    if ($action === 'submit' && !in_array($elig, $allowedEligibility, true)) {
      $errors[] = 'You are not eligible to submit department choices.';
    }

    if ($action === 'submit' && $minCgpa !== null && (float) ($student['cgpa'] ?? 0) < $minCgpa) {
      $errors[] = 'Your CGPA does not meet the minimum requirement of ' . number_format($minCgpa, 2) . '.';
    }

    if (empty($errors)) {
      $pdo->beginTransaction();
      try {
        $studentLockStmt = $pdo->prepare('SELECT id FROM users WHERE id = :sid FOR UPDATE');
        $studentLockStmt->execute([':sid' => $user['id']]);
        $submissionLockStmt = $pdo->prepare('SELECT id FROM department_choices WHERE student_id = :sid AND status = "submitted" LIMIT 1 FOR UPDATE');
        $submissionLockStmt->execute([':sid' => $user['id']]);
        if ($submissionLockStmt->fetch()) {
          throw new DomainException('Your department choices have already been submitted and are permanently locked. No further changes are allowed.');
        }

        $del = $pdo->prepare('DELETE FROM department_choices WHERE student_id = :sid');
        $del->execute([':sid' => $user['id']]);

        $ins = $pdo->prepare('INSERT INTO department_choices (student_id, department_id, choice_order, status, submitted_at, created_at) VALUES (:sid, :did, :order, :status, :submitted, :created)');
        $now = date('Y-m-d H:i:s');
        $status = 'submitted';
        $choicesToInsert = $selected;
        foreach ($choicesToInsert as $order => $did) {
          $ins->execute([
            ':sid' => $user['id'],
            ':did' => $did,
            ':order' => $order,
            ':status' => $status,
            ':submitted' => $now,
            ':created' => $now,
          ]);
        }

        $pdo->commit();
        $_SESSION['student_selection_message'] = 'Your department choices have been submitted and are permanently locked.';
        $_SESSION['student_selection_message_type'] = 'success';
        header('Location: department_selection.php');
        exit;
      } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        $errors[] = $e->getMessage();
      } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        error_log('Department save error: ' . $e->getMessage());
        $errors[] = 'Your department choices could not be saved. Please try again.';
      }
    }
  }

} catch (Throwable $e) {
  error_log('Department selection error: ' . $e->getMessage());
  $errors[] = 'An internal error occurred while loading department selection. Please try again later.';
}

$displayStream = in_array($selectedStream, ['Natural Science', 'Social Science', 'All Active Departments'], true) ? $selectedStream : '';
if ($displayStream === '') {
  $existingStreams = array_values(array_unique(array_filter(array_map(
    static fn(array $choice): string => (string) ($choice['stream'] ?? ''),
    array_values($existingChoice)
  ), static fn(string $stream): bool => in_array($stream, ['Natural Science', 'Social Science'], true))));
  if (count($existingStreams) > 1) {
    $displayStream = 'All Active Departments';
  } elseif ($existingStreams) {
    $displayStream = $existingStreams[0];
  }
}
$initialSelectedIds = $displayStream === 'All Active Departments'
  ? $initialSelectionsAll
  : ($initialSelectionsByStream[$displayStream] ?? []);
$departmentCatalog = array_values(array_map(static function (array $department) use ($avail): array {
  $departmentId = (int) $department['id'];
  return [
    'id' => $departmentId,
    'name' => (string) $department['name'],
    'college' => (string) $department['college'],
    'college_id' => (int) $department['college_id'],
    'code' => (string) ($department['department_code'] ?? ''),
    'stream' => (string) $department['stream'],
    'available' => (int) ($avail[$departmentId] ?? 0),
  ];
}, array_values($departments)));
$selectionBlocked = $alreadySubmitted || !$choicePeriodOpen || $maxChoices < 1;

?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Department Selection - MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
  <style>
    .preference-form {
      display: grid;
      gap: 1rem;
      margin-top: 1.25rem;
      padding: 1.25rem;
      border: 1px solid #dbe5f1;
      border-radius: 16px;
      background: #f8fbff;
    }

    .preference-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
      gap: .9rem;
    }

    .preference-field {
      display: grid;
      gap: .45rem;
      min-width: 0;
    }

    .preference-field label {
      color: #334155;
      font-size: .85rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .04em;
    }

    .preference-field select {
      width: 100%;
      min-height: 44px;
      padding: .65rem .75rem;
      border: 1px solid #b8c7da;
      border-radius: 10px;
      background: #fff;
      color: #0f172a;
      font: inherit;
      cursor: pointer;
    }

    .preference-field select:focus {
      border-color: #2563eb;
      outline: 3px solid rgba(37, 99, 235, .16);
    }

    .preference-summary {
      display: grid;
      gap: .45rem;
      padding: .85rem 1rem;
      border-left: 3px solid #2563eb;
      border-radius: 8px;
      background: #eef5ff;
      color: #475569;
    }

    .preference-summary strong {
      color: #0f172a;
    }

    .submit-selection {
      justify-self: start;
      min-height: 44px;
      padding: .7rem 1.1rem;
      border: 0;
      border-radius: 10px;
      background: #2563eb;
      color: #fff;
      font-weight: 700;
      cursor: pointer;
      transition: background .2s ease, transform .2s ease;
    }

    .submit-selection:hover:not(:disabled) {
      background: #1d4ed8;
      transform: translateY(-1px);
    }

    .submit-selection:disabled {
      background: #94a3b8;
      cursor: not-allowed;
    }

    .locked-status {
      margin-top: 1rem;
      padding: 1.25rem 1.5rem;
      border: 1px solid #bbf7d0;
      border-radius: 14px;
      background: linear-gradient(135deg, #ecfdf5 0%, #f0fdf4 100%);
      color: #14532d;
      box-shadow: inset 0 0 0 1px rgba(34, 197, 94, 0.06);
    }

    .locked-status h3 {
      margin: 0 0 .45rem;
      font-size: 1.35rem;
      color: #166534;
    }

    .locked-status p {
      margin: 0 0 .5rem;
      font-size: .98rem;
      line-height: 1.5;
    }

    .lock-badge {
      display: inline-flex;
      align-items: center;
      gap: .5rem;
      padding: .5rem .8rem;
      border-radius: 999px;
      background: #dcfce7;
      color: #14532d;
      font-weight: 700;
      letter-spacing: .02em;
    }

    .submitted-preferences {
      margin-top: 1rem;
      padding: .9rem 1rem;
      border: 1px solid #d5e6f3;
      border-radius: 12px;
      background: #f8fbff;
    }

    .submitted-preferences h4 {
      margin: 0 0 .75rem;
      color: #0f172a;
      font-size: 1.04rem;
    }

    .submitted-preferences ol {
      margin: 0;
      padding-left: 1.3rem;
      color: #1f2937;
      line-height: 1.8;
    }

    @media (max-width: 760px) {
      .preference-grid {
        grid-template-columns: 1fr;
      }

      .submit-selection {
        width: 100%;
      }
    }
  </style>
  <style>
    .badge {
      padding: .25rem .5rem;
      border-radius: .25rem;
      display: inline-block
    }

    .available {
      background: #d4edda;
      color: #155724
    }

    .full {
      background: #f8d7da;
      color: #721c24
    }

    .closed {
      background: #e2e3e5;
      color: #6c757d
    }
  </style>
  <style>
    .selection-flow {
      display: grid;
      gap: 1.25rem;
      margin-top: 1.25rem;
    }

    .selection-stepper {
      display: flex;
      flex-wrap: wrap;
      gap: .65rem;
      margin: 0;
      padding: 0;
      list-style: none;
    }

    .selection-stepper li {
      display: flex;
      align-items: center;
      gap: .55rem;
      border: 1px solid #d7e2ef;
      border-radius: 8px;
      padding: .65rem .85rem;
      color: #52647a;
      background: #f7faff;
      font-size: .9rem;
      font-weight: 700;
    }

    .selection-stepper li[aria-current="step"] {
      border-color: #164e7a;
      background: #e9f2fa;
      color: #102f4e;
    }

    .step-number {
      display: grid;
      width: 1.55rem;
      height: 1.55rem;
      place-items: center;
      border-radius: 50%;
      background: #dce8f3;
      color: #173c5e;
    }

    .selection-stepper [aria-current="step"] .step-number {
      background: #164e7a;
      color: #fff;
    }

    .stream-options {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 1rem;
    }

    .stream-choice {
      display: flex;
      min-height: 190px;
      flex-direction: column;
      align-items: flex-start;
      gap: .8rem;
      border: 1px solid #d6e1ed;
      border-top: 4px solid #174f7a;
      border-radius: 10px;
      padding: 1.35rem;
      background: #fff;
      color: #183a5b;
      text-align: left;
      box-shadow: 0 9px 24px rgba(15, 39, 66, .07);
      cursor: pointer;
      transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
    }

    .stream-choice:hover,
    .stream-choice:focus-visible {
      transform: translateY(-3px);
      box-shadow: 0 15px 28px rgba(15, 39, 66, .12);
      outline: 3px solid rgba(34, 104, 158, .18);
    }

    .stream-choice.social {
      border-top-color: #087c76;
    }

    .stream-choice.all-departments {
      grid-column: 1 / -1;
      min-height: 148px;
      border-color: #b9e5e2;
      border-top-color: #0f9b9a;
      background: linear-gradient(120deg, #effbfa 0%, #ffffff 72%);
    }

    .stream-choice.all-departments .stream-choice-icon {
      background: #d9f2ef;
      color: #087c76;
    }

    .stream-choice-icon {
      display: grid;
      width: 46px;
      height: 46px;
      place-items: center;
      border-radius: 8px;
      background: #e9f2fa;
      color: #174f7a;
      font-size: 1.25rem;
    }

    .stream-choice.social .stream-choice-icon {
      background: #e6f4f1;
      color: #087c76;
    }

    .stream-choice strong {
      font-size: 1.12rem;
    }

    .stream-choice span:last-child {
      color: #5b6b7d;
      line-height: 1.55;
    }

    .selection-toolbar {
      display: flex;
      flex-wrap: wrap;
      align-items: end;
      justify-content: space-between;
      gap: .9rem;
    }

    .selection-toolbar label {
      display: grid;
      width: min(100%, 430px);
      gap: .4rem;
      color: #243e59;
      font-weight: 700;
    }

    .selection-toolbar input {
      min-height: 44px;
      border: 1px solid #b9c9da;
      border-radius: 8px;
      padding: .65rem .8rem;
      font: inherit;
    }

    .selection-toolbar input:focus {
      border-color: #216998;
      outline: 3px solid rgba(33, 105, 152, .15);
    }

    .selection-count {
      color: #3e536b;
      font-weight: 700;
    }

    .selection-workspace {
      display: grid;
      grid-template-columns: minmax(0, 1.3fr) minmax(300px, .8fr);
      align-items: start;
      gap: 1.1rem;
    }

    .catalog-panel,
    .rank-panel {
      min-width: 0;
      border: 1px solid #dbe5ef;
      border-radius: 10px;
      padding: 1rem;
      background: #fff;
    }

    .catalog-panel h3,
    .rank-panel h3 {
      margin: 0 0 .8rem;
      color: #173a5b;
      font-size: 1.05rem;
    }

    .department-catalog {
      display: grid;
      gap: .65rem;
      max-height: 580px;
      overflow: auto;
      padding: .15rem .2rem .15rem 0;
    }

    .department-option {
      display: flex;
      width: 100%;
      align-items: center;
      justify-content: space-between;
      gap: .75rem;
      border: 1px solid #dce5ee;
      border-radius: 8px;
      padding: .8rem;
      background: #fff;
      color: #183a5b;
      text-align: left;
      cursor: pointer;
      transition: border-color .16s ease, background .16s ease, transform .16s ease;
    }

    .department-option:hover:not(:disabled) {
      transform: translateY(-1px);
      border-color: #5681a4;
      background: #f5f9fc;
    }

    .department-option[aria-pressed="true"] {
      border-color: #176c64;
      background: #edf8f5;
    }

    .department-option:disabled {
      color: #697789;
      background: #f4f6f8;
      cursor: not-allowed;
    }

    .department-option-main {
      display: grid;
      gap: .25rem;
      min-width: 0;
    }

    .department-option-main strong {
      overflow-wrap: anywhere;
    }

    .department-option-main small {
      color: #5e6f82;
    }

    .department-option-status {
      flex: 0 0 auto;
      color: #176c64;
      font-size: .87rem;
      font-weight: 800;
    }

    .rank-list,
    .review-list {
      display: grid;
      gap: .6rem;
      margin: 0;
      padding: 0;
      list-style: none;
    }

    .rank-row {
      display: grid;
      grid-template-columns: 2.5rem minmax(0, 1fr) auto;
      align-items: center;
      gap: .65rem;
      border: 1px solid #d8e3ed;
      border-radius: 8px;
      padding: .65rem;
      background: #f9fbfd;
    }

    .rank-row.first-preference {
      border-color: #b1c9dd;
      background: #eaf3fa;
    }

    .rank-number {
      display: grid;
      width: 2.25rem;
      height: 2.25rem;
      place-items: center;
      border-radius: 7px;
      background: #173f61;
      color: #fff;
      font-weight: 800;
    }

    .first-preference .rank-number {
      background: #0a756c;
    }

    .rank-details {
      display: grid;
      gap: .2rem;
      min-width: 0;
    }

    .rank-details strong {
      color: #193b5d;
      overflow-wrap: anywhere;
    }

    .rank-details small {
      color: #5c6c7e;
    }

    .rank-actions {
      display: flex;
      gap: .3rem;
    }

    .rank-action {
      display: grid;
      width: 36px;
      height: 36px;
      place-items: center;
      border: 1px solid #cbd8e4;
      border-radius: 7px;
      background: #fff;
      color: #1e4d72;
      cursor: pointer;
    }

    .rank-action:hover:not(:disabled) {
      background: #e8f1f8;
    }

    .rank-action.remove {
      color: #a43b3b;
    }

    .rank-action:disabled {
      opacity: .42;
      cursor: not-allowed;
    }

    .review-box {
      display: grid;
      gap: .65rem;
      margin-top: 1rem;
      border-top: 1px solid #e1e8ef;
      padding-top: 1rem;
    }

    .review-box h4 {
      margin: 0;
      color: #173a5b;
    }

    .review-meta {
      color: #4c6075;
      font-size: .92rem;
    }

    .empty-selection {
      border: 1px dashed #bdcbd9;
      border-radius: 8px;
      padding: 1rem;
      color: #637286;
      text-align: center;
    }

    .selection-actions {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      gap: .75rem;
    }

    .secondary-selection-action {
      min-height: 44px;
      border: 1px solid #b9c9da;
      border-radius: 8px;
      padding: .65rem .9rem;
      background: #fff;
      color: #17466c;
      font: inherit;
      font-weight: 700;
      cursor: pointer;
    }

    .secondary-selection-action:hover {
      background: #eef5fa;
    }

    .selection-reminder {
      margin: .9rem 0;
    }

    .selection-error {
      border-left: 4px solid #b83b3b;
      background: #fff4f4;
    }

    [hidden] {
      display: none !important;
    }

    @media (max-width: 900px) {
      .selection-workspace {
        grid-template-columns: minmax(0, 1fr);
      }

      .department-catalog {
        max-height: 420px;
      }
    }

    @media (max-width: 640px) {
      .stream-options {
        grid-template-columns: minmax(0, 1fr);
      }

      .stream-choice {
        min-height: 0;
      }

      .selection-toolbar {
        align-items: stretch;
      }

      .selection-count {
        width: 100%;
      }

      .rank-row {
        grid-template-columns: 2.25rem minmax(0, 1fr);
      }

      .rank-actions {
        grid-column: 2;
      }

      .selection-actions>* {
        width: 100%;
      }
    }

    @media (prefers-reduced-motion: reduce) {

      .stream-choice,
      .department-option {
        transition: none;
      }
    }
  </style>
</head>

<body class="department-selection-page">
  <div class="layout">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="main-area">
      <header class="topbar">
        <div>
          <p class="helper-text">Department Selection</p>
          <h1 class="page-title">Select Your Departments</h1>
        </div>
      </header>

      <section class="card table-card">
        <?php if ($alreadySubmitted): ?>
          <div class="locked-status">
            <h3>Department Selection Submitted</h3>
            <p>Your ranked department preferences have been submitted.</p>
            <div class="lock-badge"><i class="fa-solid fa-lock" aria-hidden="true"></i> Permanently locked</div>
            <p>Your department choices cannot be changed after submission.</p>
          </div>
        <?php elseif ($message): ?>
          <div class="alert"><?php echo e($message); ?></div>
        <?php endif; ?>
        <?php if ($errors):
          foreach ($errors as $err): ?>
            <div class="alert selection-error" role="alert"><?php echo e($err); ?></div><?php endforeach; endif; ?>

        <?php if (!empty($student)): ?>
          <div class="selection-student-summary">
            <strong>Student:</strong> <?php echo e($student['full_name'] ?? $user['full_name']); ?> &nbsp;|
            <strong>Eligibility:</strong> <?php echo e(strtoupper($student['eligibility_status'] ?? 'N/A')); ?>
          </div>

          <?php if (!$choicePeriodOpen && !$alreadySubmitted): ?>
            <div class="alert" role="status">Department choice submission is currently closed or outside the allowed dates.
              You can still browse departments.</div>
          <?php endif; ?>

          <div class="selection-flow" id="selectionFlow" data-max-choices="<?php echo e((string) $maxChoices); ?>"
            data-selection-blocked="<?php echo $selectionBlocked ? 'true' : 'false'; ?>">
            <ol class="selection-stepper" aria-label="Selection steps">
              <li id="step-stream" aria-current="step"><span class="step-number">1</span> Choose group</li>
              <li id="step-departments"><span class="step-number">2</span> Choose departments</li>
              <li id="step-review"><span class="step-number">3</span> Review and submit</li>
            </ol>

            <section id="stream-step" aria-labelledby="stream-heading">
              <h2 id="stream-heading">Choose a department group</h2>
              <div class="stream-options">
                <button class="stream-choice" type="button" data-stream="Natural Science">
                  <span class="stream-choice-icon"><i class="fa-solid fa-flask" aria-hidden="true"></i></span>
                  <strong>Natural Science</strong>
                  <span>Browse active departments across Natural Science colleges.</span>
                </button>
                <button class="stream-choice social" type="button" data-stream="Social Science">
                  <span class="stream-choice-icon"><i class="fa-solid fa-scale-balanced" aria-hidden="true"></i></span>
                  <strong>Social Science</strong>
                  <span>Browse active departments across Social Science colleges.</span>
                </button>
              </div>
            </section>

            <section id="departments-step" aria-labelledby="departments-heading" hidden>
              <div class="selection-toolbar">
                <label for="department-search">Search departments
                  <input type="search" id="department-search" placeholder="Department or college name"
                    autocomplete="off" />
                </label>
                <span class="selection-count" id="department-count" aria-live="polite"></span>
              </div>
              <div class="selection-workspace">
                <section class="catalog-panel" aria-labelledby="departments-heading">
                  <h3 id="departments-heading"></h3>
                  <div class="department-catalog" id="department-catalog"></div>
                  <p class="empty-selection" id="catalog-empty" hidden>No departments match this search.</p>
                </section>
                <section class="rank-panel" aria-labelledby="rank-heading">
                  <h3 id="rank-heading">Your preference order</h3>
                  <p class="review-meta" id="rank-count" aria-live="polite"></p>
                  <ol class="rank-list" id="rank-list"></ol>
                  <p class="empty-selection" id="rank-empty">Select departments to start ranking them.</p>
                  <div class="review-box" id="review-box">
                    <h4>Review before submission</h4>
                    <p class="review-meta" id="review-stream"></p>
                    <p class="review-meta" id="review-total"></p>
                    <ol class="review-list" id="review-list"></ol>
                  </div>
                </section>
              </div>
              <div class="selection-actions">
                <button class="secondary-selection-action" id="change-stream" type="button">
                  <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Change department group
                </button>
                <button class="submit-selection" id="submit-selection" type="submit" form="selectionForm" disabled>Submit
                  Selection</button>
              </div>
            </section>
          </div>
          <form method="post" action="" id="selectionForm">
            <input type="hidden" name="csrf_token" value="<?php echo e(getCsrfToken()); ?>" />
            <input type="hidden" name="action" value="submit" />
            <input type="hidden" name="stream" id="selected-stream" value="<?php echo e($displayStream); ?>" />
            <div id="ranked-inputs"></div>
          </form>
        <?php else: ?>
          <p><?php echo e('Student profile not found.'); ?></p>
        <?php endif; ?>
      </section>
    </main>
  </div>

  <script>
    (function () {
      const flow = document.getElementById('selectionFlow');
      const form = document.getElementById('selectionForm');
      if (!flow || !form) return;

      let maxChoices = 0;
      const selectionBlocked = flow.dataset.selectionBlocked === 'true';
      const catalog = <?php echo json_encode($departmentCatalog, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR); ?>;
      const initialStream = <?php echo json_encode($displayStream, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR); ?>;
      const initialSelectionIds = <?php echo json_encode(array_values($initialSelectedIds), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR); ?>;
      const streamStep = document.getElementById('stream-step');
      const departmentsStep = document.getElementById('departments-step');
      const selectedStreamField = document.getElementById('selected-stream');
      const departmentCatalog = document.getElementById('department-catalog');
      const rankList = document.getElementById('rank-list');
      const rankEmpty = document.getElementById('rank-empty');
      const catalogEmpty = document.getElementById('catalog-empty');
      const searchField = document.getElementById('department-search');
      const submitButton = document.getElementById('submit-selection');
      const rankedInputs = document.getElementById('ranked-inputs');
      const selections = new Map(catalog.map((department) => [String(department.id), department]));
      let activeStream = '';
      let selectedIds = [];

      const ordinal = (number) => {
        const remainder = number % 100;
        if (remainder >= 11 && remainder <= 13) return `${number}th`;
        return `${number}${number % 10 === 1 ? 'st' : number % 10 === 2 ? 'nd' : number % 10 === 3 ? 'rd' : 'th'}`;
      };

      const makeElement = (tag, className, text) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
      };

      function updateSteps(step) {
        for (const [name, id] of [['stream', 'step-stream'], ['departments', 'step-departments'], ['review', 'step-review']]) {
          const stepElement = document.getElementById(id);
          if (step === name) stepElement.setAttribute('aria-current', 'step');
          else stepElement.removeAttribute('aria-current');
        }
      }

      function renderCatalog() {
        const query = searchField.value.trim().toLocaleLowerCase();
        const selected = new Set(selectedIds);
        const streamDepartments = activeStream === 'All Active Departments'
          ? catalog
          : catalog.filter((department) => department.stream === activeStream);
        const visible = streamDepartments.filter((department) =>
          `${department.name} ${department.college} ${department.code}`.toLocaleLowerCase().includes(query));
        departmentCatalog.replaceChildren();
        catalogEmpty.textContent = query ? 'No departments match this search.' : 'No active departments are available in this stream.';
        catalogEmpty.hidden = visible.length > 0;
        document.getElementById('department-count').textContent = query
          ? `Showing ${visible.length} of ${streamDepartments.length} active departments`
          : `${streamDepartments.length} active departments`;

        visible.forEach((department) => {
          const id = String(department.id);
          const isSelected = selected.has(id);
          const atLimit = selectedIds.length >= maxChoices && !isSelected;
          const full = department.available <= 0 && !isSelected;
          const button = makeElement('button', 'department-option');
          button.type = 'button';
          button.dataset.departmentId = id;
          button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
          button.disabled = selectionBlocked || atLimit;
          const main = makeElement('span', 'department-option-main');
          main.append(makeElement('strong', '', department.name));
          const detail = [department.college];
          if (department.code) detail.push(`Code ${department.code}`);
          detail.push(department.available > 0 ? `${department.available} available` : 'No available places');
          main.append(makeElement('small', '', detail.join(' · ')));
          button.append(main);
          button.append(makeElement('span', 'department-option-status', isSelected ? 'Selected' : (full ? 'Full' : 'Add')));
          departmentCatalog.append(button);
        });
      }

      function updateReview() {
        const reviewList = document.getElementById('review-list');
        reviewList.replaceChildren();
        selectedIds.forEach((id, index) => {
          const department = selections.get(id);
          if (!department) return;
          const item = makeElement('li', '', `${ordinal(index + 1)} preference: ${department.name} — ${department.college}`);
          reviewList.append(item);
        });
        document.getElementById('review-stream').textContent = `Selected group: ${activeStream || 'Not selected'}`;
        document.getElementById('review-total').textContent = `Total preferences: ${selectedIds.length} of ${maxChoices} required`;
      }

      function renderRanks() {
        rankList.replaceChildren();
        rankEmpty.hidden = selectedIds.length > 0;
        document.getElementById('rank-count').textContent = `Selected ${selectedIds.length} of ${maxChoices} required`;
        rankedInputs.replaceChildren();

        selectedIds.forEach((id, index) => {
          const department = selections.get(id);
          if (!department) return;
          const row = makeElement('li', `rank-row${index === 0 ? ' first-preference' : ''}`);
          row.append(makeElement('span', 'rank-number', String(index + 1)));
          const details = makeElement('span', 'rank-details');
          details.append(makeElement('strong', '', `${ordinal(index + 1)} Preference: ${department.name}`));
          details.append(makeElement('small', '', department.college));
          row.append(details);

          const actions = makeElement('span', 'rank-actions');
          const moveUp = makeElement('button', 'rank-action');
          moveUp.type = 'button';
          moveUp.dataset.move = 'up';
          moveUp.dataset.index = String(index);
          moveUp.setAttribute('aria-label', `Move ${department.name} up`);
          moveUp.title = 'Move up';
          moveUp.disabled = selectionBlocked || index === 0;
          const upIcon = makeElement('i', 'fa-solid fa-arrow-up');
          upIcon.setAttribute('aria-hidden', 'true');
          moveUp.append(upIcon);

          const moveDown = makeElement('button', 'rank-action');
          moveDown.type = 'button';
          moveDown.dataset.move = 'down';
          moveDown.dataset.index = String(index);
          moveDown.setAttribute('aria-label', `Move ${department.name} down`);
          moveDown.title = 'Move down';
          moveDown.disabled = selectionBlocked || index === selectedIds.length - 1;
          const downIcon = makeElement('i', 'fa-solid fa-arrow-down');
          downIcon.setAttribute('aria-hidden', 'true');
          moveDown.append(downIcon);

          const remove = makeElement('button', 'rank-action remove');
          remove.type = 'button';
          remove.dataset.remove = id;
          remove.setAttribute('aria-label', `Remove ${department.name}`);
          remove.title = 'Remove';
          remove.disabled = selectionBlocked;
          const removeIcon = makeElement('i', 'fa-solid fa-xmark');
          removeIcon.setAttribute('aria-hidden', 'true');
          remove.append(removeIcon);
          actions.append(moveUp, moveDown, remove);
          row.append(actions);
          rankList.append(row);

          const departmentInput = makeElement('input');
          departmentInput.type = 'hidden';
          departmentInput.name = 'department_ids[]';
          departmentInput.value = id;
          const rankInput = makeElement('input');
          rankInput.type = 'hidden';
          rankInput.name = 'preference_ranks[]';
          rankInput.value = String(index + 1);
          rankedInputs.append(departmentInput, rankInput);
        });

        document.getElementById('selected-stream').value = activeStream;
        submitButton.disabled = selectionBlocked || selectedIds.length !== maxChoices;
        updateSteps(selectedIds.length > 0 ? 'review' : 'departments');
        renderCatalog();
        updateReview();
      }

      function showStream(stream, preserveSelections = false) {
        activeStream = stream;
        const availableChoices = stream === 'All Active Departments'
          ? catalog.length
          : catalog.filter((department) => department.stream === stream).length;
        maxChoices = availableChoices;
        selectedStreamField.value = stream;
        if (!preserveSelections) {
          selectedIds = initialStream === stream
            ? initialSelectionIds.filter((id) => selections.has(String(id))
              && (stream === 'All Active Departments' || selections.get(String(id)).stream === stream)).map(String)
            : [];
        }
        streamStep.hidden = true;
        departmentsStep.hidden = false;
        document.getElementById('departments-heading').textContent = stream === 'All Active Departments'
          ? stream
          : `${stream} Departments`;
        updateSteps('departments');
        renderRanks();
      }

      flow.addEventListener('click', (event) => {
        const streamButton = event.target.closest('[data-stream]');
        if (streamButton) {
          showStream(streamButton.dataset.stream);
          searchField.value = '';
          return;
        }

        const departmentButton = event.target.closest('[data-department-id]');
        if (departmentButton && !departmentButton.disabled) {
          const id = departmentButton.dataset.departmentId;
          selectedIds = selectedIds.includes(id) ? selectedIds.filter((selectedId) => selectedId !== id) : [...selectedIds, id];
          renderRanks();
          return;
        }

        const removeButton = event.target.closest('[data-remove]');
        if (removeButton && !removeButton.disabled) {
          selectedIds = selectedIds.filter((id) => id !== removeButton.dataset.remove);
          renderRanks();
          return;
        }

        const moveButton = event.target.closest('[data-move]');
        if (moveButton && !moveButton.disabled) {
          const index = Number(moveButton.dataset.index);
          const target = moveButton.dataset.move === 'up' ? index - 1 : index + 1;
          if (target >= 0 && target < selectedIds.length) {
            [selectedIds[index], selectedIds[target]] = [selectedIds[target], selectedIds[index]];
            renderRanks();
          }
          return;
        }

        if (event.target.closest('#change-stream')) {
          selectedIds = [];
          activeStream = '';
          streamStep.hidden = false;
          departmentsStep.hidden = true;
          selectedStreamField.value = '';
          updateSteps('stream');
        }
      });

      searchField.addEventListener('input', renderCatalog);
      form.addEventListener('submit', (event) => {
        if (selectionBlocked || selectedIds.length !== maxChoices || !activeStream
          || new Set(selectedIds).size !== selectedIds.length) {
          event.preventDefault();
          return;
        }
        const ranks = Array.from(rankedInputs.querySelectorAll('[name="preference_ranks[]"]'), (input) => Number(input.value));
        if (ranks.some((rank, index) => rank !== index + 1)) event.preventDefault();
      });

      updateSteps('stream');
      if (initialStream) showStream(initialStream);
    })();
  </script>
  <?php include __DIR__ . '/_footer.php'; ?>
</body>

</html>