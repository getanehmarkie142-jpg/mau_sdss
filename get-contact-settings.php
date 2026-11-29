<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$defaults = [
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
    'home_nav_home' => 'Home',
    'home_nav_guide' => 'User Guide',
    'home_nav_announcements' => 'Announcements',
    'home_nav_faq' => 'FAQ',
    'home_nav_contact' => 'Contact Us',
    'home_nav_login' => 'Login',
];

try {
    $settings = $defaults;
    $stmt = getPDO()->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'contact_%' OR setting_key LIKE 'home_nav_%'");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string) $row['setting_key'];
        if (array_key_exists($key, $settings))
            $settings[$key] = (string) $row['setting_value'];
    }
    $settings['contact_footer_text'] = 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science';
    echo json_encode(['success' => true, 'settings' => $settings], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'settings' => $defaults], JSON_UNESCAPED_UNICODE);
}
