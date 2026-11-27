<?php

namespace App\Support;

final class AdminPasswordReset
{
    public static function cacheKey(string $token): string
    {
        return 'admin_reset:'.hash('sha256', $token);
    }
}
