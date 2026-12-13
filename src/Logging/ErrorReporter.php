<?php

declare(strict_types=1);

namespace WorkLog\Logging;

use WorkLog\Desktop\Notifier;

final readonly class ErrorReporter
{
    /**
     * @param string $title the notification's title, which tells the test mode's errors from the work log's
     */
    public function __construct(private Logger $logger, private Notifier $notifier, private string $title = 'An error occurred')
    {
    }

    public function report(string $error): void
    {
        $this->logger->log('Error', $error, true);
        $this->notifier->notify($this->title, $error, 'error');
    }
}
