<?php

declare(strict_types=1);

namespace WorkLog\System;

interface CommandRunner
{
    public function run(string $command): CommandResult;
}
