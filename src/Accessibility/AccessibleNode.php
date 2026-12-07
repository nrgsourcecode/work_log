<?php

declare(strict_types=1);

namespace WorkLog\Accessibility;

use Generator;
use WorkLog\Desktop\GVariant;

final readonly class AccessibleNode
{
    private const ACCESSIBLE = 'org.a11y.atspi.Accessible';
    private const PROPERTIES = 'org.freedesktop.DBus.Properties';
    private const STATE_VISIBLE = 30;

    public function __construct(
        private AccessibilityBus $bus,
        public string $busName,
        public string $objectPath,
    ) {
    }

    public function isVisible(): bool
    {
        $raw = $this->bus->call($this->busName, $this->objectPath, self::ACCESSIBLE, 'GetState');
        if ($raw === null) {
            return false;
        }

        $states = GVariant::integers($raw);

        return isset($states[0]) && ($states[0] & (1 << self::STATE_VISIBLE)) !== 0;
    }

    public function name(): string
    {
        $raw = $this->bus->call($this->busName, $this->objectPath, self::PROPERTIES, 'Get', self::ACCESSIBLE . ' Name');

        return trim($raw === null ? '' : GVariant::firstString($raw) ?? '');
    }

    public function roleName(): ?string
    {
        $raw = $this->bus->call($this->busName, $this->objectPath, self::ACCESSIBLE, 'GetRoleName');

        return $raw === null ? null : GVariant::firstString($raw);
    }

    public function processId(): ?int
    {
        return $this->bus->processIdOf($this->busName);
    }

    /**
     * @return Generator<int, self>
     */
    public function children(): Generator
    {
        $raw = $this->bus->call($this->busName, $this->objectPath, self::PROPERTIES, 'Get', self::ACCESSIBLE . ' ChildCount');
        if ($raw === null || !preg_match('/<(\d+)>/', $raw, $match)) {
            return;
        }

        $childCount = (int) $match[1];
        for ($index = 0; $index < $childCount; $index++) {
            $raw = $this->bus->call($this->busName, $this->objectPath, self::ACCESSIBLE, 'GetChildAtIndex', (string) $index);

            if ($raw !== null && preg_match("/['\"]([^'\"]*)['\"],\s*(?:objectpath\s+)?['\"]([^'\"]*)['\"]/", $raw, $match)) {
                yield new self($this->bus, $match[1], $match[2]);
            }
        }
    }
}
