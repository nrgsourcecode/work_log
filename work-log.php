<?php

declare(strict_types=1);

$application = require __DIR__ . '/bootstrap.php';

$application->shutdownGuard()->install();
$application->chromeBridgeServer()->start();
$application->activityTracker()->run();
