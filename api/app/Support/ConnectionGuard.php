<?php

namespace App\Support;

use RuntimeException;

final class ConnectionGuard
{
    public static function assertAllowed(string $role, string $connection): void
    {
        $allowed = match ($role) {
            'tenant' => ['pgsql', 'sqlite'],
            'login' => ['pgsql_login', 'sqlite'],
            'platform' => ['pgsql_platform', 'sqlite'],
            'migrate' => ['pgsql_migrator', 'sqlite'],
            default => [],
        };

        if (! in_array($connection, $allowed, true)) {
            throw new RuntimeException('This service cannot use the '.$connection.' database connection.');
        }
    }
}
