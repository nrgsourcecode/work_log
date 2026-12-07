<?php

declare(strict_types=1);

namespace WorkLog\Accessibility;

use WorkLog\Desktop\GVariant;
use WorkLog\System\CommandRunner;

final class AccessibilityBus
{
    private const REGISTRY_BUS_NAME = 'org.a11y.atspi.Registry';
    private const ROOT_OBJECT_PATH = '/org/a11y/atspi/accessible/root';

    private ?string $address = null;

    public function __construct(private readonly CommandRunner $shell)
    {
    }

    public function root(): AccessibleNode
    {
        return new AccessibleNode($this, self::REGISTRY_BUS_NAME, self::ROOT_OBJECT_PATH);
    }

    public function call(string $destination, string $objectPath, string $interface, string $method, string $arguments = ''): ?string
    {
        $address = $this->address();

        $command = sprintf(
            'gdbus call %s --dest %s --object-path %s --method %s.%s %s 2>/dev/null',
            $address !== null ? '--address ' . escapeshellarg($address) : '--session',
            escapeshellarg($destination),
            escapeshellarg($objectPath),
            escapeshellarg($interface),
            escapeshellarg($method),
            $arguments
        );

        $result = $this->shell->run($command);
        if (!$result->succeeded() || $result->lines === []) {
            return null;
        }

        return $result->output();
    }

    public function processIdOf(string $busName): ?int
    {
        $raw = $this->call(
            'org.freedesktop.DBus',
            '/org/freedesktop/DBus',
            'org.freedesktop.DBus',
            'GetConnectionUnixProcessID',
            escapeshellarg($busName)
        );

        return $raw === null ? null : GVariant::integers($raw)[0] ?? null;
    }

    private function address(): ?string
    {
        if ($this->address !== null) {
            return $this->address;
        }

        $result = $this->shell->run('gdbus call --session --dest org.a11y.Bus --object-path /org/a11y/bus --method org.a11y.Bus.GetAddress 2>/dev/null');
        if ($result->succeeded() && preg_match("/'([^']*)'/", $result->output(), $match)) {
            $this->address = $match[1];
        }

        return $this->address;
    }
}
