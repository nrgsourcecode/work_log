<?php

declare(strict_types=1);

$application = require __DIR__ . '/bootstrap.php';

echo $application->siteBlockerStatus()->render();
