<?php

declare(strict_types=1);

namespace WorkLog\Logging;

use WorkLog\Desktop\Notifier;

final readonly class ErrorReporter
{
    public function __construct(private Logger $logger, private Notifier $notifier)
    {
    }

    public function report(string $error): void
    {
        $this->logger->log('Error', $error, true);
        $this->notifier->notify('An error occurred', $error, 'error');
    }
}
