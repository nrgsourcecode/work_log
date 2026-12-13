<?php

declare(strict_types=1);

$application = require dirname(__DIR__) . '/bootstrap.php';

[$status, $headers, $body] = $application->screenshotsPage()->handle(
    $_SERVER['REQUEST_METHOD'] ?? '',
    $_SERVER['HTTP_HOST'] ?? '',
    $_SERVER['HTTP_ORIGIN'] ?? null,
    (int) ($_SERVER['SERVER_PORT'] ?? 0),
    $_POST,
    $_GET,
    microtime(true),
);

http_response_code($status);
foreach ($headers as $name => $value) {
    header("$name: $value");
}
echo $body;
