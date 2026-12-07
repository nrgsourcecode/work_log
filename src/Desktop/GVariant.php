<?php

declare(strict_types=1);

namespace WorkLog\Desktop;

/**
 * Reads values out of the GVariant text that `gdbus call` prints.
 */
final class GVariant
{
    private const CONTROL_CHARACTERS = [
        'a' => "\x07",
        'b' => "\x08",
        'f' => "\f",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'v' => "\v",
    ];

    public static function firstString(string $raw): ?string
    {
        if (!preg_match('/([\'"])((?:\\\\.|(?!\1)[^\\\\])*)\1/s', $raw, $match)) {
            return null;
        }

        return self::unescape($match[2]);
    }

    public static function unescape(string $text): string
    {
        return preg_replace_callback(
            '/\\\\(u[0-9a-fA-F]{4}|U[0-9a-fA-F]{8}|.)/s',
            static function (array $match): string {
                $escape = $match[1];
                if (strlen($escape) > 1) {
                    return (string) mb_chr((int) hexdec(substr($escape, 1)), 'UTF-8');
                }

                return self::CONTROL_CHARACTERS[$escape] ?? $escape;
            },
            $text
        ) ?? $text;
    }

    /**
     * @return list<int>
     */
    public static function integers(string $raw): array
    {
        $withoutTypeNames = (string) preg_replace('/\b(?:byte|u?int(?:16|32|64))\b/', '', $raw);
        preg_match_all('/\d+/', $withoutTypeNames, $matches);

        return array_map('intval', $matches[0]);
    }
}
