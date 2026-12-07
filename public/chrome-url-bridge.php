<?php

declare(strict_types=1);

$application = require dirname(__DIR__) . '/bootstrap.php';

http_response_code($application->chromeBridgeRequestHandler()->handle(
    $_SERVER['REQUEST_METHOD'] ?? '',
    $_SERVER['REMOTE_ADDR'] ?? '',
    (string) file_get_contents('php://input')
));
