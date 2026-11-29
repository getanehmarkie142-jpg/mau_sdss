<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';

class PlacementAlgorithm
{
    private PDO $pdo;
    private int $academicYearId;
    private ?int $createdBy;
    private ?string $stream;
    private ?array $placementRule = null;
    private int $placementRunId = 0;
    private array $placementRunLog = [];
    private array $statistics = [];

    public function __construct(PDO $pdo, int $academicYearId, ?int $createdBy = null, ?string $stream = null)
    {
        if ($stream !== null && !in_array($stream, ['Natural Science', 'Social Science'], true)) {
            throw new InvalidArgumentException('Invalid academic stream.');
        }

        $this->pdo = $pdo;
        $this->academicYearId = $academicYearId;
        $this->createdBy = $createdBy;
        $this->stream = $stream;
    }

    public function execute(): array
    {
        $lockName = 'mausdss_placement_' . $this->academicYearId;
        $lockAcquired = false;

        try {
            $lockStmt = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
            $lockStmt->execute([':lock_name' => $lockName]);
            $lockAcquired = (int) $lockStmt->fetchColumn() === 1;
            if (!$lockAcquired) {
                throw new RuntimeException('Another placement run is already in progress for this academic year.');
            }

            $this->pdo->beginTransaction();
            $this->validate();
            $this->run();
            $this->pdo->commit();

            return [
                'success' => true,
                'message' => 'Placement completed successfully.',
                'statistics' => $this->statistics,
                'log' => $this->placementRunLog,
            ];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->log('Placement failed: ' . $exception->getMessage());
            $userMessage = $exception instanceof PDOException
                ? 'Placement could not be completed because of a database error. Please try again or contact the system administrator.'
                : $exception->getMessage();

            return [
                'success' => false,
                'message' => $userMessage,
                'error' => $userMessage,
                'log' => $this->placementRunLog,
            ];
        } finally {
            if ($lockAcquired) {
                try {
                    $releaseStmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                    $releaseStmt->execute([':lock_name' => $lockName]);
                } catch (Throwable $exception) {
                    error_log('Could not release placement lock: ' . $exception->getMessage());
                }
            }
        }
    }

    private function validate(): void
    {
        $yearStmt = $this->pdo->prepare('SELECT id FROM academic_years WHERE id = :id');
        $yearStmt->execute([':id' => $this->academicYearId]);
        if (!$yearStmt->fetchColumn()) {
            throw new RuntimeException('Academic year not found.');
        }

        $this->placementRule = getActivePlacementRule($this->pdo, $this->academicYearId);
        if (!$this->placementRule) {
            throw new RuntimeException('No active placement rule is configured for this academic year.');
        }

        $affirmativeActionScores = getAffirmativeActionScores($this->pdo);
        $this->placementRule['female_affirmative_action_score'] = $affirmativeActionScores['female'];
        $this->placementRule['disability_affirmative_action_score'] = $affirmativeActionScores['disability'];
        $this->placementRule['minority_affirmative_action_score'] = $affirmativeActionScores['minority'];

        $maxChoices = (int) ($this->placementRule['max_choices'] ?? 0);
        if ($maxChoices < 1 || $maxChoices > 255) {
            throw new RuntimeException('The active placement rule has an invalid preference limit.');
        }

        $this->log('Placement rule loaded: ' . json_encode([
            'rule_id' => (int) $this->placementRule['id'],
            'academic_stream' => $this->stream,
            'min_cgpa' => (float) $this->placementRule['min_cgpa'],
            'max_choices' => $maxChoices,
            'tie_breaker' => (string) $this->placementRule['tie_breaker'],
        ], JSON_THROW_ON_ERROR));
    }

    private function run(): void
    {
        $minCgpa = (float) $this->placementRule['min_cgpa'];
        $tieBreaker = (string) $this->placementRule['tie_breaker'];

        $departments = $this->getDepartmentCapacities();
        if ($this->stream !== null && !$departments) {
            throw new RuntimeException('No active departments were found for the selected stream.');
        }

        $students = $this->getEligibleStudents($minCgpa);
        if (!$students) {
            if ($this->stream !== null) {
                throw new RuntimeException('No eligible students were found for the selected stream.');
            }
            throw new RuntimeException('No eligible students with submitted department preferences are ready for placement.');
        }
        $this->log('Eligible students with submitted preferences: ' . count($students));

        $choicesByStudent = $this->getStudentChoices($students);
        $rankedParticipants = $this->rankStudents($students, $choicesByStudent, $tieBreaker);
        $activeDepartmentCount = count(array_filter(
            $departments,
            static fn(array $department): bool => $department['department_status'] === 'active'
                && $department['college_status'] === 'active'
                && in_array($department['stream'], ['Natural Science', 'Social Science'], true)
        ));
        $maxChoices = min(255, $activeDepartmentCount);
        if ($maxChoices < 1) {
            throw new RuntimeException('No active departments are available for placement.');
        }
        $this->log('Maximum preferences for this run set to active departments: ' . $maxChoices);
        $inputSignature = $this->createInputSignature($rankedParticipants, $departments);
        $this->rejectDuplicateRun($inputSignature);
        $rankedStudents = array_values(array_filter(
            $rankedParticipants,
            static fn(array $student): bool => empty($student['already_assigned'])
        ));
        if (!$rankedStudents) {
            throw new RuntimeException('There are no newly eligible students to allocate. Previously assigned students remain unchanged.');
        }

        $runStmt = $this->pdo->prepare(
            'INSERT INTO placement_runs (created_by, student_count, status, notes)
             VALUES (:created_by, :student_count, "running", :notes)'
        );
        $runStmt->execute([
            ':created_by' => $this->createdBy,
            ':student_count' => count($rankedStudents),
            ':notes' => json_encode([
                'academic_year_id' => $this->academicYearId,
                'placement_rule_id' => (int) $this->placementRule['id'],
                'academic_stream' => $this->stream,
                'input_signature' => $inputSignature,
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->placementRunId = (int) $this->pdo->lastInsertId();

        $outcomes = $this->allocateStudents($rankedStudents, $departments, $maxChoices);
        $cutoffs = [];
        foreach ($outcomes as $outcome) {
            if ($outcome['allocation_status'] !== 'assigned') {
                continue;
            }
            $departmentId = (int) $outcome['department_id'];
            $score = (float) $outcome['final_merit'];
            $cutoffs[$departmentId] = isset($cutoffs[$departmentId])
                ? min($cutoffs[$departmentId], $score)
                : $score;
        }

        $notificationsSent = $this->saveOutcomes($outcomes, $cutoffs, $inputSignature);
        $savedResultsStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM placement_run_results WHERE placement_run_id = :placement_run_id'
        );
        $savedResultsStmt->execute([':placement_run_id' => $this->placementRunId]);
        if ((int) $savedResultsStmt->fetchColumn() !== count($outcomes)) {
            throw new RuntimeException('Placement results could not be verified in the database. No changes were committed.');
        }

        $expectedAssignments = count(array_filter(
            $outcomes,
            static fn(array $outcome): bool => $outcome['allocation_status'] === 'assigned'
        ));
        $savedPlacementsStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM placements
             WHERE placement_run_id = :placement_run_id AND status = "assigned"'
        );
        $savedPlacementsStmt->execute([':placement_run_id' => $this->placementRunId]);
        if ((int) $savedPlacementsStmt->fetchColumn() !== $expectedAssignments) {
            throw new RuntimeException('Student assignments could not be verified in the database. No changes were committed.');
        }

        $placed = count($cutoffs ? array_filter($outcomes, static fn(array $outcome): bool => $outcome['allocation_status'] === 'assigned') : []);
        $unplaced = count($outcomes) - $placed;
        $reasonCounts = [];
        foreach ($outcomes as $outcome) {
            if ($outcome['allocation_status'] === 'unassigned') {
                $reason = (string) $outcome['unassigned_reason'];
                $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
            }
        }

        $summary = [
            'academic_year_id' => $this->academicYearId,
            'placement_rule_id' => (int) $this->placementRule['id'],
            'academic_stream' => $this->stream,
            'input_signature' => $inputSignature,
            'cutoff_merit_scores' => $cutoffs,
            'unassigned_reasons' => $reasonCounts,
        ];
        $finishStmt = $this->pdo->prepare(
            'UPDATE placement_runs
             SET placed_count = :placed, unplaced_count = :unplaced, status = "completed",
                 completed_at = CURRENT_TIMESTAMP, notes = :notes
             WHERE id = :id'
        );
        $finishStmt->execute([
            ':placed' => $placed,
            ':unplaced' => $unplaced,
            ':notes' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ':id' => $this->placementRunId,
        ]);

        auditLog(
            $this->pdo,
            'PLACEMENT_RUN_EXECUTED',
            'placement_runs',
            $this->placementRunId,
            "Processed " . count($outcomes) . " eligible students; placed {$placed}; unassigned {$unplaced}."
        );

        $this->statistics = [
            'run_id' => $this->placementRunId,
            'total_students' => count($outcomes),
            'total_placed' => $placed,
            'placed_count' => $placed,
            'unplaced_count' => $unplaced,
            'departments_used' => count($cutoffs),
            'cutoff_merit_scores' => $cutoffs,
            'affirmative_action_summary' => $this->getAffirmativeActionSummary($outcomes),
            'notifications_sent' => $notificationsSent,
        ];
        $this->log("Placement completed: {$placed} assigned, {$unplaced} unassigned.");
    }

    private function getEligibleStudents(float $minCgpa): array
    {
        $submissionStreamFilter = '';
        $eligibleStreamFilter = '';
        $params = [':min_cgpa' => $minCgpa];
        if ($this->stream !== null) {
            $submissionStreamFilter = '
        AND EXISTS (
            SELECT 1 FROM departments stream_department
            INNER JOIN colleges stream_college ON stream_college.college_id = stream_department.college_id
            WHERE stream_department.id = dc.department_id
              AND stream_department.status = "active"
              AND stream_college.status = "active"
              AND stream_college.stream = :submission_stream
        )';
            $eligibleStreamFilter = '
      AND EXISTS (
          SELECT 1 FROM departments stream_department
          INNER JOIN colleges stream_college ON stream_college.college_id = stream_department.college_id
          WHERE stream_department.id = dc.department_id
            AND stream_department.status = "active"
            AND stream_college.status = "active"
            AND stream_college.stream = :eligible_stream
      )';
            $params[':submission_stream'] = $this->stream;
            $params[':eligible_stream'] = $this->stream;
        }

        $stmt = $this->pdo->prepare(<<<SQL
SELECT s.user_id AS id,
       s.student_id,
    u.full_name AS student_name,
    s.gender,
    s.disability,
    s.minority,
       s.created_at,
    ar.merit_score AS base_merit,
       CASE
           WHEN COALESCE(s.student_type, ar.student_type) = 'first_semester'
               THEN COALESCE(NULLIF(ar.first_semester_sgpa, 0), NULLIF(s.sgpa, 0), 0)
           ELSE COALESCE(NULLIF(ar.other_first_year_gpa, 0), NULLIF(s.cgpa, 0), 0)
       END AS qualifying_gpa,
       (SELECT MIN(COALESCE(dc.submitted_at, dc.created_at))
        FROM department_choices dc
        WHERE dc.student_id = s.user_id AND dc.status = 'submitted'{$submissionStreamFilter}) AS first_submission
    , EXISTS (SELECT 1 FROM placements current_placement
           WHERE current_placement.student_id = s.user_id AND current_placement.status = 'assigned') AS already_assigned
FROM students s
INNER JOIN users u ON u.id = s.user_id AND u.role = 'student' AND u.status = 'ACTIVE'
INNER JOIN student_academic_results ar
    ON ar.student_id = s.user_id AND ar.calculation_status = 'calculated'
WHERE s.eligibility_status IN ('eligible', 'approved')
  AND CASE
          WHEN COALESCE(s.student_type, ar.student_type) = 'first_semester'
              THEN COALESCE(NULLIF(ar.first_semester_sgpa, 0), NULLIF(s.sgpa, 0), 0)
          ELSE COALESCE(NULLIF(ar.other_first_year_gpa, 0), NULLIF(s.cgpa, 0), 0)
      END >= :min_cgpa
  AND EXISTS (
      SELECT 1 FROM department_choices dc
      WHERE dc.student_id = s.user_id AND dc.status = 'submitted'
            {$eligibleStreamFilter}
  )
ORDER BY ar.merit_score DESC, s.user_id ASC
SQL);
        $stmt->execute($params);
        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($students as &$student) {
            $student = array_merge($student, self::calculateAffirmativeAction($student, $this->placementRule));
        }
        unset($student);
        return $students;
    }

    public static function calculateAffirmativeAction(array $student, ?array $placementRule = null): array
    {
        $gender = strtolower(trim((string) ($student['gender'] ?? '')));
        $disability = strtolower(trim((string) ($student['disability'] ?? '')));
        $minority = strtolower(trim((string) ($student['minority'] ?? '')));
        $isFemale = in_array($gender, ['female', 'f'], true);
        $hasDisability = in_array($disability, ['yes', 'y', 'true', '1', 'disabled', 'with_disability'], true);
        $isMinority = in_array($minority, ['yes', 'y', 'true', '1', 'minority', 'minority_group'], true);
        $femaleScore = max(0.0, (float) ($placementRule['female_affirmative_action_score'] ?? 0));
        $disabilityScore = max(0.0, (float) ($placementRule['disability_affirmative_action_score'] ?? 0));
        $minorityScore = max(0.0, (float) ($placementRule['minority_affirmative_action_score'] ?? 0));
        $femalePoints = $isFemale ? $femaleScore : 0.0;
        $disabilityPoints = $hasDisability ? $disabilityScore : 0.0;
        $minorityPoints = $isMinority ? $minorityScore : 0.0;
        $totalAffirmativeAction = $femalePoints + $disabilityPoints + $minorityPoints;
        $baseMerit = (float) ($student['base_merit'] ?? 0);

        return [
            'female_points' => round($femalePoints, 2),
            'disability_points' => round($disabilityPoints, 2),
            'minority_points' => round($minorityPoints, 2),
            'total_affirmative_action' => round($totalAffirmativeAction, 2),
            'final_merit' => round($baseMerit + $totalAffirmativeAction, 2),
        ];
    }

    private function getAffirmativeActionSummary(array $outcomes): array
    {
        $summary = [
            'female_students_receiving_points' => 0,
            'students_with_disability_receiving_points' => 0,
            'minority_students_receiving_points' => 0,
            'students_receiving_points' => 0,
            'total_points_awarded' => 0,
        ];

        foreach ($outcomes as $outcome) {
            $summary['female_students_receiving_points'] += $outcome['female_points'] > 0 ? 1 : 0;
            $summary['students_with_disability_receiving_points'] += $outcome['disability_points'] > 0 ? 1 : 0;
            $summary['minority_students_receiving_points'] += $outcome['minority_points'] > 0 ? 1 : 0;
            $summary['students_receiving_points'] += $outcome['total_affirmative_action'] > 0 ? 1 : 0;
            $summary['total_points_awarded'] += (float) $outcome['total_affirmative_action'];
        }

        return $summary;
    }

    private function getStudentChoices(array $students): array
    {
        if (!$students) {
            return [];
        }
        $studentIds = array_map(static fn(array $student): int => (int) $student['id'], $students);
        $placeholders = [];
        $params = [];
        foreach ($studentIds as $index => $studentId) {
            $placeholder = ':student_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $studentId;
        }
        $streamFilter = '';
        if ($this->stream !== null) {
            $streamFilter = ' AND d.status = "active" AND c.status = "active" AND c.stream = :stream';
            $params[':stream'] = $this->stream;
        }
        $stmt = $this->pdo->prepare("SELECT dc.student_id, dc.department_id, dc.choice_order,
                    d.status AS department_status,
                    COALESCE(NULLIF(d.department_name, ''), d.name) AS department_name,
                    COALESCE(NULLIF(d.department_code, ''), d.code) AS department_code,
                    d.min_merit_score,
                    c.status AS college_status, c.stream, c.college_name
             FROM department_choices dc
             LEFT JOIN departments d ON d.id = dc.department_id
             LEFT JOIN colleges c ON c.college_id = d.college_id
               WHERE dc.student_id IN (" . implode(',', $placeholders) . ") AND dc.status = 'submitted'{$streamFilter}
             ORDER BY dc.student_id, dc.choice_order");
        $stmt->execute($params);
        $choices = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $studentId = (int) $row['student_id'];
            $choices[$studentId][] = [
                'department_id' => (int) $row['department_id'],
                'choice_order' => (int) $row['choice_order'],
                'department_status' => (string) ($row['department_status'] ?? ''),
                'department_name' => (string) ($row['department_name'] ?? ''),
                'department_code' => (string) ($row['department_code'] ?? ''),
                'min_merit_score' => (float) ($row['min_merit_score'] ?? 0),
                'college_status' => (string) ($row['college_status'] ?? ''),
                'stream' => (string) ($row['stream'] ?? ''),
                'college_name' => (string) ($row['college_name'] ?? ''),
            ];
        }
        return $choices;
    }

    private function rankStudents(array $students, array $choicesByStudent, string $tieBreaker): array
    {
        usort($students, static function (array $left, array $right): int {
            $meritOrder = (float) $right['final_merit'] <=> (float) $left['final_merit'];
            return $meritOrder !== 0 ? $meritOrder : ((int) $left['id'] <=> (int) $right['id']);
        });

        $ranked = [];
        $index = 0;
        while ($index < count($students)) {
            $score = (float) $students[$index]['final_merit'];
            $group = [];
            while ($index < count($students) && (float) $students[$index]['final_merit'] === $score) {
                $group[] = $students[$index++];
            }

            if ($tieBreaker === 'random') {
                shuffle($group);
            } else {
                usort($group, static function (array $left, array $right) use ($tieBreaker): int {
                    if ($tieBreaker === 'highest_cgpa') {
                        $gpaOrder = (float) $right['qualifying_gpa'] <=> (float) $left['qualifying_gpa'];
                        if ($gpaOrder !== 0)
                            return $gpaOrder;
                    } elseif ($tieBreaker === 'earliest_submission') {
                        $leftTime = (string) ($left['first_submission'] ?? '9999-12-31 23:59:59');
                        $rightTime = (string) ($right['first_submission'] ?? '9999-12-31 23:59:59');
                        $timeOrder = strcmp($leftTime, $rightTime);
                        if ($timeOrder !== 0)
                            return $timeOrder;
                    }
                    return (int) $left['id'] <=> (int) $right['id'];
                });
            }

            foreach ($group as $student) {
                $studentId = (int) $student['id'];
                $student['choices'] = $choicesByStudent[$studentId] ?? [];
                $ranked[] = $student;
            }
        }
        return $ranked;
    }

    private function getDepartmentCapacities(): array
    {
        $sql = <<<'SQL'
SELECT d.id, d.status AS department_status, d.capacity, d.registrar_capacity_limit,
       d.min_merit_score,
       COALESCE(NULLIF(d.department_name, ''), d.name) AS department_name,
       COALESCE(NULLIF(d.department_code, ''), d.code) AS department_code,
       c.status AS college_status, c.stream, c.college_name,
       LEAST(d.capacity, COALESCE(d.registrar_capacity_limit, d.capacity)) AS effective_capacity,
       COALESCE(assigned.assigned_count, 0) AS assigned_count
FROM departments d
INNER JOIN colleges c ON c.college_id = d.college_id
LEFT JOIN (
    SELECT department_id, COUNT(*) AS assigned_count
    FROM placements WHERE status = 'assigned' GROUP BY department_id
) assigned ON assigned.department_id = d.id
SQL;
        $params = [];
        if ($this->stream !== null) {
            $sql .= ' WHERE c.stream = :stream AND d.status = "active" AND c.status = "active"';
            $params[':stream'] = $this->stream;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $departments = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int) $row['id'];
            $effectiveCapacity = (int) $row['effective_capacity'];
            $departments[$id] = [
                'department_status' => (string) $row['department_status'],
                'college_status' => (string) $row['college_status'],
                'stream' => (string) ($row['stream'] ?? ''),
                'department_name' => (string) $row['department_name'],
                'department_code' => (string) ($row['department_code'] ?? ''),
                'college_name' => (string) $row['college_name'],
                'min_merit_score' => (float) $row['min_merit_score'],
                'capacity' => $effectiveCapacity,
                'assigned' => (int) $row['assigned_count'],
                'available' => max(0, $effectiveCapacity - (int) $row['assigned_count']),
            ];
        }
        return $departments;
    }

    private function createInputSignature(array $rankedStudents, array $departments): string
    {
        usort($rankedStudents, static fn(array $left, array $right): int => (int) $left['id'] <=> (int) $right['id']);
        $signatureData = [
            'academic_year_id' => $this->academicYearId,
            'rule_id' => (int) $this->placementRule['id'],
            'stream' => $this->stream,
            'rule' => [
                'min_cgpa' => (float) $this->placementRule['min_cgpa'],
                'max_choices' => (int) $this->placementRule['max_choices'],
                'tie_breaker' => (string) $this->placementRule['tie_breaker'],
                'female_affirmative_action_score' => (float) ($this->placementRule['female_affirmative_action_score'] ?? 0),
                'disability_affirmative_action_score' => (float) ($this->placementRule['disability_affirmative_action_score'] ?? 0),
                'minority_affirmative_action_score' => (float) ($this->placementRule['minority_affirmative_action_score'] ?? 0),
            ],
            'students' => array_map(static function (array $student): array {
                return [
                    'id' => (int) $student['id'],
                    'base_merit' => (float) $student['base_merit'],
                    'female_points' => (float) $student['female_points'],
                    'disability_points' => (float) $student['disability_points'],
                    'minority_points' => (float) $student['minority_points'],
                    'final_merit' => (float) $student['final_merit'],
                    'gender' => (string) ($student['gender'] ?? ''),
                    'gpa' => (float) $student['qualifying_gpa'],
                    'first_submission' => $student['first_submission'],
                    'choices' => array_map(static fn(array $choice): array => [
                        $choice['department_id'],
                        $choice['choice_order'],
                        $choice['stream'],
                        $choice['department_status'],
                        $choice['college_status'],
                        $choice['min_merit_score'],
                    ], $student['choices']),
                ];
            }, $rankedStudents),
            'departments' => array_map(static fn(array $department, int $id): array => [
                $id,
                $department['capacity'],
                $department['min_merit_score'],
                $department['department_status'],
                $department['college_status'],
                $department['stream'],
            ], $departments, array_keys($departments)),
        ];
        return hash('sha256', json_encode($signatureData, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function rejectDuplicateRun(string $inputSignature): void
    {
        $streamFilter = $this->stream === null ? '' : ' AND rr.academic_stream = :academic_stream';
        $stmt = $this->pdo->prepare(
            "SELECT r.id
                         FROM placement_run_results rr
                         INNER JOIN placement_runs r ON r.id = rr.placement_run_id
                         WHERE rr.academic_year_id = :academic_year_id
                             AND rr.placement_rule_id = :placement_rule_id
                             AND rr.input_signature = :input_signature
                             {$streamFilter}
                             AND r.status = 'completed'
                         LIMIT 1"
        );
        $params = [
            ':academic_year_id' => $this->academicYearId,
            ':placement_rule_id' => (int) $this->placementRule['id'],
            ':input_signature' => $inputSignature,
        ];
        if ($this->stream !== null) {
            $params[':academic_stream'] = $this->stream;
        }
        $stmt->execute($params);
        if ($stmt->fetchColumn()) {
            throw new RuntimeException('The current eligible students, preferences, capacities, and rule were already allocated in a completed run. No duplicate run was created.');
        }
    }

    private function allocateStudents(array $rankedStudents, array &$departments, int $maxChoices): array
    {
        $outcomes = [];
        foreach ($rankedStudents as $student) {
            $choices = array_slice($student['choices'], 0, $maxChoices);
            $reason = '';

            if (!$choices) {
                $reason = 'No submitted department preferences were found.';
            } else {
                foreach ($choices as $index => $choice) {
                    if ($this->stream === null && (int) $choice['choice_order'] !== $index + 1) {
                        $reason = 'Submitted preference ranks are not sequential from 1.';
                        break;
                    }
                    if (!in_array($choice['stream'], ['Natural Science', 'Social Science'], true)) {
                        $reason = 'A submitted department does not have a valid academic stream.';
                        break;
                    }
                }
            }

            $assigned = null;
            if ($reason === '') {
                $skippedReasons = [];
                foreach ($choices as $choice) {
                    $departmentId = (int) $choice['department_id'];
                    $department = $departments[$departmentId] ?? null;
                    if (!$department || $department['department_status'] !== 'active' || $department['college_status'] !== 'active') {
                        $skippedReasons[] = 'Preference ' . (int) $choice['choice_order'] . ' is no longer active';
                        continue;
                    }
                    if ((float) $student['final_merit'] < (float) $department['min_merit_score']) {
                        $skippedReasons[] = 'Preference ' . (int) $choice['choice_order'] . ' is below the department merit cutoff';
                        continue;
                    }
                    if ($department['stream'] !== $choice['stream']) {
                        $skippedReasons[] = 'Preference ' . (int) $choice['choice_order'] . ' belongs to a different stream';
                        continue;
                    }
                    if ($department['available'] <= 0) {
                        $skippedReasons[] = 'Preference ' . (int) $choice['choice_order'] . ' has no remaining capacity';
                        continue;
                    }

                    $assigned = [
                        'department_id' => $departmentId,
                        'department_name' => $department['department_name'],
                        'department_code' => $department['department_code'],
                        'college_name' => $department['college_name'],
                        'preference_rank' => (int) $choice['choice_order'],
                    ];
                    $departments[$departmentId]['available']--;
                    break;
                }
                if ($assigned === null) {
                    $reason = $skippedReasons
                        ? implode('; ', $skippedReasons) . '.'
                        : 'No submitted preference met the placement eligibility and capacity rules.';
                }
            }

            $outcomes[] = [
                'student_id' => (int) $student['id'],
                'student_number' => (string) ($student['student_id'] ?? ''),
                'student_name' => (string) ($student['student_name'] ?? ''),
                'gender' => (string) ($student['gender'] ?? ''),
                'disability' => (string) ($student['disability'] ?? 'no'),
                'minority' => (string) ($student['minority'] ?? 'no'),
                'academic_stream' => $this->stream ?? 'All Active Departments',
                'base_merit' => round((float) $student['base_merit'], 2),
                'female_points' => round((float) $student['female_points'], 2),
                'disability_points' => round((float) $student['disability_points'], 2),
                'minority_points' => round((float) $student['minority_points'], 2),
                'total_affirmative_action' => round((float) $student['total_affirmative_action'], 2),
                'final_merit' => round((float) $student['final_merit'], 2),
                'department_id' => $assigned['department_id'] ?? null,
                'department_name' => $assigned['department_name'] ?? null,
                'department_code' => $assigned['department_code'] ?? null,
                'college_name' => $assigned['college_name'] ?? null,
                'preference_rank' => $assigned['preference_rank'] ?? null,
                'allocation_status' => $assigned === null ? 'unassigned' : 'assigned',
                'unassigned_reason' => $assigned === null ? $reason : null,
                'assigned_at' => $assigned === null ? null : date('Y-m-d H:i:s'),
            ];
        }
        return $outcomes;
    }

    private function saveOutcomes(array $outcomes, array $cutoffs, string $inputSignature): int
    {
        $notificationsSent = 0;
        $placementStmt = $this->pdo->prepare(
            'INSERT INTO placements
                (student_id, department_id, placement_run_id, preference_rank, status, workflow_status,
                 academic_year_id, placement_rule_id, assigned_at, created_at)
             VALUES
                (:student_id, :department_id, :placement_run_id, :preference_rank, "assigned", "published",
                 :academic_year_id, :placement_rule_id, :assigned_at, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE
                department_id = VALUES(department_id), placement_run_id = VALUES(placement_run_id),
                preference_rank = VALUES(preference_rank), status = "assigned", workflow_status = "published",
                academic_year_id = VALUES(academic_year_id), placement_rule_id = VALUES(placement_rule_id),
                assigned_at = VALUES(assigned_at)'
        );
        $studentStmt = $this->pdo->prepare(
            'UPDATE students
             SET college_id = (SELECT college_id FROM departments WHERE id = :department_id),
                 college = :college_name, department_id = :department_id_value,
                 department = :department_name, placement_status = "placed"
             WHERE user_id = :student_id'
        );
        $auditStmt = $this->pdo->prepare(
            'INSERT INTO placement_run_results
                (placement_run_id, student_id, student_number, academic_year_id, placement_rule_id, academic_stream,
                 department_id, department_name, college_name, preference_rank, merit_score,
                 gender, disability, minority, female_points, disability_points, minority_points, total_affirmative_action, final_merit,
                 cutoff_merit_score, allocation_status, unassigned_reason, input_signature, allocated_at)
             VALUES
                (:placement_run_id, :student_id, :student_number, :academic_year_id, :placement_rule_id, :academic_stream,
                 :department_id, :department_name, :college_name, :preference_rank, :base_merit,
                 :gender, :disability, :minority, :female_points, :disability_points, :minority_points, :total_affirmative_action, :final_merit,
                 :cutoff_merit_score, :allocation_status, :unassigned_reason, :input_signature, CURRENT_TIMESTAMP)'
        );
        $existingNotificationStmt = $this->pdo->prepare(
            'SELECT id FROM notifications WHERE user_id = :student_id AND title = :title LIMIT 1'
        );
        $notificationStmt = $this->pdo->prepare(
            'INSERT INTO notifications (user_id, title, message, status, is_read, created_at)
             VALUES (:student_id, :title, :message, "unread", 0, CURRENT_TIMESTAMP)'
        );

        foreach ($outcomes as $outcome) {
            if ($outcome['allocation_status'] === 'assigned') {
                $placementStmt->execute([
                    ':student_id' => $outcome['student_id'],
                    ':department_id' => $outcome['department_id'],
                    ':placement_run_id' => $this->placementRunId,
                    ':preference_rank' => $outcome['preference_rank'],
                    ':academic_year_id' => $this->academicYearId,
                    ':placement_rule_id' => (int) $this->placementRule['id'],
                    ':assigned_at' => $outcome['assigned_at'],
                ]);
                $studentStmt->execute([
                    ':department_id' => $outcome['department_id'],
                    ':department_id_value' => $outcome['department_id'],
                    ':college_name' => $outcome['college_name'],
                    ':department_name' => $outcome['department_name'],
                    ':student_id' => $outcome['student_id'],
                ]);
                $notificationTitle = 'Placement Result Available';
                $existingNotificationStmt->execute([
                    ':student_id' => $outcome['student_id'],
                    ':title' => $notificationTitle,
                ]);
                if (!$existingNotificationStmt->fetchColumn()) {
                    $notificationStmt->execute([
                        ':student_id' => $outcome['student_id'],
                        ':title' => 'Placement Result Available',
                        ':message' => sprintf(
                            'You have been assigned to %s at %s at preference rank %d.',
                            $outcome['department_name'],
                            $outcome['college_name'],
                            $outcome['preference_rank']
                        ),
                    ]);
                    $notificationsSent++;
                }
            }

            $departmentId = $outcome['department_id'];
            $auditStmt->execute([
                ':placement_run_id' => $this->placementRunId,
                ':student_id' => $outcome['student_id'],
                ':student_number' => $outcome['student_number'],
                ':academic_year_id' => $this->academicYearId,
                ':placement_rule_id' => (int) $this->placementRule['id'],
                ':academic_stream' => $outcome['academic_stream'],
                ':department_id' => $departmentId,
                ':department_name' => $outcome['department_name'],
                ':college_name' => $outcome['college_name'],
                ':preference_rank' => $outcome['preference_rank'],
                ':base_merit' => $outcome['base_merit'],
                ':gender' => in_array(strtolower((string) ($outcome['gender'] ?? '')), ['male', 'female'], true) ? strtolower((string) $outcome['gender']) : 'other',
                ':disability' => in_array(strtolower(trim((string) ($outcome['disability'] ?? ''))), ['yes', 'y', 'true', '1', 'disabled', 'with_disability'], true) ? 'yes' : 'no',
                ':minority' => in_array(strtolower(trim((string) ($outcome['minority'] ?? ''))), ['yes', 'y', 'true', '1', 'minority', 'minority_group'], true) ? 'yes' : 'no',
                ':female_points' => $outcome['female_points'],
                ':disability_points' => $outcome['disability_points'],
                ':minority_points' => $outcome['minority_points'],
                ':total_affirmative_action' => $outcome['total_affirmative_action'],
                ':final_merit' => $outcome['final_merit'],
                ':cutoff_merit_score' => $departmentId === null ? null : ($cutoffs[$departmentId] ?? null),
                ':allocation_status' => $outcome['allocation_status'],
                ':unassigned_reason' => $outcome['unassigned_reason'],
                ':input_signature' => $inputSignature,
            ]);
        }
        return $notificationsSent;
    }

    private function log(string $message): void
    {
        $this->placementRunLog[] = '[' . date('Y-m-d H:i:s') . '] ' . $message;
        error_log('Placement Algorithm: ' . $message);
    }
}
