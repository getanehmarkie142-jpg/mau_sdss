<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/username-validation.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
require_once __DIR__ . '/../includes/dashboard-navigation.php';

$user = getCurrentUser();
$pdo = getPDO();
$message = '';
$messageType = 'success';
$adminId = (int) ($_SESSION['user_id'] ?? 0);
$adminProfile = ['full_name' => '', 'username' => '', 'email' => '', 'phone' => '', 'password' => '', 'profile_photo' => ''];
$adminStmt = $pdo->prepare('SELECT full_name, username, email, phone, password, profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
$adminStmt->execute([':id' => $adminId, ':role' => 'admin']);
$adminProfile = array_merge($adminProfile, $adminStmt->fetch(PDO::FETCH_ASSOC) ?: []);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'upload_profile_photo') {
    try {
        requireValidCsrf();
        $photo = $_FILES['profile_photo'] ?? null;
        if (!is_array($photo) || ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Invalid image file.');
        }
        if ((int) $photo['size'] > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('Maximum file size is 2MB.');
        }
        $extension = strtolower(pathinfo((string) ($photo['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jfif' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) ($photo['tmp_name'] ?? ''));
        if (!is_uploaded_file((string) ($photo['tmp_name'] ?? '')) || !isset($allowed[$extension]) || $mime !== $allowed[$extension] || @getimagesize((string) $photo['tmp_name']) === false) {
            throw new InvalidArgumentException('Invalid image file.');
        }
        $directory = __DIR__ . '/../uploads/profile';
        if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
            throw new RuntimeException('Unable to prepare the upload directory.');
        }
        $filename = 'admin_' . $adminId . '_' . bin2hex(random_bytes(16)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file((string) $photo['tmp_name'], $destination)) {
            throw new RuntimeException('Unable to save the profile photo.');
        }
        $current = $pdo->prepare('SELECT profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
        $current->execute([':id' => $adminId, ':role' => 'admin']);
        $oldPhoto = str_replace('\\', '/', ltrim((string) ($current->fetchColumn() ?: ''), '/\\'));
        $newPhoto = 'uploads/profile/' . $filename;
        $update = $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id AND role = :role');
        $update->execute([':photo' => $newPhoto, ':id' => $adminId, ':role' => 'admin']);
        $uploadRoot = realpath($directory);
        $oldFile = strpos($oldPhoto, 'uploads/profile/') === 0 ? realpath(__DIR__ . '/../' . $oldPhoto) : false;
        if ($uploadRoot !== false && $oldFile !== false && strpos($oldFile, $uploadRoot . DIRECTORY_SEPARATOR) === 0 && is_file($oldFile)) {
            @unlink($oldFile);
        }
        $_SESSION['profile_photo'] = $newPhoto;
        header('Location: settings.php?photo=updated');
        exit;
    } catch (Throwable $exception) {
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to update profile photo.';
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'remove_profile_photo') {
    try {
        requireValidCsrf();
        $oldPhoto = str_replace('\\', '/', ltrim((string) $adminProfile['profile_photo'], '/\\'));
        $update = $pdo->prepare('UPDATE users SET profile_photo = NULL WHERE id = :id AND role = :role');
        $update->execute([':id' => $adminId, ':role' => 'admin']);
        $uploadRoot = realpath(__DIR__ . '/../uploads/profile');
        $oldFile = strpos($oldPhoto, 'uploads/profile/') === 0 ? realpath(__DIR__ . '/../' . $oldPhoto) : false;
        if ($uploadRoot !== false && $oldFile !== false && strpos($oldFile, $uploadRoot . DIRECTORY_SEPARATOR) === 0 && is_file($oldFile)) {
            @unlink($oldFile);
        }
        $_SESSION['profile_photo'] = '';
        header('Location: settings.php?photo=removed');
        exit;
    } catch (Throwable $exception) {
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to remove profile photo.';
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'upload_site_logo') {
    $savedPath = null;
    $settingSaved = false;
    try {
        requireValidCsrf();
        $logo = $_FILES['site_logo'] ?? null;
        if (!is_array($logo) || ($logo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Choose a logo image to upload.');
        }
        if ((int) ($logo['size'] ?? 0) > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('Maximum logo file size is 2MB.');
        }
        $extension = strtolower(pathinfo((string) ($logo['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jfif' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $temporaryPath = (string) ($logo['tmp_name'] ?? '');
        $mime = $temporaryPath !== '' && is_file($temporaryPath) ? (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath) : false;
        if (!is_uploaded_file($temporaryPath) || !isset($allowed[$extension]) || $mime !== $allowed[$extension] || @getimagesize($temporaryPath) === false) {
            throw new InvalidArgumentException('Upload a valid PNG, JPG/JFIF, or WebP image.');
        }

        $directory = __DIR__ . '/../uploads/branding';
        if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
            throw new RuntimeException('Unable to prepare the logo upload directory.');
        }
        $filename = 'site_logo_' . bin2hex(random_bytes(12)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($temporaryPath, $destination)) {
            throw new RuntimeException('Unable to save the site logo.');
        }
        $savedPath = 'uploads/branding/' . $filename;

        $current = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1');
        $current->execute([':key' => 'dashboard_logo_path']);
        $oldPath = trim((string) ($current->fetchColumn() ?: ''));
        $save = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (:key, :value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $save->execute([':key' => 'dashboard_logo_path', ':value' => $savedPath]);
        $settingSaved = true;

        if (preg_match('#^uploads/branding/[A-Za-z0-9._-]+\.(?:png|jpe?g|jfif|webp)$#i', $oldPath)) {
            $oldFile = realpath(__DIR__ . '/../' . $oldPath);
            $uploadRoot = realpath($directory);
            if ($oldFile !== false && $uploadRoot !== false && strpos($oldFile, $uploadRoot . DIRECTORY_SEPARATOR) === 0 && is_file($oldFile)) {
                @unlink($oldFile);
            }
        }
        try {
            auditLog($pdo, 'site_logo_updated', 'system_settings', null, 'Shared header and footer logo updated.');
        } catch (Throwable $auditException) {
            error_log('Site logo audit log failed: ' . $auditException->getMessage());
        }
        header('Location: settings.php?site_logo=updated');
        exit;
    } catch (Throwable $exception) {
        if (!$settingSaved && $savedPath !== null && is_file(__DIR__ . '/../' . $savedPath)) {
            @unlink(__DIR__ . '/../' . $savedPath);
        }
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to update site logo.';
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'update_admin_account') {
    try {
        requireValidCsrf();
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $username = trim((string) ($_POST['username'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        if (!isValidUsername($username)) {
            throw new InvalidArgumentException('Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.');
        }
        if ($fullName === '' || mb_strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($phone) > 50) {
            throw new InvalidArgumentException('Enter valid account information.');
        }
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
        $passwordSql = '';
        $params = [];
        $passwordChanged = false;
        if ($currentPassword !== '' || $newPassword !== '' || $confirmPassword !== '') {
            if (!password_verify($currentPassword, (string) $adminProfile['password'])) {
                throw new InvalidArgumentException('Current password is incorrect.');
            }
            if ($newPassword === '' || $newPassword !== $confirmPassword) {
                throw new InvalidArgumentException('Passwords do not match.');
            }
            if (strlen($newPassword) < 8) {
                throw new InvalidArgumentException('New password must be at least 8 characters.');
            }
            $passwordChanged = true;
            $passwordSql = ', password = :password';
            $params[':password'] = password_hash($newPassword, PASSWORD_DEFAULT);
        }
        $update = $pdo->prepare("UPDATE users SET full_name = :full_name, username = :username, email = :email, phone = :phone$passwordSql WHERE id = :id AND role = :role");
        try {
            $update->execute(array_merge([':full_name' => $fullName, ':username' => $username, ':email' => $email, ':phone' => $phone !== '' ? $phone : null, ':id' => $adminId, ':role' => 'admin'], $params));
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new InvalidArgumentException('That username is already in use.');
            }
            throw $exception;
        }
        $_SESSION['full_name'] = $fullName;
        $_SESSION['username'] = $username;
        $_SESSION['email'] = $email;
        if ($passwordChanged) {
            clearUserSession();
            header('Location: /mau_sdss/login.html?success=' . urlencode('Password changed successfully. Please login again using your new password.'));
            exit;
        }
        header('Location: settings.php?account=updated');
        exit;
    } catch (Throwable $exception) {
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to update account.';
        $messageType = 'error';
    }
}

$systemSettingKeys = [
    'system_name',
    'university_name',
    'academic_year',
    'placement_status',
    'student_selection_status',
    'selection_status',
    'maintenance_mode',
];
$homepageSettingKeys = [
    'home_title_line_1',
    'home_title_line_2',
    'home_hero_eyebrow',
    'home_title_subtitle',
    'home_about_kicker',
    'home_about_title',
    'home_about_text',
    'home_feature_1',
    'home_feature_2',
    'home_feature_3',
    'home_get_started_title',
    'home_get_started_step_1_label',
    'home_get_started_step_1_text',
    'home_get_started_step_2_label',
    'home_get_started_step_2_text',
    'home_get_started_step_3_label',
    'home_get_started_step_3_text',
    'home_explore_label',
    'home_login_label',
    'home_explore_url',
    'home_login_url',
    'home_footer_text',
    'home_nav_home',
    'home_nav_guide',
    'home_nav_announcements',
    'home_nav_faq',
    'home_nav_contact',
    'home_nav_login',
    'home_nav_home_url',
    'home_nav_guide_url',
    'home_nav_announcements_url',
    'home_nav_faq_url',
    'home_nav_contact_url',
    'home_nav_login_url',
    'home_slide_1',
    'home_slide_2',
    'home_slide_3',
    'home_slide_4',
    'home_slide_5',
];
$departmentIntroSettingKeys = [
    'department_banner_title',
    'department_banner_subtitle',
    'department_intro_text',
];
$guideSettingKeys = [
    'guide_hero_title',
    'guide_hero_subtitle',
    'guide_hero_text',
    'guide_tab_overview',
    'guide_tab_prerequisites',
    'guide_tab_how_to_use',
    'guide_tab_allocation',
    'guide_tab_rules',
    'guide_overview_label',
    'guide_overview_title',
    'guide_overview_text',
    'guide_card_1_title',
    'guide_card_1_text',
    'guide_card_2_title',
    'guide_card_2_text',
    'guide_card_3_title',
    'guide_card_3_text',
    'guide_card_4_title',
    'guide_card_4_text',
    'guide_card_5_title',
    'guide_card_5_text',
];
$dashboardSettingKeys = [
    'dashboard_admin_brand',
    'dashboard_registrar_brand',

    'dashboard_department_head_brand',
    'dashboard_college_dean_brand',
    'dashboard_student_brand',
    'dashboard_footer_text',
    'dashboard_copyright_text',
];
$adminDashboardTextKeys = [
    'admin_dashboard_brand',
    'admin_dashboard_page_title',
    'admin_dashboard_header_eyebrow',
    'admin_dashboard_title',
    'admin_dashboard_edit_text',
    'admin_dashboard_logout',
    'admin_dashboard_summary_aria',
    'admin_dashboard_navigation_aria',
    'admin_dashboard_open_navigation',
    'admin_dashboard_active_users_label',
    'admin_dashboard_active_users_text',
    'admin_dashboard_total_students_label',
    'admin_dashboard_total_students_text',
    'admin_dashboard_pending_requests_label',
    'admin_dashboard_pending_requests_text',
    'admin_dashboard_total_departments_label',
    'admin_dashboard_total_departments_text',
    'admin_dashboard_total_colleges_label',
    'admin_dashboard_total_colleges_text',
    'admin_dashboard_system_status_label',
    'admin_dashboard_operational_text',
    'admin_dashboard_system_healthy_text',
    'admin_dashboard_system_unavailable_text',
];
$dashboardNavigationRoles = [
    'admin' => 'Admin Sidebar',
    'registrar' => 'Registrar Sidebar',

    'department_head' => 'Department Head Sidebar',
    'student' => 'Student Sidebar',
];
$announcementSettingKeys = [
    'announcement_document_title',
    'announcement_brand',
    'announcement_brand_tagline',
    'announcement_nav_home',
    'announcement_nav_guide',
    'announcement_nav_announcements',
    'announcement_nav_faq',
    'announcement_nav_contact',
    'announcement_nav_login',
    'announcement_back',
    'announcement_eyebrow',
    'announcement_title',
    'announcement_subtitle',
    'announcement_search_placeholder',
    'announcement_search_aria',
    'announcement_cohort_aria',
    'announcement_all_cohorts',
    'announcement_modal_close_aria',
    'announcement_modal_brand',
    'announcement_modal_title',
    'announcement_print',
    'announcement_no_recent',
    'announcement_no_reminder',
    'announcement_see_more',
    'announcement_from_admin',
    'announcement_from_prefix',
    'announcement_cohort_prefix',
    'announcement_view_attachment',
    'announcement_download_file',
    'announcement_active',
    'announcement_deadline_passed',
    'announcement_previous',
    'announcement_next',
    'announcement_unable_to_load',
    'announcement_please_try_again',
    'announcement_no_found',
    'announcement_try_filter',
    'announcement_file_label',
];
$faqSettingKeys = [
    'faq_eyebrow',
    'faq_title',
    'faq_subtitle',
    'faq_calculator_eyebrow',
    'faq_calculator_title',
    'faq_calculator_description',
    'faq_calculator_first_semester_label',
    'faq_calculator_first_semester_note',
    'faq_calculator_other_first_year_label',
    'faq_calculator_other_first_year_note',
    'faq_calculator_esslce_label',
    'faq_calculator_esslce_note',
    'faq_calculator_remedial_label',
    'faq_calculator_remedial_note',
    'faq_calculator_coc_label',
    'faq_calculator_coc_note',
    'faq_calculator_submit',
    'faq_calculator_reset',
    'faq_search_placeholder',
    'faq_search_aria',
    'faq_tag_general',
    'faq_tag_eligibility',
    'faq_tag_selection',
    'faq_tag_placement',
    'faq_panel_title',
    'faq_panel_description',
    'faq_empty_message',
    'faq_question_1',
    'faq_answer_1',
    'faq_question_2',
    'faq_answer_2',
    'faq_question_3',
    'faq_answer_3',
    'faq_question_4',
    'faq_answer_4',
    'faq_question_5',
    'faq_answer_5',
    'faq_question_6',
    'faq_answer_6',
    'faq_question_7',
    'faq_answer_7',
    'faq_question_8',
    'faq_answer_8',
    'faq_question_9',
    'faq_answer_9',
    'faq_question_10',
    'faq_answer_10',
    'faq_question_11',
    'faq_answer_11',
    'faq_question_12',
    'faq_answer_12',
    'faq_question_13',
    'faq_answer_13',
    'faq_question_14',
    'faq_answer_14',
    'faq_question_15',
    'faq_answer_15',
    'faq_question_16',
    'faq_answer_16',
    'faq_question_17',
    'faq_answer_17',
    'faq_question_18',
    'faq_answer_18',
    'faq_question_19',
    'faq_answer_19',
];
$contactSettingKeys = [
    'contact_document_title',
    'contact_brand',
    'contact_brand_tagline',
    'contact_back',
    'contact_eyebrow',
    'contact_title',
    'contact_subtitle',
    'contact_quick_links_aria',
    'contact_office_support',
    'contact_portal_help',
    'contact_quick_response_title',
    'contact_quick_response_1',
    'contact_quick_response_2',
    'contact_office_1_tag',
    'contact_office_1_title',
    'contact_location_label',
    'contact_office_1_location',
    'contact_phone_label',
    'contact_office_1_phone',
    'contact_email_label',
    'contact_office_1_email',
    'contact_call_label',
    'contact_office_2_tag',
    'contact_office_2_title',
    'contact_office_2_location',
    'contact_office_2_phone',
    'contact_office_2_email',
    'contact_working_hours_title',
    'contact_working_days',
    'contact_morning_shift',
    'contact_morning_hours',
    'contact_afternoon_shift',
    'contact_afternoon_hours',
];
$loginSettingKeys = [
    'login_document_title',
    'login_brand',
    'login_brand_tagline',
    'login_nav_aria',
    'login_nav_home',
    'login_nav_guide',
    'login_nav_announcements',
    'login_nav_faq',
    'login_nav_contact',
    'login_nav_login',
    'login_back',
    'login_back_aria',
    'login_panel_title',
    'login_panel_subtitle',
    'login_identifier_label',
    'login_identifier_placeholder',
    'login_password_label',
    'login_password_placeholder',
    'login_show_password',
    'login_hide_password',
    'login_submit',
    'login_submitting',
    'login_forgot_password',
    'login_new_password_label',
    'login_new_password_placeholder',
    'login_confirm_password_label',
    'login_confirm_password_placeholder',
    'login_change_password',
    'login_login_button',
    'login_footer_aria',
    'login_required_fields',
    'login_password_minimum',
    'login_password_mismatch',
    'login_success',
    'login_failed',
    'login_connection_error',
];
$forgotPasswordSettingKeys = [
    'forgot_document_title',
    'forgot_brand',
    'forgot_title',
    'forgot_subtitle',
    'forgot_identifier_label',
    'forgot_identifier_placeholder',
    'forgot_send_code',
    'forgot_help_prompt',
    'forgot_contact_prefix',
    'forgot_contact_phone',
];
$protectedFooterText = 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['profile_action'])) {
    try {
        requireValidCsrf();
        $values = [];
        $isSystemConfiguration = !isset($_POST['homepage_content']) && !isset($_POST['department_intro_content']) && !isset($_POST['guide_content']) && !isset($_POST['dashboard_content']) && !isset($_POST['admin_dashboard_text']) && !isset($_POST['dashboard_navigation_content']) && !isset($_POST['announcement_content']) && !isset($_POST['faq_content']) && !isset($_POST['contact_content']) && !isset($_POST['login_content']) && !isset($_POST['forgot_password_content']);

        $keys = isset($_POST['homepage_content']) ? $homepageSettingKeys : (isset($_POST['department_intro_content']) ? $departmentIntroSettingKeys : (isset($_POST['guide_content']) ? $guideSettingKeys : (isset($_POST['dashboard_content']) ? $dashboardSettingKeys : (isset($_POST['admin_dashboard_text']) ? $adminDashboardTextKeys : ((isset($_POST['dashboard_navigation_content']) || isset($_POST['announcement_content']) || isset($_POST['faq_content']) || isset($_POST['contact_content']) || isset($_POST['login_content']) || isset($_POST['forgot_password_content'])) ? [] : $systemSettingKeys)))));
        foreach ($keys as $key) {
            if ($key === 'home_footer_text' || $key === 'dashboard_footer_text') {
                $values[$key] = $protectedFooterText;
                continue;
            }
            if (str_starts_with($key, 'home_slide_') && !array_key_exists($key, $_POST)) {
                continue;
            }
            $value = trim((string) ($_POST[$key] ?? ''));
            if (str_ends_with($key, '_url')) {
                [$path, $query] = array_pad(explode('?', $value, 2), 2, null);
                $path = preg_replace('/(?:%20|\s)+/i', '', $path);
                $value = $path . ($query === null ? '' : '?' . $query);
            }
            $longHomepageKeys = ['home_title_subtitle', 'home_about_text', 'home_get_started_step_1_text', 'home_get_started_step_2_text', 'home_get_started_step_3_text'];
            $maximumLength = (isset($_POST['department_intro_content']) && $key === 'department_intro_text') || (isset($_POST['homepage_content']) && in_array($key, $longHomepageKeys, true)) ? 2000 : 255;
            if (mb_strlen($value) > $maximumLength) {
                throw new InvalidArgumentException("Setting values must be {$maximumLength} characters or fewer.");
            }
            if (str_ends_with($key, '_url') && (preg_match('/^[a-z][a-z0-9+.-]*:/i', $value) || str_starts_with($value, '//'))) {
                throw new InvalidArgumentException('Navigation links must use a local path, such as user-guide.php.');
            }
            $values[$key] = $value;
        }

        if (isset($_POST['dashboard_navigation_content'])) {
            foreach ($dashboardNavigationRoles as $role => $_roleLabel) {
                foreach (dashboardNavigationDefinitions()[$role] as [$key, $_label, $_href, $_icon]) {
                    foreach (['label', 'url'] as $field) {
                        $settingKey = "dashboard_{$role}_nav_{$key}_{$field}";
                        $value = trim((string) ($_POST[$settingKey] ?? ''));
                        if ($value === '' || mb_strlen($value) > 255) {
                            throw new InvalidArgumentException('Sidebar button labels and destinations are required and must be 255 characters or fewer.');
                        }
                        if ($field === 'url' && (preg_match('/^[a-z][a-z0-9+.-]*:/i', $value) || str_starts_with($value, '//'))) {
                            throw new InvalidArgumentException('Sidebar links must use local paths only.');
                        }
                        $values[$settingKey] = $value;
                    }
                }
            }
        }

        if (isset($_POST['department_intro_content'])) {
            foreach ($departmentIntroSettingKeys as $key) {
                $value = trim((string) ($_POST[$key] ?? ''));
                if ($value === '' || mb_strlen($value) > 2000) {
                    throw new InvalidArgumentException('Department intro text is required and must be 2000 characters or fewer.');
                }
                $values[$key] = $value;
            }
        }

        if (isset($_POST['announcement_content'])) {
            foreach ($announcementSettingKeys as $key) {
                $value = trim((string) ($_POST[$key] ?? ''));
                if ($value === '' || mb_strlen($value) > 255) {
                    throw new InvalidArgumentException('Announcement page text is required and must be 255 characters or fewer.');
                }
                $values[$key] = $value;
            }
        }

        if (isset($_POST['faq_content'])) {
            foreach ($faqSettingKeys as $key) {
                $value = trim((string) ($_POST[$key] ?? ''));
                $maximumLength = str_contains($key, '_answer_') || $key === 'faq_subtitle' || $key === 'faq_calculator_description' || str_ends_with($key, '_note') || $key === 'faq_panel_description' || $key === 'faq_empty_message' ? 2000 : 255;
                if ($value === '' || mb_strlen($value) > $maximumLength) {
                    throw new InvalidArgumentException("FAQ page text is required and must be {$maximumLength} characters or fewer.");
                }
                $values[$key] = $value;
            }
        }

        if (isset($_POST['contact_content'])) {
            foreach ($contactSettingKeys as $key) {
                $value = trim((string) ($_POST[$key] ?? ''));
                if ($value === '' || mb_strlen($value) > 255) {
                    throw new InvalidArgumentException('Contact page text is required and must be 255 characters or fewer.');
                }
                $values[$key] = $value;
            }
        }

        if (isset($_POST['login_content'])) {
            foreach ($loginSettingKeys as $key) {
                $value = trim((string) ($_POST[$key] ?? ''));
                if ($value === '' || mb_strlen($value) > 255) {
                    throw new InvalidArgumentException('Login page text is required and must be 255 characters or fewer.');
                }
                $values[$key] = $value;
            }
        }

        if (isset($_POST['forgot_password_content'])) {
            foreach ($forgotPasswordSettingKeys as $key) {
                $value = trim((string) ($_POST[$key] ?? ''));
                if ($value === '' || mb_strlen($value) > 255) {
                    throw new InvalidArgumentException('Forgot Password page text is required and must be 255 characters or fewer.');
                }
                $values[$key] = $value;
            }
        }

        if ($isSystemConfiguration) {
            $values['maintenance_mode'] = isset($_POST['maintenance_mode']) ? '1' : '0';
            $studentSelection = $values['student_selection_status'] !== '' ? $values['student_selection_status'] : ($values['selection_status'] !== '' ? $values['selection_status'] : 'Open');
            $values['student_selection_status'] = $studentSelection;
            $values['selection_status'] = $studentSelection;
        }

        $stmt = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (:key, :value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($values as $key => $value) {
            if ($key === 'selection_status') {
                $stmt->execute([':key' => 'selection_status', ':value' => $value]);
                continue;
            }
            if ($key === 'student_selection_status') {
                $stmt->execute([':key' => 'student_selection_status', ':value' => $value]);
                continue;
            }
            $stmt->execute([':key' => $key, ':value' => $value]);
        }

        auditLog($pdo, 'settings_changed', 'system_settings', null, 'System settings updated.');
        if ($isSystemConfiguration) {
            header('Location: settings.php?system_settings=saved#system-configuration');
            exit;
        }
        $message = 'System settings saved.';
    } catch (Throwable $exception) {
        error_log('Settings error: ' . $exception->getMessage());
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to save system settings.';
        $messageType = 'error';
    }
}

$settings = [];
foreach ($pdo->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll() as $setting) {
    $settings[$setting['setting_key']] = $setting['setting_value'];
}
if (($_GET['site_logo'] ?? '') === 'updated') {
    $message = 'Header/Navbar and footer logo updated.';
}
if (($_GET['system_settings'] ?? '') === 'saved') {
    $message = 'System settings saved.';
}

$systemDefaults = [
    'system_name' => 'MAU SDSS',
    'university_name' => 'Mekdela Amba University',
    'academic_year' => '2026/2027',
    'placement_status' => 'Open',
    'student_selection_status' => 'Open',
    'selection_status' => 'Open',
    'maintenance_mode' => '0',
    'contact_email' => 'admin@mau.edu.et',
    'contact_phone' => '+251911234567',
    'home_title_line_1' => 'Welcome to Mekdela Amba University',
    'home_title_line_2' => 'Students Department Placement System',
    'home_hero_eyebrow' => 'Student Placement Portal',
    'home_title_subtitle' => 'Empowering students with a transparent, efficient, and merit-based department placement process.',
    'home_about_kicker' => 'ABOUT THE SYSTEM',
    'home_about_title' => 'About the System',
    'home_about_text' => 'The MAU Student Department Placement System helps undergraduate students apply for their preferred departments in a transparent, fair, and merit-based way using academic performance, CGPA, and university placement rules.',
    'home_feature_1' => 'Transparent and merit-based placement',
    'home_feature_2' => 'Fair department selection based on CGPA and rules',
    'home_feature_3' => 'Student-friendly guidance and secure access',
    'home_get_started_title' => 'GET STARTED',
    'home_get_started_step_1_label' => 'Login',
    'home_get_started_step_1_text' => 'Use your student ID and password to log into your account.',
    'home_get_started_step_2_label' => 'View Choices',
    'home_get_started_step_2_text' => 'Check available departments and their requirements.',
    'home_get_started_step_3_label' => 'Submit Preferences',
    'home_get_started_step_3_text' => 'Select your choices in order of priority and submit before the deadline.',
    'home_explore_label' => 'Explore Departments',
    'home_login_label' => 'Login',
    'home_explore_url' => 'departments.php',
    'home_login_url' => 'login.html?show=1',
    'home_footer_text' => 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science',
    'dashboard_admin_brand' => 'MAU Admin Panel',
    'dashboard_registrar_brand' => 'Registrar Office',
    'dashboard_department_head_brand' => 'MAU Department Head',
    'dashboard_college_dean_brand' => 'College Dean',
    'dashboard_student_brand' => 'MAU Student Hub',
    'dashboard_footer_text' => 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science',
    'dashboard_copyright_text' => '© 2026 Mekdela Amba University. All Rights Reserved.',
    'dashboard_logo_path' => 'image/logo.png',
    'home_nav_home' => 'Home',
    'home_nav_guide' => 'User Guide',
    'home_nav_announcements' => 'Announcements',
    'home_nav_faq' => 'FAQ',
    'home_nav_contact' => 'Contact Us',
    'home_nav_login' => 'Login',
    'home_nav_home_url' => 'index.php',
    'home_nav_guide_url' => 'user-guide.php',
    'home_nav_announcements_url' => 'announcment.html',
    'home_nav_faq_url' => 'FAQ.html',
    'home_nav_contact_url' => 'contact.html',
    'home_nav_login_url' => 'login.html?show=1',
    'home_slide_1' => 'image/home.jpg',
    'home_slide_2' => 'image/ho.jpg',
    'home_slide_3' => 'image/hom.jpg',
    'home_slide_4' => 'image/homes.jpg',
    'home_slide_5' => 'image/h.jpg',
    'department_banner_title' => 'MEKDELA AMBA UNIVERSITY',
    'department_banner_subtitle' => 'COLLEGES & DEPARTMENTS',
    'department_intro_text' => 'Mekdela Amba University comprises **6 broad colleges and 28 academic departments**, organized to provide students with effective education and to integrate **indigenous knowledge with modern technology and science**. Each department is structured to enable students to acquire **in-depth knowledge and practical skills** in their chosen professional fields.',
    'contact_document_title' => 'Contact Us | MAU Placement Portal',
    'contact_brand' => 'MAU Placement Portal',
    'contact_brand_tagline' => 'Student Department Placement System',
    'contact_back' => 'Back',
    'contact_eyebrow' => 'Support Center',
    'contact_title' => 'Contact Us',
    'contact_subtitle' => 'Need help with registration, password recovery, or departmental placement? Reach the right office quickly through the university support desks below.',
    'contact_quick_links_aria' => 'Quick links',
    'contact_office_support' => 'Office Support',
    'contact_portal_help' => 'Portal Help',
    'contact_quick_response_title' => 'Quick Response Desk',
    'contact_quick_response_1' => 'Academic Registrar Office, Building B, Room 102',
    'contact_quick_response_2' => 'Registrar Office, Support Desk',
    'contact_office_1_tag' => 'Academic Registrar',
    'contact_office_1_title' => 'Academic Registrar Office',
    'contact_location_label' => 'Location:',
    'contact_office_1_location' => 'Building B, Room 102',
    'contact_phone_label' => 'Phone:',
    'contact_office_1_phone' => '+251 91 234 5678',
    'contact_email_label' => 'Email:',
    'contact_office_1_email' => 'registrar@mau.edu.et',
    'contact_call_label' => 'Call',
    'contact_office_2_tag' => 'Registrar Office',
    'contact_office_2_title' => 'Registrar Office',
    'contact_office_2_location' => 'Support Desk',
    'contact_office_2_phone' => '+251 93 111 2233',
    'contact_office_2_email' => 'studentaffairs@mau.edu.et',
    'contact_working_hours_title' => 'Office Working Hours',
    'contact_working_days' => 'Monday to Friday',
    'contact_morning_shift' => 'Morning Shift',
    'contact_morning_hours' => '08:30 AM - 12:00 PM',
    'contact_afternoon_shift' => 'Afternoon Shift',
    'contact_afternoon_hours' => '01:00 PM - 05:00 PM',
    'contact_footer_text' => 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science',
    'login_document_title' => 'Mekdela Amba University SDSS - Login',
    'login_brand' => 'MAU Placement Portal',
    'login_brand_tagline' => 'Student Department Placement System',
    'login_nav_aria' => 'Primary navigation',
    'login_nav_home' => 'Home',
    'login_nav_guide' => 'User Guide',
    'login_nav_announcements' => 'Announcements',
    'login_nav_faq' => 'FAQ',
    'login_nav_contact' => 'Contact Us',
    'login_nav_login' => 'Login',
    'login_back' => 'Back',
    'login_back_aria' => 'Back to Home',
    'login_panel_title' => 'Mekdela Amba University SDSS',
    'login_panel_subtitle' => 'Student Department Selection System',
    'login_identifier_label' => 'Username or Student ID',
    'login_identifier_placeholder' => 'Enter your username or student ID',
    'login_password_label' => 'Password',
    'login_password_placeholder' => 'Enter your password',
    'login_show_password' => 'Show password',
    'login_hide_password' => 'Hide password',
    'login_submit' => 'Login',
    'login_submitting' => 'Logging in...',
    'login_forgot_password' => 'Forgot password?',
    'login_new_password_label' => 'New Password',
    'login_new_password_placeholder' => 'Enter your new password',
    'login_confirm_password_label' => 'Confirm Password',
    'login_confirm_password_placeholder' => 'Confirm your new password',
    'login_change_password' => 'Change Password',
    'login_login_button' => 'Back to Login',
    'login_footer_text' => 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science',
    'login_footer_aria' => 'Footer navigation',
    'login_required_fields' => 'Please enter both username and password.',
    'login_password_minimum' => 'Password must be at least 8 characters long.',
    'login_password_mismatch' => 'Passwords do not match.',
    'login_success' => 'Login successful! Redirecting...',
    'login_failed' => 'Login failed. Please try again.',
    'login_connection_error' => 'An error occurred. Please check your connection and try again.',
    'forgot_document_title' => 'Forgot Password - Mekdela Amba University SDSS',
    'forgot_brand' => 'Mekdela Amba University SDSS',
    'forgot_title' => 'Forgot Password?',
    'forgot_subtitle' => 'Enter your registered username or email address, and we will send a 6-digit verification code to your email.',
    'forgot_identifier_label' => 'Username or Email Address',
    'forgot_identifier_placeholder' => 'Enter your username or email address',
    'forgot_send_code' => 'Send Verification Code',
    'forgot_help_prompt' => "Don't have an account?",
    'forgot_contact_prefix' => 'Contact your administrator:',
    'forgot_contact_phone' => '+251 91 234 5678',
    'announcement_document_title' => 'Announcements | MAU Placement Portal',
    'announcement_brand' => 'MAU Placement Portal',
    'announcement_brand_tagline' => 'Student Department Placement System',
    'announcement_nav_home' => 'Home',
    'announcement_nav_guide' => 'User Guide',
    'announcement_nav_announcements' => 'Announcements',
    'announcement_nav_faq' => 'FAQ',
    'announcement_nav_contact' => 'Contact Us',
    'announcement_nav_login' => 'Login',
    'announcement_back' => 'Back',
    'announcement_eyebrow' => 'Mekdela Amba University',
    'announcement_title' => 'Placement Announcements',
    'announcement_subtitle' => 'Stay informed about department selection, placement deadlines, verification requirements, and important student updates.',
    'announcement_search_placeholder' => 'Search announcements...',
    'announcement_search_aria' => 'Search announcements',
    'announcement_cohort_aria' => 'Filter by cohort',
    'announcement_all_cohorts' => 'All Cohorts',
    'announcement_footer' => 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science',
    'announcement_modal_close_aria' => 'Close notice',
    'announcement_modal_brand' => 'Mekdela Amba University',
    'announcement_modal_title' => 'Official Notice',
    'announcement_print' => 'Print Notice',
    'announcement_no_recent' => 'No recent announcement',
    'announcement_no_reminder' => 'No reminder available',
    'announcement_see_more' => 'See More',
    'announcement_from_admin' => 'From University Administration',
    'announcement_from_prefix' => 'From',
    'announcement_cohort_prefix' => 'Cohort',
    'announcement_view_attachment' => 'View attached file:',
    'announcement_download_file' => 'Download file',
    'announcement_active' => 'ACTIVE',
    'announcement_deadline_passed' => 'DEADLINE PASSED',
    'announcement_previous' => 'Previous',
    'announcement_next' => 'Next',
    'announcement_unable_to_load' => 'Unable to load announcements.',
    'announcement_please_try_again' => 'Please try again later.',
    'announcement_no_found' => 'No announcements found.',
    'announcement_try_filter' => 'Try changing your search or filter.',
    'announcement_file_label' => 'FILE',
    'faq_eyebrow' => 'Public FAQ',
    'faq_title' => 'Frequently Asked Questions',
    'faq_subtitle' => 'Find answers to common questions about eligibility, department selection, placement, accounts, and the MAU Placement Portal.',
    'faq_search_placeholder' => 'Search frequently asked questions...',
    'faq_search_aria' => 'Search FAQs',
    'faq_tag_general' => 'General',
    'faq_tag_eligibility' => 'Eligibility',
    'faq_tag_selection' => 'Department Selection',
    'faq_tag_placement' => 'Placement',
    'faq_panel_title' => 'Frequently Asked Questions',
    'faq_panel_description' => 'Browse the public FAQ, then use the search and category filters to narrow results. Click a question to open the answer.',
    'faq_empty_message' => 'No matching questions found. Try a different keyword or select another category.',
    'faq_question_1' => 'What is the MAU Students Department Selection System?',
    'faq_answer_1' => 'The MAU Students Department Selection System is a public university portal that supports first-year students in understanding placement policies, checking eligibility guidance, and preparing for department selection. Official selection is performed by the protected student allocation system after login.',
    'faq_question_2' => 'Who can use the MAU Placement Portal?',
    'faq_answer_2' => 'The public sections of the portal are available to all students and applicants. Authenticated services such as department selection, transcript verification, and placement result access require login credentials.',
    'faq_question_3' => 'Is the FAQ page available without login?',
    'faq_answer_3' => 'Yes. The FAQ page is public and provides general placement guidance, student support information, and eligibility help without requiring a login.',
    'faq_question_4' => 'How is my merit score calculated?',
    'faq_answer_4' => 'The merit score is calculated based on your academic performance, entrance examination results, and CoC score. The formula differs for first-semester and full first-year students.',
    'faq_question_5' => 'What is the maximum merit score?',
    'faq_answer_5' => 'The maximum merit score is 100 points. It is calculated from academic performance, entrance exam results, and CoC score.',
    'faq_question_6' => 'How is first-semester SGPA weighted?',
    'faq_answer_6' => 'Your first-semester SGPA is multiplied by 12.5 to calculate its contribution to your merit score.',
    'faq_question_7' => 'How is full-year CGPA used?',
    'faq_answer_7' => 'Your cumulative first-year CGPA is multiplied by 12.5 to calculate its contribution to merit, similar to SGPA for first-semester students.',
    'faq_question_8' => 'How is the ESSLCE result weighted?',
    'faq_answer_8' => 'Your ESSLCE percentage score is multiplied by 0.20 to calculate its contribution to your merit score.',
    'faq_question_9' => 'How is the remedial result weighted?',
    'faq_answer_9' => 'Your remedial exam percentage score is multiplied by 0.20 to calculate its contribution to your merit score.',
    'faq_question_10' => 'What is CoC (Certificate of Competence) score?',
    'faq_answer_10' => 'CoC is a required component of the merit calculation and ranges from 0 to 30 points.',
    'faq_question_11' => 'How many departments can I select?',
    'faq_answer_11' => 'Department selection limits are defined by the university placement window. Students should follow the official instructions provided after login in the department selection module.',
    'faq_question_12' => 'Can I change my department preferences?',
    'faq_answer_12' => 'Preference changes depend on the submission deadline and the portal configuration. Check the user guide and announcements for the current change window.',
    'faq_question_13' => 'When can I submit my department choices?',
    'faq_answer_13' => 'The placement portal opens department submission during the designated registration period. Announcements and the protected dashboard provide the exact dates.',
    'faq_question_14' => 'How does department placement work?',
    'faq_answer_14' => 'The system evaluates student preferences, eligibility data, and department capacity. Final placement is generated by the backend allocation algorithm after official verification.',
    'faq_question_15' => 'Where can I see my placement result?',
    'faq_answer_15' => 'Placement results are available after login in the student dashboard and placement result section. Public pages only share guidance and not actual student allocations.',
    'faq_question_16' => 'Can I appeal my placement result?',
    'faq_answer_16' => 'If appeals are allowed, the dedicated protected appeal submission process is used after login. Contact ICT support or the placement office for the current appeal policy.',
    'faq_question_17' => 'Can I change my password?',
    'faq_answer_17' => 'Yes. A secure password change option is available after login. Public pages describe recovery steps, while authenticated password changes occur in the protected account settings.',
    'faq_question_18' => 'What should I do if my account is locked?',
    'faq_answer_18' => 'If your account is locked, contact ICT support and follow the secure recovery instructions. The public FAQ page provides guidance, but the final unlock occurs through the university support team.',
    'faq_question_19' => 'How can I contact ICT Support?',
    'faq_answer_19' => 'Contact ICT Support at Building B, Room 104, or use the public Contact Us page for phone and email details. They handle account lockouts, password recovery, and technical portal issues.',
    'guide_hero_title' => 'Student User Guide',
    'guide_hero_subtitle' => 'Mekdela Amba University Student Department Selection System',
    'guide_hero_text' => 'Learn how to access the system, review departments, submit your preferences, and check placement results.',
    'guide_tab_overview' => 'Overview',
    'guide_tab_prerequisites' => 'Prerequisites',
    'guide_tab_how_to_use' => 'How to Use',
    'guide_tab_allocation' => 'Allocation Process',
    'guide_tab_rules' => 'Rules & Guidelines',
    'guide_overview_label' => '1. System Overview',
    'guide_overview_title' => 'What this system does',
    'guide_overview_text' => 'This portal helps first-year students securely review department options, rank academic preferences, and track final placement results.',
    'guide_card_1_title' => 'Secure Login',
    'guide_card_1_text' => 'Students access the portal with assigned credentials and protected university accounts.',
    'guide_card_2_title' => 'Department Review',
    'guide_card_2_text' => 'Review available colleges and active departments before ranking your choices.',
    'guide_card_3_title' => 'Rank Preferences',
    'guide_card_3_text' => 'Rank the departments that best match your academic goals in order of priority.',
    'guide_card_4_title' => 'Automated Allocation',
    'guide_card_4_text' => 'The system evaluates eligibility, availability, and choice order to assign students fairly.',
    'guide_card_5_title' => 'Result Tracking',
    'guide_card_5_text' => 'View your assignment outcome and official placement status once results are published.',
];

$settings['system_name'] = $settings['system_name'] ?? $systemDefaults['system_name'];
$settings['university_name'] = $settings['university_name'] ?? $systemDefaults['university_name'];
$settings['home_footer_text'] = $protectedFooterText;
$settings['dashboard_footer_text'] = $protectedFooterText;
$settings['academic_year'] = $settings['academic_year'] !== '' ? $settings['academic_year'] : $systemDefaults['academic_year'];
$settings['placement_status'] = $settings['placement_status'] !== '' ? $settings['placement_status'] : $systemDefaults['placement_status'];
$settings['student_selection_status'] = ($settings['student_selection_status'] ?? $settings['selection_status'] ?? $systemDefaults['student_selection_status']);
$settings['selection_status'] = $settings['selection_status'] ?? $settings['student_selection_status'] ?? $systemDefaults['selection_status'];
$settings['maintenance_mode'] = $settings['maintenance_mode'] ?? $systemDefaults['maintenance_mode'];
$settings['contact_email'] = $settings['contact_email'] !== '' ? $settings['contact_email'] : $systemDefaults['contact_email'];
$settings['contact_phone'] = $settings['contact_phone'] !== '' ? $settings['contact_phone'] : $systemDefaults['contact_phone'];
foreach ($homepageSettingKeys as $homeKey) {
    $settings[$homeKey] = ($settings[$homeKey] ?? '') !== '' ? $settings[$homeKey] : $systemDefaults[$homeKey];
}
foreach ($departmentIntroSettingKeys as $departmentIntroKey) {
    $settings[$departmentIntroKey] = ($settings[$departmentIntroKey] ?? '') !== '' ? $settings[$departmentIntroKey] : $systemDefaults[$departmentIntroKey];
}
foreach ($guideSettingKeys as $guideKey) {
    $settings[$guideKey] = ($settings[$guideKey] ?? '') !== '' ? $settings[$guideKey] : $systemDefaults[$guideKey];
}
foreach ($dashboardSettingKeys as $dashboardKey) {
    $settings[$dashboardKey] = ($settings[$dashboardKey] ?? '') !== '' ? $settings[$dashboardKey] : $systemDefaults[$dashboardKey];
}
$adminDashboardDefaults = [
    'admin_dashboard_brand' => 'MAU Admin Panel',
    'admin_dashboard_page_title' => 'Admin Dashboard',
    'admin_dashboard_header_eyebrow' => 'Administrator access',
    'admin_dashboard_title' => 'University administration at a glance',
    'admin_dashboard_edit_text' => 'Edit Dashboard Text',
    'admin_dashboard_logout' => 'Logout',
    'admin_dashboard_summary_aria' => 'Dashboard summary',
    'admin_dashboard_navigation_aria' => 'Admin navigation',
    'admin_dashboard_open_navigation' => 'Open navigation',
    'admin_dashboard_active_users_label' => 'Active Users',
    'admin_dashboard_active_users_text' => 'Accounts currently enabled in the system.',
    'admin_dashboard_total_students_label' => 'Total Students',
    'admin_dashboard_total_students_text' => 'Registered student accounts in the system.',
    'admin_dashboard_pending_requests_label' => 'Pending Requests',
    'admin_dashboard_pending_requests_text' => 'Department selection requests awaiting review.',
    'admin_dashboard_total_departments_label' => 'Total Departments',
    'admin_dashboard_total_departments_text' => 'Academic departments currently active in the registry.',
    'admin_dashboard_total_colleges_label' => 'Total Colleges',
    'admin_dashboard_total_colleges_text' => 'Academic colleges managed by the university.',
    'admin_dashboard_system_status_label' => 'System Status',
    'admin_dashboard_operational_text' => 'Operational',
    'admin_dashboard_system_healthy_text' => 'Database connection is healthy.',
    'admin_dashboard_system_unavailable_text' => 'The system is not currently able to reach the database.',
];
foreach ($adminDashboardTextKeys as $adminDashboardKey) {
    $settings[$adminDashboardKey] = ($settings[$adminDashboardKey] ?? '') !== '' ? $settings[$adminDashboardKey] : $adminDashboardDefaults[$adminDashboardKey];
}
foreach ($announcementSettingKeys as $announcementKey) {
    $settings[$announcementKey] = ($settings[$announcementKey] ?? '') !== '' ? $settings[$announcementKey] : $systemDefaults[$announcementKey];
}
foreach ($faqSettingKeys as $faqKey) {
    $settings[$faqKey] = ($settings[$faqKey] ?? '') !== '' ? $settings[$faqKey] : $systemDefaults[$faqKey];
}
foreach ($contactSettingKeys as $contactKey) {
    $settings[$contactKey] = ($settings[$contactKey] ?? '') !== '' ? $settings[$contactKey] : $systemDefaults[$contactKey];
}
foreach ($loginSettingKeys as $loginKey) {
    $settings[$loginKey] = ($settings[$loginKey] ?? '') !== '' ? $settings[$loginKey] : $systemDefaults[$loginKey];
}
foreach ($forgotPasswordSettingKeys as $forgotKey) {
    $settings[$forgotKey] = ($settings[$forgotKey] ?? '') !== '' ? $settings[$forgotKey] : $systemDefaults[$forgotKey];
}

$pageTitle = 'System Settings';
$activePage = 'System Settings';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-actions">
    <div>
        <p class="eyebrow">Configuration</p>
        <h2>System Settings</h2>
        <p class="settings-intro">Manage your account, portal configuration, public page content, and dashboard
            navigation from one place.</p>
    </div>
</section>
<?php if (($_GET['photo'] ?? '') === 'updated'): ?>
    <div class="alert success">Profile photo updated successfully.</div><?php endif; ?>
<?php if (($_GET['photo'] ?? '') === 'removed'): ?>
    <div class="alert success">Profile photo removed successfully.</div><?php endif; ?>
<?php if (($_GET['account'] ?? '') === 'updated'): ?>
    <div class="alert success">Account updated successfully.</div><?php endif; ?>
<?php if ($message !== ''): ?>
    <div class="alert <?= e($messageType) ?>"><?= e($message) ?></div><?php endif; ?>
<section class="settings-quick-nav" aria-label="Settings sections">
    <div class="settings-quick-nav-heading">
        <div>
            <span class="eyebrow">Quick edit</span>
            <h2>Choose a settings area</h2>
        </div>
        <i class="fa-solid fa-sliders" aria-hidden="true"></i>
    </div>
    <div class="settings-quick-links" role="tablist" aria-label="Settings areas">
        <a href="#profile-account-settings" class="settings-quick-link" data-settings-target="profile-account-settings"
            role="tab"><i class="fa-solid fa-user-gear"></i><span><strong>Profile &amp; Account</strong><small>Update
                    your details and password</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#system-configuration" class="settings-quick-link" data-settings-target="system-configuration"
            role="tab"><i class="fa-solid fa-server"></i><span><strong>System Configuration</strong><small>Control
                    portal status and academic year</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#homepage-content" class="settings-quick-link" data-settings-target="homepage-content" role="tab"><i
                class="fa-solid fa-house"></i><span><strong>Homepage Content</strong><small>Edit text, links, and hero
                    images</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#department-intro-content" class="settings-quick-link" data-settings-target="department-intro-content"
            role="tab"><i class="fa-solid fa-building-columns"></i><span><strong>Colleges &amp;
                    Departments</strong><small>Edit the introduction text and structure summary</small></span><i
                class="fa-solid fa-arrow-right"></i></a>
        <a href="#user-guide-content" class="settings-quick-link" data-settings-target="user-guide-content"
            role="tab"><i class="fa-solid fa-book-open"></i><span><strong>User Guide</strong><small>Edit guide text and
                    instructions</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#announcement-content" class="settings-quick-link" data-settings-target="announcement-content"
            role="tab"><i class="fa-solid fa-bullhorn"></i><span><strong>Announcements</strong><small>Edit announcements
                    page content</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#login-page-content" class="settings-quick-link" data-settings-target="login-page-content"
            role="tab"><i class="fa-solid fa-right-to-bracket"></i><span><strong>Login Page</strong><small>Edit login
                    labels and messages</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#forgot-password-content" class="settings-quick-link" data-settings-target="forgot-password-content"
            role="tab"><i class="fa-solid fa-key"></i><span><strong>Forgot Password</strong><small>Edit recovery page
                    text and support contact</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#faq-content" class="settings-quick-link" data-settings-target="faq-content" role="tab"><i
                class="fa-solid fa-circle-question"></i><span><strong>FAQ</strong><small>Edit questions and
                    answers</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#contact-page-content" class="settings-quick-link" data-settings-target="contact-page-content"
            role="tab"><i class="fa-solid fa-address-book"></i><span><strong>Contact Page</strong><small>Edit contact
                    details and labels</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#all-dashboards" class="settings-quick-link" data-settings-target="all-dashboards" role="tab"><i
                class="fa-solid fa-chart-line"></i><span><strong>Dashboards</strong><small>Edit shared dashboard
                    names</small></span><i class="fa-solid fa-arrow-right"></i></a>
        <a href="#dashboard-navigation" class="settings-quick-link" data-settings-target="dashboard-navigation"
            role="tab"><i class="fa-solid fa-bars"></i><span><strong>Sidebar Buttons</strong><small>Edit labels and
                    destinations</small></span><i class="fa-solid fa-arrow-right"></i></a>
    </div>
</section>
<div class="settings-two-column-layout" id="settings-panels">
    <section class="panel profile-account-settings" id="profile-account-settings"
        aria-labelledby="profile-account-title">
        <div class="profile-account-heading">
            <p class="eyebrow">Administrator</p>
            <h2 id="profile-account-title">Profile &amp; Account Settings</h2>
        </div>

        <div class="profile-photo-settings">
            <div class="profile-photo-preview-wrap">
                <img id="adminProfilePreview" class="profile-photo-preview"
                    src="<?= $adminProfile['profile_photo'] !== '' && is_file(__DIR__ . '/../' . ltrim((string) $adminProfile['profile_photo'], '/\\')) ? '../' . e($adminProfile['profile_photo']) : '../image/logo.png' ?>"
                    alt="Admin profile photo">
            </div>

            <div class="profile-photo-actions">
                <h3>Profile Photo</h3>
                <form method="post" enctype="multipart/form-data" id="adminProfilePhotoForm" class="upload-photo-form">
                    <input type="hidden" name="profile_action" value="upload_profile_photo">
                    <?= csrfField() ?>
                    <label for="adminProfilePhotoInput" class="button secondary"><i class="fa-solid fa-camera"></i>
                        Change
                        Photo</label>
                    <input id="adminProfilePhotoInput" name="profile_photo" type="file"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" hidden>
                    <span id="adminProfileFileName">No file chosen</span>
                    <small>JPG, PNG, or WEBP. Maximum size: 2MB.</small>
                    <button class="button primary" type="submit"><i class="fa-solid fa-cloud-arrow-up"></i> Upload
                        Photo</button>
                </form>
                <?php if (trim((string) $adminProfile['profile_photo']) !== ''): ?>
                    <form method="post" class="remove-photo-form">
                        <input type="hidden" name="profile_action" value="remove_profile_photo">
                        <?= csrfField() ?>
                        <button class="button danger" type="submit"><i class="fa-solid fa-trash"></i> Remove Photo</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="account-settings">
            <h3>Account Settings</h3>
            <form method="post" class="admin-account-form settings-form">
                <input type="hidden" name="profile_action" value="update_admin_account">
                <?= csrfField() ?>
                <div class="settings-grid">
                    <label>Full Name<input name="full_name" maxlength="150" required
                            value="<?= e($adminProfile['full_name']) ?>"></label>
                    <label>Username<input name="username" minlength="3" maxlength="50"
                            pattern="(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}"
                            title="Use 3-50 characters with at least one letter and one number. Optional special characters: @ . _ -."
                            required value="<?= e($adminProfile['username']) ?>"></label>
                    <label>Email<input type="email" name="email" maxlength="150" required
                            value="<?= e($adminProfile['email']) ?>"></label>
                    <label>Phone Number<input type="tel" name="phone" maxlength="50"
                            value="<?= e($adminProfile['phone']) ?>"></label>
                    <label>Current Password<input type="password" name="current_password"
                            autocomplete="current-password"></label>
                    <label>New Password<input type="password" name="new_password" minlength="8"
                            autocomplete="new-password"></label>
                    <label class="full-width">Confirm New Password<input type="password" name="confirm_password"
                            minlength="8" autocomplete="new-password"></label>
                </div>
                <div class="form-actions"><button class="button primary" type="submit"><i
                            class="fa-solid fa-floppy-disk"></i> Update Account</button></div>
            </form>
        </div>
    </section>

    <section class="panel form-panel settings-panel" id="contact-page-content">
        <div class="panel-heading">
            <h2>Contact Page Content</h2>
        </div>
        <p class="muted">Edit every visible word, sentence, office detail, working hour, and button label on the public
            Contact Us page.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="contact_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($contactSettingKeys as $contactKey): ?>
                    <?php $isContactLongText = in_array($contactKey, ['contact_subtitle', 'contact_quick_response_1', 'contact_quick_response_2'], true); ?>
                    <label><?= e(ucwords(str_replace(['contact_', '_'], ['', ' '], $contactKey))) ?>
                        <?php if ($isContactLongText): ?>
                            <textarea name="<?= e($contactKey) ?>" maxlength="255" rows="2"
                                required><?= e($settings[$contactKey]) ?></textarea>
                        <?php else: ?>
                            <input name="<?= e($contactKey) ?>" maxlength="255" required
                                value="<?= e($settings[$contactKey]) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Contact Page Content</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="login-page-content">
        <div class="panel-heading">
            <h2>Login Page Content</h2>
        </div>
        <p class="muted">Edit the visible login page words, labels, placeholders, buttons, navigation, and login
            messages.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="login_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($loginSettingKeys as $loginKey): ?>
                    <?php $isLoginLongText = in_array($loginKey, ['login_required_fields', 'login_password_minimum', 'login_password_mismatch', 'login_success', 'login_failed', 'login_connection_error'], true); ?>
                    <label><?= e(ucwords(str_replace(['login_', '_'], ['', ' '], $loginKey))) ?>
                        <?php if ($isLoginLongText): ?>
                            <textarea name="<?= e($loginKey) ?>" maxlength="255" rows="2"
                                required><?= e($settings[$loginKey]) ?></textarea>
                        <?php else: ?>
                            <input name="<?= e($loginKey) ?>" maxlength="255" required value="<?= e($settings[$loginKey]) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Login Page Content</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="forgot-password-content">
        <div class="panel-heading">
            <h2>Forgot Password Page Content</h2>
        </div>
        <p class="muted">Edit the visible recovery page text and administrator contact number.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="forgot_password_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($forgotPasswordSettingKeys as $forgotKey): ?>
                    <?php $isForgotLongText = in_array($forgotKey, ['forgot_subtitle'], true); ?>
                    <label><?= e(ucwords(str_replace(['forgot_', '_'], ['', ' '], $forgotKey))) ?>
                        <?php if ($isForgotLongText): ?>
                            <textarea name="<?= e($forgotKey) ?>" maxlength="255" rows="2"
                                required><?= e($settings[$forgotKey]) ?></textarea>
                        <?php else: ?>
                            <input name="<?= e($forgotKey) ?>" maxlength="255" required value="<?= e($settings[$forgotKey]) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Forgot Password Content</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="system-configuration">
        <div class="panel-heading">
            <h2>System Configuration</h2>
        </div>

        <div class="registrar-call-banner" aria-label="Registrar hotline">
            <div class="registrar-call-content">
                <div class="registrar-call-copy-wrap">
                    <div class="registrar-call-header-wrap">
                        <span class="registrar-call-badge"><i class="fa-solid fa-phone-volume" aria-hidden="true"></i>
                            Registrar
                            Hotline</span>
                    </div>

                    <div class="registrar-call-copy">
                        <h3>Need registrar support?</h3>
                        <p>Call the registrar office for registration, student verification, and placement updates.</p>
                    </div>
                </div>

                <?php $systemRegistrarPhone = trim((string) ($settings['contact_office_1_phone'] ?? '+251 91 234 5678')); ?>
                <?php $systemRegistrarPhoneHref = 'tel:' . preg_replace('/[^0-9+]/', '', $systemRegistrarPhone); ?>
                <a class="registrar-call-button" href="<?= e($systemRegistrarPhoneHref) ?>"
                    aria-label="Call the registrar office at <?= e($systemRegistrarPhone) ?>">
                    <span class="registrar-call-icon"><i class="fa-solid fa-phone" aria-hidden="true"></i></span>
                    <span class="registrar-call-text">
                        <small>Call Registrar</small>
                        <strong><?= e($systemRegistrarPhone) ?></strong>
                    </span>
                </a>
            </div>
        </div>

        <form method="post" class="settings-form">
            <?= csrfField() ?>
            <div class="settings-grid">
                <label>System name<input name="system_name" maxlength="255" required
                        value="<?= e($settings['system_name']) ?>"></label>
                <label>University name<input name="university_name" maxlength="255" required
                        value="<?= e($settings['university_name']) ?>"></label>
                <label>Academic year<input name="academic_year" maxlength="255"
                        value="<?= e($settings['academic_year']) ?>"></label>
                <label>Placement status<select name="placement_status">
                        <option <?= ($settings['placement_status'] ?? '') === 'Open' ? 'selected' : '' ?>>Open</option>
                        <option <?= ($settings['placement_status'] ?? '') === 'Closed' ? 'selected' : '' ?>>Closed</option>
                    </select></label>
                <label>Student selection status<select name="student_selection_status">
                        <option <?= ($settings['student_selection_status'] ?? '') === 'Open' ? 'selected' : '' ?>>Open
                        </option>
                        <option <?= ($settings['student_selection_status'] ?? '') === 'Closed' ? 'selected' : '' ?>>Closed
                        </option>
                    </select></label>
                <label class="checkbox-field">
                    <span>Maintenance mode</span>
                    <input type="checkbox" name="maintenance_mode" value="1" <?= ($settings['maintenance_mode'] ?? '0') === '1' ? 'checked' : '' ?>>
                </label>
            </div>
            <div class="form-actions"><button class="button primary" type="submit">Save settings</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="homepage-content">
        <div class="panel-heading">
            <h2>Homepage Content</h2>
        </div>
        <p class="muted">Edit the public homepage text. Changes appear immediately on the public
            home page.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="homepage_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <label>Hero title line 1<input name="home_title_line_1" maxlength="255" required
                        value="<?= e($settings['home_title_line_1']) ?>"></label>
                <label>Hero title line 2<input name="home_title_line_2" maxlength="255" required
                        value="<?= e($settings['home_title_line_2']) ?>"></label>
                <label>Hero eyebrow<input name="home_hero_eyebrow" maxlength="255" required
                        value="<?= e($settings['home_hero_eyebrow']) ?>"></label>
                <label class="full-width">Hero subtitle<textarea name="home_title_subtitle" maxlength="2000" rows="2"
                        required><?= e($settings['home_title_subtitle']) ?></textarea></label>
                <label>About section label<input name="home_about_kicker" maxlength="255" required
                        value="<?= e($settings['home_about_kicker']) ?>"></label>
                <label>About section title<input name="home_about_title" maxlength="255" required
                        value="<?= e($settings['home_about_title']) ?>"></label>
                <label class="full-width">About section text<textarea name="home_about_text" maxlength="2000" rows="3"
                        required><?= e($settings['home_about_text']) ?></textarea></label>
                <label>Feature 1<input name="home_feature_1" maxlength="255" required
                        value="<?= e($settings['home_feature_1']) ?>"></label>
                <label>Feature 2<input name="home_feature_2" maxlength="255" required
                        value="<?= e($settings['home_feature_2']) ?>"></label>
                <label>Feature 3<input name="home_feature_3" maxlength="255" required
                        value="<?= e($settings['home_feature_3']) ?>"></label>
                <label>Get Started title<input name="home_get_started_title" maxlength="255" required
                        value="<?= e($settings['home_get_started_title']) ?>"></label>
                <label>Step 1 label<input name="home_get_started_step_1_label" maxlength="255" required
                        value="<?= e($settings['home_get_started_step_1_label']) ?>"></label>
                <label class="full-width">Step 1 text<textarea name="home_get_started_step_1_text" maxlength="2000"
                        rows="2" required><?= e($settings['home_get_started_step_1_text']) ?></textarea></label>
                <label>Step 2 label<input name="home_get_started_step_2_label" maxlength="255" required
                        value="<?= e($settings['home_get_started_step_2_label']) ?>"></label>
                <label class="full-width">Step 2 text<textarea name="home_get_started_step_2_text" maxlength="2000"
                        rows="2" required><?= e($settings['home_get_started_step_2_text']) ?></textarea></label>
                <label>Step 3 label<input name="home_get_started_step_3_label" maxlength="255" required
                        value="<?= e($settings['home_get_started_step_3_label']) ?>"></label>
                <label class="full-width">Step 3 text<textarea name="home_get_started_step_3_text" maxlength="2000"
                        rows="2" required><?= e($settings['home_get_started_step_3_text']) ?></textarea></label>
                <label>Departments button text<input name="home_explore_label" maxlength="255" required
                        value="<?= e($settings['home_explore_label']) ?>"></label>
                <label>Login button text<input name="home_login_label" maxlength="255" required
                        value="<?= e($settings['home_login_label']) ?>"></label>
                <label>Explore button destination<input name="home_explore_url" maxlength="255" required
                        value="<?= e($settings['home_explore_url']) ?>"></label>
                <label>Login button destination<input name="home_login_url" maxlength="255" required
                        value="<?= e($settings['home_login_url']) ?>"></label>
                <?php foreach ([
                    ['home', 'Home'],
                    ['guide', 'User Guide'],
                    ['announcements', 'Announcements'],
                    ['faq', 'FAQ'],
                    ['contact', 'Contact Us'],
                    ['login', 'Login'],
                ] as [$navKey, $navLabel]): ?>
                    <div class="nav-setting-card">
                        <label><?= e($navLabel) ?> button text<input name="home_nav_<?= e($navKey) ?>" maxlength="255"
                                required value="<?= e($settings['home_nav_' . $navKey]) ?>"></label>
                        <label>Button destination<input name="home_nav_<?= e($navKey) ?>_url" maxlength="255" required
                                value="<?= e($settings['home_nav_' . $navKey . '_url']) ?>"></label>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save homepage</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="department-intro-content">
        <div class="panel-heading">
            <h2>Colleges &amp; Departments Intro</h2>
        </div>
        <p class="muted">Edit the descriptive text shown above the college and department cards on the public colleges
            page.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="department_intro_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($departmentIntroSettingKeys as $departmentIntroKey): ?>
                    <label><?= e(ucwords(str_replace(['department_', '_'], ['', ' '], $departmentIntroKey))) ?>
                        <?php if ($departmentIntroKey === 'department_intro_text'): ?>
                            <textarea name="<?= e($departmentIntroKey) ?>" rows="6" maxlength="2000"
                                required><?= e($settings[$departmentIntroKey]) ?></textarea>
                        <?php else: ?>
                            <input name="<?= e($departmentIntroKey) ?>" maxlength="255" required
                                value="<?= e($settings[$departmentIntroKey]) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Intro Text</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="user-guide-content">
        <div class="panel-heading">
            <h2>User Guide Content</h2>
        </div>
        <p class="muted">Edit the words and sentences shown on the public User Guide page.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="guide_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($guideSettingKeys as $guideKey): ?>
                    <label><?= e(ucwords(str_replace(['guide_', '_'], ['', ' '], $guideKey))) ?><textarea
                            name="<?= e($guideKey) ?>" maxlength="255"
                            rows="<?= str_ends_with($guideKey, '_text') ? '3' : '1' ?>"
                            required><?= e($settings[$guideKey]) ?></textarea></label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save User Guide</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="announcement-content">
        <div class="panel-heading">
            <h2>Announcements Page Content</h2>
        </div>
        <p class="muted">Edit the words and sentences shown on the public Announcements page. Changes appear after
            refreshing that page.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="announcement_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($announcementSettingKeys as $announcementKey): ?>
                    <?php $isLongAnnouncementText = in_array($announcementKey, [
                        'announcement_subtitle',
                        'announcement_search_placeholder',
                        'announcement_search_aria',
                        'announcement_cohort_aria',
                        'announcement_footer',
                        'announcement_no_recent',
                        'announcement_no_reminder',
                        'announcement_from_admin',
                        'announcement_view_attachment',
                        'announcement_unable_to_load',
                        'announcement_please_try_again',
                        'announcement_no_found',
                        'announcement_try_filter',
                    ], true); ?>
                    <label><?= e(ucwords(str_replace(['announcement_', '_'], ['', ' '], $announcementKey))) ?>
                        <?php if ($isLongAnnouncementText): ?>
                            <textarea name="<?= e($announcementKey) ?>" maxlength="255" rows="2"
                                required><?= e($settings[$announcementKey]) ?></textarea>
                        <?php else: ?>
                            <input name="<?= e($announcementKey) ?>" maxlength="255" required
                                value="<?= e($settings[$announcementKey]) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Announcements Content</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="faq-content">
        <div class="panel-heading">
            <h2>FAQ Page Content</h2>
        </div>
        <p class="muted">Edit the words, search placeholder, category labels, and the visible FAQ questions and answers
            shown publicly.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="faq_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($faqSettingKeys as $faqKey): ?>
                    <?php $isFaqLongText = in_array($faqKey, ['faq_subtitle', 'faq_calculator_description', 'faq_calculator_first_semester_note', 'faq_calculator_other_first_year_note', 'faq_calculator_esslce_note', 'faq_calculator_remedial_note', 'faq_calculator_coc_note', 'faq_panel_description', 'faq_empty_message', 'faq_answer_1', 'faq_answer_2', 'faq_answer_3', 'faq_answer_4', 'faq_answer_5', 'faq_answer_6', 'faq_answer_7', 'faq_answer_8', 'faq_answer_9', 'faq_answer_10', 'faq_answer_11', 'faq_answer_12', 'faq_answer_13', 'faq_answer_14', 'faq_answer_15', 'faq_answer_16', 'faq_answer_17', 'faq_answer_18', 'faq_answer_19'], true); ?>
                    <label><?= e(ucwords(str_replace(['faq_', '_'], ['', ' '], $faqKey))) ?>
                        <?php if ($isFaqLongText): ?>
                            <textarea name="<?= e($faqKey) ?>" maxlength="2000" rows="3"
                                required><?= e($settings[$faqKey]) ?></textarea>
                        <?php else: ?>
                            <input name="<?= e($faqKey) ?>" maxlength="255" required value="<?= e($settings[$faqKey]) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save FAQ Content</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="all-dashboards">
        <div class="panel-heading">
            <h2>All Dashboards</h2>
        </div>
        <p class="muted">Edit the shared dashboard names and copyright text. The changes appear on every role dashboard.
        </p>
        <form method="post" class="settings-form">
            <input type="hidden" name="dashboard_content" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($dashboardSettingKeys as $dashboardKey): ?>
                    <?php if ($dashboardKey === 'dashboard_footer_text')
                        continue; ?>
                    <label><?= e(ucwords(str_replace(['dashboard_', '_'], ['', ' '], $dashboardKey))) ?><input
                            name="<?= e($dashboardKey) ?>" maxlength="255" required
                            value="<?= e($settings[$dashboardKey]) ?>"></label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save All Dashboards</button></div>
        </form>
        <form method="post" class="settings-form" enctype="multipart/form-data">
            <input type="hidden" name="profile_action" value="upload_site_logo">
            <?= csrfField() ?>
            <div class="settings-grid">
                <label>Header/Navbar and footer logo image
                    <input type="file" name="site_logo" accept="image/png,image/jpeg,.jfif,image/webp" required>
                    <small>PNG, JPG/JFIF, or WebP. Maximum 2MB.</small>
                </label>
                <div class="footer-logo-preview">
                    <span>Current shared logo</span>
                    <img src="<?= e(getDashboardLogoUrl()) ?>" alt="Current header and footer logo preview">
                </div>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i class="fa-solid fa-upload"></i>
                    Upload Logo</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="admin-dashboard-text">
        <div class="panel-heading">
            <h2>Admin Dashboard Text</h2>
        </div>
        <p class="muted">Edit only the words and sentences shown on the admin dashboard. Numbers and system actions are
            not changed.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="admin_dashboard_text" value="1">
            <?= csrfField() ?>
            <div class="settings-grid">
                <?php foreach ($adminDashboardTextKeys as $adminDashboardKey): ?>
                    <label><?= e(ucwords(str_replace(['admin_dashboard_', '_'], ['', ' '], $adminDashboardKey))) ?><?php if (str_ends_with($adminDashboardKey, '_text')): ?><textarea
                                name="<?= e($adminDashboardKey) ?>" maxlength="255" rows="2"
                                required><?= e($settings[$adminDashboardKey]) ?></textarea><?php else: ?><input
                                name="<?= e($adminDashboardKey) ?>" maxlength="255" required
                                value="<?= e($settings[$adminDashboardKey]) ?>"><?php endif; ?></label>
                <?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Admin Dashboard Text</button></div>
        </form>
    </section>

    <section class="panel form-panel settings-panel" id="dashboard-navigation">
        <div class="panel-heading">
            <h2>Sidebar Buttons</h2>
        </div>
        <p class="muted">Edit the visible sidebar button text and destination for every dashboard. Changes appear after
            refresh.</p>
        <form method="post" class="settings-form">
            <input type="hidden" name="dashboard_navigation_content" value="1">
            <?= csrfField() ?>
            <?php foreach ($dashboardNavigationRoles as $role => $roleLabel): ?>
                <div class="navigation-editor-group">
                    <h3><?= e($roleLabel) ?></h3>
                    <div class="settings-grid">
                        <?php foreach (dashboardNavigationDefinitions()[$role] as [$key, $defaultLabel, $defaultHref, $icon]):
                            $labelKey = "dashboard_{$role}_nav_{$key}_label";
                            $urlKey = "dashboard_{$role}_nav_{$key}_url";
                            ?>
                            <div class="nav-setting-card">
                                <label><?= e($defaultLabel) ?> button text<input name="<?= e($labelKey) ?>" maxlength="255"
                                        required value="<?= e($settings[$labelKey] ?? $defaultLabel) ?>"></label>
                                <label>Button destination<input name="<?= e($urlKey) ?>" maxlength="255" required
                                        value="<?= e($settings[$urlKey] ?? $defaultHref) ?>"></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="form-actions"><button class="button primary" type="submit"><i
                        class="fa-solid fa-floppy-disk"></i> Save Sidebar Buttons</button></div>
        </form>
    </section>

</div>
<script>
    (() => {
        const quickLinks = [...document.querySelectorAll('[data-settings-target]')];
        const panels = [...document.querySelectorAll('#settings-panels > section')];

        const showPanel = (targetId, updateHash = false) => {
            const target = document.getElementById(targetId) || document.getElementById('profile-account-settings');
            panels.forEach(panel => {
                const isActive = panel === target;
                panel.hidden = !isActive;
                panel.setAttribute('aria-hidden', String(!isActive));
            });
            quickLinks.forEach(link => {
                const isActive = link.dataset.settingsTarget === target.id;
                link.classList.toggle('is-active', isActive);
                link.setAttribute('aria-selected', String(isActive));
            });
            if (updateHash) history.replaceState(null, '', `#${target.id}`);
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        };

        quickLinks.forEach(link => link.addEventListener('click', event => {
            event.preventDefault();
            showPanel(link.dataset.settingsTarget, true);
        }));

        window.addEventListener('hashchange', () => showPanel(window.location.hash.slice(1)));
        showPanel(window.location.hash.slice(1) || 'profile-account-settings');
    })();

    (() => { const form = document.getElementById('adminProfilePhotoForm'), input = document.getElementById('adminProfilePhotoInput'), preview = document.getElementById('adminProfilePreview'), fileName = document.getElementById('adminProfileFileName'); if (!form || !input || !preview || !fileName) return; input.addEventListener('change', () => { const file = input.files[0]; if (!file) return; if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024) { alert(file.size > 2 * 1024 * 1024 ? 'Image size must not exceed 2MB.' : 'Invalid image type.'); input.value = ''; fileName.textContent = 'No file chosen'; return; } fileName.textContent = file.name; preview.src = URL.createObjectURL(file); }); })();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>