<?php
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/**
 * Calculate the merit score for a student array.
 * Expected keys: student_type, sgpa, cgpa, esslce_score, remedial_score, coc_score
 * Returns rounded float between 0 and 100.
 * Throws InvalidArgumentException on invalid input.
 */
function calculateMeritScore(array $student): float
{
    // Determine student type
    $type = (string) ($student['student_type'] ?? 'full_first_year');

    // Choose gpa field based on type
    if ($type === 'first_semester') {
        $gpa = $student['sgpa'] ?? null;
    } else {
        $gpa = $student['cgpa'] ?? null;
    }

    if ($gpa === null || !is_numeric($gpa)) {
        throw new InvalidArgumentException('Missing or invalid GPA for merit calculation.');
    }

    $gpa = (float) $gpa;
    if ($gpa < 0 || $gpa > 4.0 || !is_finite($gpa)) {
        throw new InvalidArgumentException('GPA out of range.');
    }

    // Entrance score: prefer remedial if provided, otherwise esslce
    $entrance = null;
    if (isset($student['remedial_score']) && $student['remedial_score'] !== null && $student['remedial_score'] !== '') {
        $entrance = (float) $student['remedial_score'];
    } elseif (isset($student['esslce_score']) && $student['esslce_score'] !== null && $student['esslce_score'] !== '') {
        $entrance = (float) $student['esslce_score'];
    }

    if ($entrance === null || !is_finite($entrance) || $entrance < 0 || $entrance > 100) {
        throw new InvalidArgumentException('Missing or invalid entrance score (ESSLCE/Remedial).');
    }

    $coc = isset($student['coc_score']) ? (float) $student['coc_score'] : null;
    if ($coc === null || !is_finite($coc) || $coc < 0 || $coc > 30) {
        throw new InvalidArgumentException('Missing or invalid CoC score.');
    }

    // Formula: (GPA * 12.5) + (entrance * 0.20) + coc
    $gpaContribution = $gpa * 12.5; // maps 0-4 to 0-50
    $entranceContribution = $entrance * 0.20; // 0-20
    $cocContribution = $coc; // 0-30

    $merit = $gpaContribution + $entranceContribution + $cocContribution;
    if (!is_finite($merit)) {
        throw new RuntimeException('Unable to compute merit score.');
    }

    // Clamp to 0-100 and round to 2 decimals
    $merit = max(0.0, min(100.0, $merit));
    return round($merit, 2);
}
