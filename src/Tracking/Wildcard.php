<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

/**
 * Pattern matching where a "*" is only special as the first or the last character.
 */
final class Wildcard
{
    public static function matches(?string $value, ?string $pattern): bool
    {
        if ($pattern === null || $pattern === '') {
            return true;
        }

        if ($value === null) {
            return false;
        }

        $anchoredLeft = !str_starts_with($pattern, '*');
        if (!$anchoredLeft) {
            $pattern = substr($pattern, 1);
        }

        $anchoredRight = !str_ends_with($pattern, '*');
        if (!$anchoredRight) {
            $pattern = substr($pattern, 0, -1);
        }

        if (!$anchoredLeft && !$anchoredRight) {
            return str_contains($value, $pattern);
        }

        return (!$anchoredLeft || str_starts_with($value, $pattern))
            && (!$anchoredRight || str_ends_with($value, $pattern));
    }
}
