<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

/**
 * The tab the Chrome extension last reported. Both values come from one request, so they always
 * describe the same page. Both are null while an incognito window has the focus.
 */
final readonly class TabState
{
    /**
     * @param float|null $sentAt when the extension sent the report, in seconds since the epoch; null from
     *                           a version of the extension older than the timestamp
     */
    public function __construct(public ?string $url, public ?string $title, public ?float $sentAt = null)
    {
    }

    public static function fromJson(string $json): ?self
    {
        $data = json_decode($json, true);
        if ($data === null && json_last_error() === JSON_ERROR_UTF16) {
            // A title cut in the middle of an emoji: JSON.stringify sends the half that is left as a lone \ud83d,
            // which PHP refuses as a whole. Version 1.4 of the extension repairs it before sending.
            $data = json_decode(self::replaceLoneSurrogates($json), true);
        }
        if (!is_array($data)) {
            return null;
        }

        $url = $data['url'] ?? null;
        $title = $data['title'] ?? null;
        $sentAt = $data['sentAt'] ?? null;

        if (($url !== null && !is_string($url)) || ($title !== null && !is_string($title))) {
            return null;
        }

        if ($sentAt !== null && !is_int($sentAt) && !is_float($sentAt)) {
            return null;
        }

        return new self($url, $title, $sentAt === null ? null : (float) $sentAt);
    }

    /**
     * Replaces each \u escape of half a UTF-16 pair with � (�), as JavaScript's toWellFormed() does. Whole pairs
     * are kept, and so is a "\u" that is only text after an escaped backslash.
     */
    private static function replaceLoneSurrogates(string $json): string
    {
        return (string) preg_replace_callback(
            '/(?<!\\\\)((?:\\\\\\\\)*)(\\\\u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|\\\\u[dD][89a-fA-F][0-9a-fA-F]{2})/',
            static fn (array $match): string => $match[1] . (strlen($match[2]) === 12 ? $match[2] : '�'),
            $json
        );
    }

    public function toJson(): string
    {
        return json_encode(
            ['url' => $this->url, 'title' => $this->title, 'sentAt' => $this->sentAt],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }
}
