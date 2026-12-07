<?php

declare(strict_types=1);

namespace WorkLog\Accessibility;

use WorkLog\System\CommandRunner;

/**
 * Closes GNOME Settings as soon as its "Add User" dialog is opened.
 */
final readonly class AddUserDialogGuard
{
    private const SETTINGS_WINDOW = [
        ['role' => 'window', 'name' => 'Settings'],
    ];

    public function __construct(private AccessibilityBus $bus, private CommandRunner $shell)
    {
    }

    public function closeIfOpen(int $processId): void
    {
        $application = $this->findApplication($processId);
        if ($application === null) {
            return;
        }

        $window = $this->findWindow($application);
        if ($window === null) {
            return;
        }

        if ($this->containsAddUserDialog($window, self::SETTINGS_WINDOW)) {
            $this->shell->run('kill ' . escapeshellarg((string) $processId));
        }
    }

    private function findApplication(int $processId): ?AccessibleNode
    {
        foreach ($this->bus->root()->children() as $application) {
            if ($application->processId() === $processId) {
                return $application;
            }
        }

        return null;
    }

    private function findWindow(AccessibleNode $application): ?AccessibleNode
    {
        foreach ($application->children() as $child) {
            if (in_array($child->roleName(), ['window', 'frame'], true)) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Walks the visible elements below the node. Named elements have to follow $expectedPath;
     * past its end only unnamed containers are entered, until a group named "Add User" shows up.
     *
     * @param list<array{role: string, name: string}> $expectedPath
     */
    private function containsAddUserDialog(AccessibleNode $node, array $expectedPath): bool
    {
        if (!$node->isVisible()) {
            return false;
        }

        $name = $node->name();
        $role = $node->roleName() ?? 'unknown';

        if ($name !== '') {
            if ($role === 'group' && $name === 'Add User') {
                return true;
            }

            $expected = array_shift($expectedPath);
            if ($expected === null || $expected['role'] !== $role || $expected['name'] !== $name) {
                return false;
            }
        }

        foreach ($node->children() as $child) {
            if ($this->containsAddUserDialog($child, $expectedPath)) {
                return true;
            }
        }

        return false;
    }
}
