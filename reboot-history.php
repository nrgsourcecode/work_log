<?php

declare(strict_types=1);

// php reboot-history.php [--check]
// --check also compares every row with the system log, which takes about a second; the work log does that every hour anyway.

$application = require __DIR__ . '/bootstrap.php';

echo $application->rebootHistory()->render(in_array('--check', $argv, true));
