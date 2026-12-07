<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

final class WindowTitle
{
    private const MAX_LENGTH = 512;
    private const UNSAVED_MARKERS = ['●', '*'];

    public static function normalize(string $title): string
    {
        $firstLetter = mb_substr($title, 0, 1);
        $title = mb_substr($title, 0, self::MAX_LENGTH);

        if (in_array($firstLetter, self::UNSAVED_MARKERS, true)) {
            $title = trim(mb_substr($title, 1));
        }

        return $title;
    }
}
