<?php

namespace App\Notifications\Mail;

use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Thrown by the mail transport when the global hourly e-mail limit is used up.
 * The message was NOT handed to SMTP; queued senders defer it to `$availableAt`.
 */
class EmailRateLimitExceeded extends RuntimeException
{
    public function __construct(public readonly CarbonInterface $availableAt, public readonly int $limit)
    {
        parent::__construct("Global e-mail limit of {$limit}/hour reached; capacity returns at {$availableAt->toIso8601String()}.");
    }
}
