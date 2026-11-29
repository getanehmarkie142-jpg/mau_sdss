<?php
declare(strict_types=1);

function dashboardNavigationDefinitions(): array
{
    return [
        'admin' => [
            ['dashboard', 'Dashboard', 'dashboard.php', 'fa-chart-pie'],
            ['students', 'Manage Students', 'students.php', 'fa-user-graduate'],
            ['colleges', 'Colleges', 'colleges.php', 'fa-school'],
            ['departments', 'Departments', 'departments.php', 'fa-building-columns'],
            ['users', 'Users', 'users.php', 'fa-users'],
            ['reports', 'Reports', 'reports.php', 'fa-chart-column'],
            ['settings', 'System Settings', 'settings.php', 'fa-sliders'],
        ],
        'registrar' => [
            ['dashboard', 'Dashboard', 'dashboard.php', 'fa-table'],
            ['upload_student_file', 'Upload Student File', 'upload_student_file.php', 'fa-file-arrow-up'],
            ['run_placement', 'Run Placement', 'run_placement.php?select_stream=1', 'fa-gear'],
            ['department_capacity', 'View Department Capacity', 'department_capacity.php', 'fa-chart-column'],
            ['placement_rules', 'Placement Rules', 'placement_rules.php', 'fa-gavel'],
            ['choice_settings', 'Choice Settings', 'choice_settings.php', 'fa-calendar-days'],
            ['choices', 'Student Choices', 'choices.php', 'fa-list-check'],
            ['verify_students', 'Verify Students', 'verify_students.php', 'fa-user-check'],
            ['appeals', 'Receive Appeal', 'appeals.php', 'fa-inbox'],
            ['manage_students', 'Manage Students', 'manage_students.php', 'fa-users'],
            ['reports', 'Reports', 'reports.php', 'fa-file-lines'],
            ['profile', 'Account Settings', 'profile.php', 'fa-user-gear'],
        ],
        'department_head' => [
            ['dashboard', 'Dashboard', 'dashboard.php', 'fa-house'],
            ['students', 'View Students', 'students.php', 'fa-users'],
            ['capacity', 'Manage Capacity', 'capacity.php', 'fa-chart-column'],
            ['reports', 'Placement Reports', 'reports.php', 'fa-file-lines'],
            ['profile', 'Department Profile', 'profile.php', 'fa-building'],
            ['settings', 'Account Settings', 'settings.php', 'fa-gear'],
        ],
        'student' => [
            ['dashboard', 'Dashboard', 'dashboard.php', 'fa-table-columns'],
            ['profile', 'Profile', 'profile.php', 'fa-user'],
            ['department_selection', 'Department Selection', 'department_selection.php', 'fa-building-columns'],
            ['placement_result', 'Placement Result', 'placement_result.php', 'fa-chart-line'],
            ['appeal', 'Submit Appeal', 'appeal.php', 'fa-file-signature'],
            ['change_password', 'Change Password', 'change_password.php', 'fa-key'],
        ],
    ];
}

function getDashboardNavigation(PDO $pdo, string $role): array
{
    $definitions = dashboardNavigationDefinitions()[$role] ?? [];
    $settings = [];
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'dashboard_{$role}_nav_%'");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
            $settings[(string) $setting['setting_key']] = (string) $setting['setting_value'];
        }
    } catch (Throwable $exception) {
        error_log('Dashboard navigation settings load failed: ' . $exception->getMessage());
    }

    return array_map(static function (array $item) use ($settings, $role): array {
        [$key, $defaultLabel, $defaultHref, $icon] = $item;
        $href = $settings["dashboard_{$role}_nav_{$key}_url"] ?? $defaultHref;
        if ($role === 'registrar' && $key === 'run_placement' && !str_contains($href, 'select_stream=')) {
            $href .= str_contains($href, '?') ? '&select_stream=1' : '?select_stream=1';
        }

        return [
            $href,
            $settings["dashboard_{$role}_nav_{$key}_label"] ?? $defaultLabel,
            $icon,
            $key,
        ];
    }, $definitions);
}