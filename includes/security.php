<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/session.php';

function csrfToken(): string
{
    return getCsrfToken();
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken(): bool
{
    return validateCsrfToken($_POST['csrf_token'] ?? null);
}