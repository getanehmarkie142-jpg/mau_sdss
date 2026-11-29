<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';

function requireValidCsrf(): void
{
    if (!verifyCsrfToken()) {
        http_response_code(419);
        exit('Invalid request token. Please refresh the page.');
    }
}