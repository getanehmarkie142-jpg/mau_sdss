<?php
declare(strict_types=1);

function isValidUsername(string $username): bool
{
    return preg_match('/\A(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}\z/', $username) === 1;
}
