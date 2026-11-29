<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/db.php';

ensureRole('student');
$user = getCurrentUser();

if (empty($user['id'])) {
    header('Location: ../login.html');
    exit;
}

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = '';
$errors = [];
$student = [
    'user_id' => (int) ($user['id'] ?? 0),
    'student_record_id' => null,
    'student_id' => '',
    'full_name' => (string) ($user['full_name'] ?? ''),
    'username' => (string) ($user['username'] ?? ''),
    'email' => (string) ($user['email'] ?? ''),
    'gender' => '',
    'college' => '',
    'department' => '',
    'academic_year' => '',
    'program' => '',
    'phone' => '',
    'academic_status' => '',
    'eligibility_status' => 'pending',
    'placement_status' => 'pending',
    'profile_completed' => 0,
    'profile_photo' => null,
    'status' => 'active',
];

try {
    $pdo = getPDO();

    $stmt = $pdo->prepare(
        'SELECT
            u.id AS user_id,
            u.full_name AS user_full_name,
            u.username AS username,
            u.email AS user_email,
            u.status AS account_status,
            s.user_id AS student_record_id,
            s.student_id AS student_id,
            s.email AS student_email,
            s.gender AS gender,
            s.college AS college,
            s.department AS department,
            s.college_id AS college_id,
            s.department_id AS department_id,
            s.academic_year AS academic_year,
            s.program AS program,
            s.academic_status AS academic_status,
            s.phone AS phone,
            s.eligibility_status AS eligibility_status,
            s.placement_status AS placement_status,
            s.profile_completed AS profile_completed,
            s.profile_photo AS profile_photo
         FROM users u
         LEFT JOIN students s ON s.user_id = u.id
         WHERE u.id = :uid
         LIMIT 1'
    );
    $stmt->execute([':uid' => $user['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new RuntimeException('Authenticated user could not be loaded from the database.');
    }

    // If no student record exists, create one
    if (empty($row['student_record_id'])) {
        try {
            $createStmt = $pdo->prepare(
                'INSERT INTO students (user_id, student_id, email, gender, eligibility_status, placement_status, profile_completed, created_at, updated_at)
         VALUES (:user_id, :student_id, :email, :gender, :eligibility_status, :placement_status, 0, NOW(), NOW())'
            );
            $createStmt->execute([
                ':user_id' => $user['id'],
                ':student_id' => 'STU_' . str_pad((string) $user['id'], 5, '0', STR_PAD_LEFT),
                ':email' => $row['user_email'],
                ':gender' => 'other',
                ':eligibility_status' => 'pending',
                ':placement_status' => 'pending'
            ]);
            $row['student_record_id'] = $user['id'];
            $row['placement_status'] = 'pending';
        } catch (Throwable $e) {
            error_log('Failed to create student record: ' . $e->getMessage());
        }
    }

    $student['full_name'] = trim((string) ($row['user_full_name'] ?? $student['full_name']));
    $student['username'] = trim((string) ($row['username'] ?: $student['username']));
    $student['email'] = trim((string) ($row['user_email'] ?: $student['email']));
    $student['status'] = strtolower(trim((string) ($row['account_status'] ?? $student['status'])));
    $student['student_record_id'] = !empty($row['student_record_id']) ? (int) $row['student_record_id'] : null;
    $student['student_id'] = trim((string) ($row['student_id'] ?? ''));
    $student['gender'] = trim((string) ($row['gender'] ?? ''));
    $student['college'] = trim((string) ($row['college'] ?? ''));
    $student['department'] = trim((string) ($row['department'] ?? ''));
    $student['academic_year'] = trim((string) ($row['academic_year'] ?? ''));
    $student['program'] = trim((string) ($row['program'] ?? ''));
    $student['phone'] = trim((string) ($row['phone'] ?? ''));
    $student['academic_status'] = trim((string) ($row['academic_status'] ?? ''));
    $student['eligibility_status'] = strtolower(trim((string) ($row['eligibility_status'] ?? 'pending')));
    $student['placement_status'] = strtolower(trim((string) ($row['placement_status'] ?? 'pending')));
    $student['profile_completed'] = (int) ($row['profile_completed'] ?? 0);
    $student['profile_photo'] = trim((string) ($row['profile_photo'] ?? '')) ?: null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken()) {
            throw new RuntimeException('Invalid request token. Please refresh the page and try again.');
        }

        $phone = trim((string) ($_POST['phone'] ?? ''));
        if (mb_strlen($phone) > 50) {
            throw new InvalidArgumentException('Phone number must be 50 characters or fewer.');
        }

        if (!$student['student_record_id']) {
            throw new RuntimeException('Student profile record could not be found.');
        }

        if (!empty($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $photo = $_FILES['profile_photo'];
            if ($photo['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Photo upload failed. Please try again.');
            }
            if ((int) $photo['size'] > 2 * 1024 * 1024) {
                throw new InvalidArgumentException('Profile photo must be 2 MB or smaller.');
            }
            $imageInfo = @getimagesize((string) $photo['tmp_name']);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $photo['tmp_name']);
            $extension = strtolower(pathinfo((string) ($photo['name'] ?? ''), PATHINFO_EXTENSION));
            $allowedTypes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
            if ($imageInfo === false || !isset($allowedTypes[$mime]) || !in_array($extension, $allowedExtensions, true)) {
                throw new InvalidArgumentException('Only JPG, JPEG, PNG, and WEBP images are allowed.');
            }
            $uploadDirectory = __DIR__ . '/../uploads/profile_photos';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true)) {
                throw new RuntimeException('Unable to prepare the profile photo directory.');
            }
            $filename = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mime];
            $destination = $uploadDirectory . DIRECTORY_SEPARATOR . $filename;
            if (!is_uploaded_file((string) $photo['tmp_name']) || !move_uploaded_file((string) $photo['tmp_name'], $destination)) {
                throw new RuntimeException('Unable to save the profile photo.');
            }
            $newPhotoPath = 'uploads/profile_photos/' . $filename;
            try {
                $updatePhotoStmt = $pdo->prepare('UPDATE students SET profile_photo = :photo WHERE user_id = :uid');
                $updatePhotoStmt->execute([':photo' => $newPhotoPath, ':uid' => (int) $user['id']]);
                if ($student['profile_photo'] && is_file(__DIR__ . '/../' . ltrim((string) $student['profile_photo'], '/\\'))) {
                    @unlink(__DIR__ . '/../' . ltrim((string) $student['profile_photo'], '/\\'));
                }
                $student['profile_photo'] = $newPhotoPath;
                $message = 'Profile photo updated successfully.';
            } catch (Throwable $photoSaveError) {
                @unlink($destination);
                throw $photoSaveError;
            }
        } else {
            $updateStmt = $pdo->prepare('UPDATE students SET phone = :phone WHERE user_id = :uid');
            $updateStmt->execute([':phone' => $phone !== '' ? $phone : null, ':uid' => (int) $user['id']]);
            $student['phone'] = $phone;
            $message = 'Phone number updated successfully.';
        }
    }

} catch (Throwable $e) {
    error_log('Profile load error: ' . $e->getMessage());
    $errors[] = 'Unable to load your profile information. Please contact the administrator.';
}

// Determine profile status label
$profileStatusLabel = 'PENDING';
if ($student['status'] === 'inactive') {
    $profileStatusLabel = 'INACTIVE';
} elseif ($student['status'] === 'suspended') {
    $profileStatusLabel = 'SUSPENDED';
} elseif ($student['eligibility_status'] === 'not_eligible') {
    $profileStatusLabel = 'NOT ELIGIBLE';
} elseif ($student['eligibility_status'] === 'eligible') {
    $profileStatusLabel = 'ELIGIBLE';
} elseif ($student['profile_completed'] > 0) {
    $profileStatusLabel = 'COMPLETE';
}

// Determine placement status label and styling
$placementStatusLabel = 'PENDING';
$placementStatusClass = 'badge-warning';
$collegeDisplay = 'Not Assigned Yet';
$departmentDisplay = 'Not Assigned Yet';

if ($student['placement_status'] === 'placed' && !empty($student['college'])) {
    $placementStatusLabel = 'PLACED';
    $placementStatusClass = 'badge-success';
    $collegeDisplay = e($student['college']);
    $departmentDisplay = e($student['department'] ?: 'Not Available');
} elseif ($student['placement_status'] === 'eligible') {
    $placementStatusLabel = 'ELIGIBLE - Awaiting Placement';
    $placementStatusClass = 'badge-info';
    $collegeDisplay = 'Not Assigned Yet';
    $departmentDisplay = 'Not Assigned Yet';
} elseif ($student['placement_status'] === 'submitted') {
    $placementStatusLabel = 'PREFERENCES SUBMITTED';
    $placementStatusClass = 'badge-info';
    $collegeDisplay = 'Not Assigned Yet';
    $departmentDisplay = 'Not Assigned Yet';
} elseif ($student['placement_status'] === 'processing') {
    $placementStatusLabel = 'PLACEMENT PROCESSING';
    $placementStatusClass = 'badge-info';
    $collegeDisplay = 'Not Assigned Yet';
    $departmentDisplay = 'Not Assigned Yet';
} elseif ($student['placement_status'] === 'appealed') {
    $placementStatusLabel = 'APPEAL PENDING';
    $placementStatusClass = 'badge-warning';
    $collegeDisplay = !empty($student['college']) ? e($student['college']) : 'Not Assigned Yet';
    $departmentDisplay = !empty($student['department']) ? e($student['department']) : 'Not Assigned Yet';
} elseif ($student['placement_status'] === 'rejected') {
    $placementStatusLabel = 'PLACEMENT REJECTED';
    $placementStatusClass = 'badge-danger';
    $collegeDisplay = 'Not Assigned Yet';
    $departmentDisplay = 'Not Assigned Yet';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Student Profile - MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        .badge {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .badge-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .badge-warning {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffeaa7;
        }

        .badge-info {
            background: #d1ecf1;
            color: #0c5460;
            border: 1px solid #bee5eb;
        }

        .badge-danger {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .placement-section {
            background: #f8f9fa;
            padding: 16px;
            border-radius: 6px;
            margin-top: 16px;
            border-left: 4px solid #17a2b8;
        }

        .placement-section h3 {
            margin: 0 0 12px 0;
            color: #333;
            font-size: 14px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .placement-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            margin-top: 12px;
        }

        .placement-item {
            background: white;
            padding: 12px;
            border-radius: 4px;
            border: 1px solid #ddd;
        }

        .placement-item label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #666;
            text-transform: uppercase;
            margin-bottom: 4px;
        }

        .placement-item .value {
            font-size: 16px;
            color: #333;
            font-weight: 500;
        }

        .placement-item .not-assigned {
            color: #999;
            font-style: italic;
        }

        @media (max-width: 768px) {
            .placement-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body class="student-profile-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Profile</p>
                    <h1 class="page-title">Student Profile</h1>
                </div>
            </header>

            <?php if ($message): ?>
                <div class="alert"><?php echo e($message); ?></div>
            <?php endif; ?>
            <?php if ($errors): ?>
                <?php foreach ($errors as $error): ?>
                    <div class="alert"><?php echo e($error); ?></div>
                <?php endforeach; ?>
            <?php endif; ?>

            <section class="card table-card">
                <div class="profile-photo-panel">
                    <div class="profile-details-panel">
                        <table>
                            <tr>
                                <th>Student ID</th>
                                <td><?php echo e($student['student_id'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Full Name</th>
                                <td><?php echo e($student['full_name'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Username</th>
                                <td><?php echo e($student['username'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Gender</th>
                                <td><?php echo e($student['gender'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Program</th>
                                <td><?php echo e($student['program'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Academic Status</th>
                                <td><?php echo e($student['academic_status'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Academic Year</th>
                                <td><?php echo e($student['academic_year'] ?: 'Not available'); ?></td>
                            </tr>
                            <tr>
                                <th>Phone</th>
                                <td>
                                    <form method="post"
                                        style="display:flex; gap:0.75rem; align-items:center; flex-wrap:wrap;">
                                        <?php echo csrfField(); ?>
                                        <input name="phone" type="tel" maxlength="50"
                                            value="<?php echo e($student['phone']); ?>" placeholder="Enter phone number"
                                            aria-label="Phone number">
                                        <button class="button primary" type="submit">Save Phone</button>
                                    </form>
                                </td>
                            </tr>
                            <tr>
                                <th>Eligibility Status</th>
                                <td><span
                                        class="badge badge-info"><?php echo e(strtoupper((string) ($student['eligibility_status'] ?: 'N/A'))); ?></span>
                                </td>
                            </tr>
                            <tr>
                                <th>Account Status</th>
                                <td><?php echo e(strtoupper((string) ($student['status'] ?: 'N/A'))); ?></td>
                            </tr>
                            <tr>
                                <th>Profile Status</th>
                                <td><?php echo e($profileStatusLabel); ?></td>
                            </tr>
                        </table>
                    </div>
                    <?php if ($student['profile_photo']): ?>
                        <img class="profile-photo"
                            src="../<?= e($student['profile_photo']) ?>?v=<?= @filemtime(__DIR__ . '/../' . $student['profile_photo']) ?: time() ?>"
                            alt="Current profile photo">
                    <?php else: ?>
                        <div class="profile-photo profile-photo-placeholder" aria-label="No profile photo"><i
                                class="fa-solid fa-user" aria-hidden="true"></i></div>
                    <?php endif; ?>
                    <form method="post" enctype="multipart/form-data" class="profile-photo-form" id="profilePhotoForm">
                        <?php echo csrfField(); ?>
                        <label for="profilePhoto">Change Profile Photo</label>
                        <input id="profilePhoto" name="profile_photo" type="file"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required>
                        <small id="profilePhotoHint">JPG, JPEG, PNG, or WEBP. Maximum size: 2 MB.</small>
                        <button class="button primary" type="submit"><i class="fa-solid fa-camera"
                                aria-hidden="true"></i> Upload
                            Photo</button>
                    </form>
                </div>
            </section>

            <!-- PLACEMENT STATUS SECTION -->
            <section class="card placement-section">
                <h3>
                    <i class="fa-solid fa-graduation-cap"></i>
                    Department & College Assignment
                    <span class="badge <?php echo $placementStatusClass; ?>"
                        style="margin-left: auto;"><?php echo $placementStatusLabel; ?></span>
                </h3>

                <div class="placement-grid">
                    <div class="placement-item">
                        <label><i class="fa-solid fa-building"></i> College</label>
                        <div class="value <?php echo $collegeDisplay === 'Not Assigned Yet' ? 'not-assigned' : ''; ?>">
                            <?php echo $collegeDisplay; ?>
                        </div>
                    </div>
                    <div class="placement-item">
                        <label><i class="fa-solid fa-book"></i> Department</label>
                        <div
                            class="value <?php echo $departmentDisplay === 'Not Assigned Yet' ? 'not-assigned' : ''; ?>">
                            <?php echo $departmentDisplay; ?>
                        </div>
                    </div>
                </div>

                <?php if ($student['placement_status'] === 'pending' || $student['placement_status'] === 'eligible'): ?>
                    <div
                        style="background: #e3f2fd; border-left: 4px solid #2196F3; padding: 12px; margin-top: 12px; border-radius: 4px;">
                        <p style="margin: 0; color: #1565c0; font-size: 13px;">
                            <i class="fa-solid fa-info-circle"></i>
                            <strong>Next Step:</strong> Your college and department will be assigned after you submit your
                            preferences and the placement process is completed.
                        </p>
                    </div>
                <?php elseif ($student['placement_status'] === 'placed'): ?>
                    <div
                        style="background: #d4edda; border-left: 4px solid #28a745; padding: 12px; margin-top: 12px; border-radius: 4px;">
                        <p style="margin: 0; color: #155724; font-size: 13px;">
                            <i class="fa-solid fa-check-circle"></i>
                            <strong>Placement Complete:</strong> Your college and department have been assigned. You cannot
                            modify these assignments.
                        </p>
                    </div>
                <?php elseif ($student['placement_status'] === 'submitted'): ?>
                    <div
                        style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin-top: 12px; border-radius: 4px;">
                        <p style="margin: 0; color: #856404; font-size: 13px;">
                            <i class="fa-solid fa-hourglass"></i>
                            <strong>Preferences Submitted:</strong> Your preferences have been received. Awaiting placement
                            processing.
                        </p>
                    </div>
                <?php elseif ($student['placement_status'] === 'processing'): ?>
                    <div
                        style="background: #d1ecf1; border-left: 4px solid #17a2b8; padding: 12px; margin-top: 12px; border-radius: 4px;">
                        <p style="margin: 0; color: #0c5460; font-size: 13px;">
                            <i class="fa-solid fa-spinner"></i>
                            <strong>Processing:</strong> Your preferences are being processed. Please check back soon.
                        </p>
                    </div>
                <?php elseif ($student['placement_status'] === 'appealed'): ?>
                    <div
                        style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin-top: 12px; border-radius: 4px;">
                        <p style="margin: 0; color: #856404; font-size: 13px;">
                            <i class="fa-solid fa-flag"></i>
                            <strong>Appeal Pending:</strong> Your appeal is being reviewed by the placement office.
                        </p>
                    </div>
                <?php elseif ($student['placement_status'] === 'rejected'): ?>
                    <div
                        style="background: #f8d7da; border-left: 4px solid #dc3545; padding: 12px; margin-top: 12px; border-radius: 4px;">
                        <p style="margin: 0; color: #721c24; font-size: 13px;">
                            <i class="fa-solid fa-times-circle"></i>
                            <strong>Placement Not Approved:</strong> Please contact the placement office for more
                            information.
                        </p>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <?php include __DIR__ . '/_footer.php'; ?>
</body>

<script>
    (() => {
        const form = document.getElementById('profilePhotoForm');
        const input = document.getElementById('profilePhoto');
        const hint = document.getElementById('profilePhotoHint');
        if (!form || !input || !hint) return;
        form.addEventListener('submit', (event) => {
            const file = input.files[0];
            const extensionOk = file && /\.(jpe?g|png|webp)$/i.test(file.name);
            if (!file || !extensionOk) {
                event.preventDefault();
                hint.textContent = 'Please choose a JPG, JPEG, PNG, or WEBP image.';
                hint.classList.add('photo-upload-error');
            } else if (file.size > 2 * 1024 * 1024) {
                event.preventDefault();
                hint.textContent = 'The profile photo must be 2 MB or smaller.';
                hint.classList.add('photo-upload-error');
            }
        });
    })();
</script>

</html>