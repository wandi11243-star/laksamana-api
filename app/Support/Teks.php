<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Teks — the ONE trim-to-string helper for this API.
 *
 * The same three-line `s()` copy lived in ~38 services and controllers;
 * request-flow work deduplicates it here first so later semantic fixes
 * land in one place. Arrays and objects become `''` (they are never
 * meaningful scalar input), everything else is trimmed.
 */
final class Teks
{
    public static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }
}
