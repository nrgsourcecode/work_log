<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

/**
 * The tab the Chrome extension last reported. Both values come from one request, so they always
 * describe the same page. Both are null while an incognito window has the focus.
 */
final readonly class TabState
{
    public function __construct(public ?string $url, public ?string $title)
    {
    }

    public static function fromJson(string $json): ?self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        $url = $data['url'] ?? null;
        $title = $data['title'] ?? null;

        if (($url !== null && !is_string($url)) || ($title !== null && !is_string($title))) {
            return null;
        }

        return new self($url, $title);
    }

    public function toJson(): string
    {
        return json_encode(['url' => $this->url, 'title' => $this->title], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
