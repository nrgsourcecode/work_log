<?php

declare(strict_types=1);

// php work-log-test.php - the work log in test mode, from a copy of the code, alongside the installed one: it tracks
// into a test database (settings.json's db.database has to end in _test) and serves its pages on port 9877.
// Unlike work-log.php, stopping it does not power the machine off. See src/System/TestRun.php.

putenv('WORK_LOG_TEST=1');

$application = require __DIR__ . '/bootstrap.php';

$application->testRun()->run();
