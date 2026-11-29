<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';

function affirmativeScoresRedirect(): void
{
    header('Location: run_placement.php');
    exit;
}

ensureRole('registrar_officer');
ensureSessionStarted();
$user = getCurrentUser();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    affirmativeScoresRedirect();
}

$pdo = null;
try {
    if (!verifyCsrfToken()) {
        throw new InvalidArgumentException('Invalid request token. Refresh the placement page and try again.');
    }

    $fields = [
        'female' => 'female_points',
        'disability' => 'disability_points',
        'minority' => 'minority_points',
    ];
    $scores = [];
    foreach ($fields as $category => $field) {
        $rawValue = str_replace(',', '.', trim((string) ($_POST[$field] ?? '')));
        if ($rawValue === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $rawValue)) {
            throw new InvalidArgumentException(ucfirst($category) . ' points must be a non-negative number with up to two decimal places.');
        }
        $points = (float) $rawValue;
        if (!is_finite($points) || $points > 100) {
            throw new InvalidArgumentException(ucfirst($category) . ' points must be between 0 and 100.');
        }
        $scores[$category] = number_format($points, 2, '.', '');
    }

    $pdo = getPDO();
    $pdo->beginTransaction();
    $oldScores = getAffirmativeActionScores($pdo);
    $saveScore = $pdo->prepare(
        'INSERT INTO affirmative_scores (category, points, updated_by)
         VALUES (:category, :points, :updated_by)
         ON DUPLICATE KEY UPDATE
           points = VALUES(points),
           updated_by = VALUES(updated_by),
           updated_at = CURRENT_TIMESTAMP'
    );
    foreach ($scores as $category => $points) {
        $saveScore->execute([
            ':category' => $category,
            ':points' => $points,
            ':updated_by' => (int) $user['id'],
        ]);
        auditLog(
            $pdo,
            'AFFIRMATIVE_ACTION_SCORE_UPDATED',
            'affirmative_scores',
            null,
            ucfirst($category) . ' bonus points changed from '
            . number_format((float) ($oldScores[$category] ?? 0), 2)
            . ' to ' . $points . '.'
        );
    }
    $pdo->commit();

    // Confirm the committed values are what the page will load next.
    getAffirmativeActionScores($pdo);

    $_SESSION['affirmative_scores_flash'] = [
        'type' => 'success',
        'message' => 'Affirmative action scores saved successfully.',
    ];
} catch (InvalidArgumentException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['affirmative_scores_flash'] = [
        'type' => 'error',
        'message' => $exception->getMessage(),
    ];
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Affirmative action score save failed: ' . $exception->getMessage());
    $_SESSION['affirmative_scores_flash'] = [
        'type' => 'error',
        'message' => 'Scores could not be saved. No values were changed.',
    ];
}

affirmativeScoresRedirect();
