<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

/**
 * One way of blocking sites. Every enforcer is given the whole list on every check, and makes
 * sure that exactly that list is blocked - restoring the block if it was changed by hand.
 */
interface BlockEnforcer
{
    public function enforce(Blocklist $blocklist): void;
}
