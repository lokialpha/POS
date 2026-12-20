<?php

namespace App\Support;

final class Secret
{
    public static function read(?string $file, ?string $fallback = null): string
    {
        if (is_string($file) && $file !== '' && is_readable($file)) {
            return trim((string) file_get_contents($file));
        }

        return (string) ($fallback ?? '');
    }
}
