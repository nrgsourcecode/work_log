<?php

declare(strict_types=1);

namespace WorkLog\Screenshots;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WorkLog\Config\SettingsFile;

/**
 * The screenshots page (public/screenshots.php): what is kept, and the limits, which it saves in settings.json.
 * Limits that would delete screenshots are only saved once you confirm, with how many and from when.
 *
 * The web server listens on 127.0.0.1 only, but any web page open in the browser can send it a form, and a domain
 * that resolves to 127.0.0.1 can load it. So it answers only to its own address, and saves only forms sent from
 * itself.
 */
final readonly class LimitsPage
{
    private const HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(private SettingsFile $settingsFile, private ScreenshotStore $store, private ScreenshotCamera $camera)
    {
    }

    /**
     * @param string $host the Host header
     * @param ?string $origin the Origin header
     * @param int $port the port the server listens on
     * @param array<string, mixed> $form the posted fields
     * @param array<string, mixed> $query
     * @param float $now seconds since the epoch
     * @return array{int, array<string, string>, string} the status code, the headers and the body
     */
    public function handle(string $method, string $host, ?string $origin, int $port, array $form, array $query, float $now): array
    {
        if (!in_array(strtolower($host), ["127.0.0.1:$port", "localhost:$port"], true)) {
            return [403, ['Content-Type' => 'text/plain; charset=utf-8'], "This page only answers at http://127.0.0.1:$port.\n"];
        }

        try {
            if ($method === 'POST') {
                if ($origin !== "http://$host") {
                    return [403, ['Content-Type' => 'text/plain; charset=utf-8'], "Not saved: the form was not sent from this page.\n"];
                }

                return $this->save($form, $now);
            }
            if ($method !== 'GET') {
                return [405, ['Allow' => 'GET, POST', 'Content-Type' => 'text/plain; charset=utf-8'], "Only GET and POST.\n"];
            }

            return [200, self::HEADERS, $this->overview($query)];
        } catch (Throwable $exception) {
            return [500, self::HEADERS, self::layout('<p class="problem">' . self::escape($exception->getMessage()) . '</p>')];
        }
    }

    /**
     * @param array<string, mixed> $form
     * @return array{int, array<string, string>, string}
     */
    private function save(array $form, float $now): array
    {
        $timezone = $this->settingsFile->load()->timezone();
        $limits = ScreenshotLimits::fromArray([
            'enabled' => isset($form['enabled']),
            'intervalMinutes' => $form['intervalMinutes'] ?? null,
            'keepMonths' => $form['keepMonths'] ?? null,
            'maxGigabytes' => $form['maxGigabytes'] ?? null,
        ]);

        $wouldDelete = $this->store->prune($limits, $now, $timezone, true);
        if ($wouldDelete['count'] > 0 && ($form['confirm'] ?? '') !== '1') {
            return [200, self::HEADERS, $this->confirmation($limits, $wouldDelete, $timezone)];
        }

        $this->settingsFile->update('screenshots', $limits->toArray());
        $deleted = $this->store->prune($limits, $now, $timezone);

        return [303, ['Location' => '/screenshots.php?saved=1&deleted=' . $deleted['count']] + self::HEADERS, ''];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function overview(array $query): string
    {
        $settings = $this->settingsFile->load();
        $limits = $settings->screenshotLimits();
        $timezone = $settings->timezone();
        $usage = $this->store->usage();

        $message = '';
        if (isset($query['saved'])) {
            $deleted = (int) ($query['deleted'] ?? 0);
            $message = '<p class="saved">Saved. The tracker uses the new limits within seconds'
                . ($deleted > 0 ? sprintf('; %d screenshot%s deleted, their hashes kept', $deleted, $deleted === 1 ? '' : 's') : '') . '.</p>';
        }

        if (!$limits->enabled) {
            $state = 'Off: no screenshots are taken. The limits still apply to the ones kept.';
        } elseif (!$this->camera->available()) {
            $state = '<span class="problem">On, but the GNOME Shell extension is not running, so none are taken. Install it with <code>bash setup/install-screenshot-extension.sh</code>, then log out and back in.</span>';
        } else {
            $state = sprintf('On: one of the focused window at a random moment in every %d minutes, unless you are idle, the screen is locked, or the window is incognito.', $limits->intervalMinutes);
        }

        $share = $limits->maxBytes() > 0 ? min(100.0, 100 * $usage['bytes'] / $limits->maxBytes()) : 0.0;
        $kept = $usage['count'] === 0
            ? '<p>None kept yet.</p>'
            : sprintf(
                '<p>%d kept, %s of %s; the oldest from %s, the newest from %s.</p><div class="bar"><div style="width: %.1f%%"></div></div>',
                $usage['count'],
                self::size($usage['bytes']),
                self::size($limits->maxBytes()),
                self::time($usage['oldest'], $timezone),
                self::time($usage['newest'], $timezone),
                $share,
            );
        if ($usage['deleted'] > 0) {
            $kept .= sprintf('<p class="muted">%d deleted by the limits so far; their hashes are kept.</p>', $usage['deleted']);
        }

        $body = $message . '<p>' . $state . '</p>' . $kept
            . '<p class="muted">In <code>' . self::escape($this->store->directory()) . '</code>, which only you can read, as lossless WebP.</p>'
            . $this->form($limits);

        return self::layout($body);
    }

    private function form(ScreenshotLimits $limits, string $hidden = '', string $button = 'Save'): string
    {
        return sprintf(
            <<<'HTML'
                <form method="post" action="/screenshots.php">
                    %s
                    <label class="check"><input type="checkbox" name="enabled" value="1"%s> Take screenshots</label>
                    <label>One at a random moment in every <input type="number" name="intervalMinutes" value="%d" min="%d" max="%d" step="1"> minutes</label>
                    <label>Keep them for <input type="number" name="keepMonths" value="%d" min="%d" max="%d" step="1"> months</label>
                    <label>Keep at most <input type="number" name="maxGigabytes" value="%s" min="%s" max="%s" step="0.1"> GB, deleting the oldest first</label>
                    <button type="submit">%s</button>
                </form>
                <p class="muted">Limits that would delete screenshots ask first. A deleted screenshot's hash stays, so it still shows that one was taken, and what it was.</p>
                HTML,
            $hidden,
            $limits->enabled ? ' checked' : '',
            $limits->intervalMinutes,
            ScreenshotLimits::MIN_INTERVAL_MINUTES,
            ScreenshotLimits::MAX_INTERVAL_MINUTES,
            $limits->keepMonths,
            ScreenshotLimits::MIN_KEEP_MONTHS,
            ScreenshotLimits::MAX_KEEP_MONTHS,
            self::number($limits->maxGigabytes),
            self::number(ScreenshotLimits::MIN_GIGABYTES),
            self::number(ScreenshotLimits::MAX_GIGABYTES),
            $button,
        );
    }

    /**
     * @param array{count: int, bytes: int, from: ?float, to: ?float} $wouldDelete
     */
    private function confirmation(ScreenshotLimits $limits, array $wouldDelete, string $timezone): string
    {
        $count = $wouldDelete['count'];

        return self::layout(
            sprintf(
                '<p class="problem">These limits delete %d screenshot%s (%s), taken from %s to %s. Their hashes stay; the images cannot be brought back.</p>',
                $count,
                $count === 1 ? '' : 's',
                self::size($wouldDelete['bytes']),
                self::time($wouldDelete['from'], $timezone),
                self::time($wouldDelete['to'], $timezone),
            )
            . $this->form($limits, '<input type="hidden" name="confirm" value="1">', 'Delete them and save')
            . '<p><a href="/screenshots.php">Back, without saving</a></p>'
        );
    }

    private static function layout(string $body): string
    {
        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <title>Screenshots - Work log</title>
            <style>
                :root { color-scheme: light dark; --muted: #6b6b6b; --accent: #3584e4; --problem: #c01c28; --saved: #26a269; }
                @media (prefers-color-scheme: dark) { :root { --muted: #a0a0a0; --problem: #ff7b7b; --saved: #57e389; } }
                body { font: 15px/1.5 system-ui, sans-serif; max-width: 40rem; margin: 2.5rem auto; padding: 0 1rem; }
                h1 { font-size: 1.5rem; margin-bottom: 1.5rem; }
                form { display: grid; gap: .75rem; margin: 1.5rem 0 .5rem; }
                input[type=number] { width: 5rem; font: inherit; padding: .15rem .3rem; }
                button { justify-self: start; font: inherit; padding: .4rem 1rem; border: 0; border-radius: .4rem; background: var(--accent); color: #fff; cursor: pointer; }
                .bar { height: .5rem; border-radius: .25rem; background: color-mix(in srgb, var(--muted) 25%, transparent); overflow: hidden; }
                .bar div { height: 100%; background: var(--accent); }
                .muted { color: var(--muted); font-size: .9rem; }
                .problem { color: var(--problem); }
                .saved { color: var(--saved); }
                code { font-size: .9em; }
            </style>
            </head>
            <body>
            <h1>Screenshots</h1>
            {$body}
            </body>
            </html>
            HTML;
    }

    private static function time(?float $timestamp, string $timezone): string
    {
        if ($timestamp === null) {
            return '-';
        }

        return (new DateTimeImmutable('@' . (int) $timestamp))->setTimezone(new DateTimeZone($timezone))->format('D Y-m-d H:i');
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_000_000_000 => sprintf('%.2f GB', $bytes / 1_000_000_000),
            $bytes >= 1_000_000 => sprintf('%.1f MB', $bytes / 1_000_000),
            default => sprintf('%d KB', (int) ceil($bytes / 1000)),
        };
    }

    private static function number(float $value): string
    {
        return $value === floor($value) ? (string) (int) $value : sprintf('%.1f', $value);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
