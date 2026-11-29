<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$settings = [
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
];

try {
    $stmt = getPDO()->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'login_%'");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string) $row['setting_key'];
        if (array_key_exists($key, $settings))
            $settings[$key] = (string) $row['setting_value'];
    }
    $settings['login_footer_text'] = 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science';
    echo json_encode(['success' => true, 'settings' => $settings], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'settings' => $settings], JSON_UNESCAPED_UNICODE);
}
