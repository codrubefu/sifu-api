<?php

namespace App\Notifications\Jobs\Middleware;

use App\Notifications\Mail\EmailRateLimitExceeded;
use App\Notifications\Services\EmailRateLimiter;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * Job middleware for e-mail jobs. When the global hourly limit is used up the job
 * is NOT released (that would consume an attempt and end in failed_jobs): a fresh
 * copy is pushed for the start of the next window and the current one is deleted,
 * in one transaction on the database queue. Attempts therefore stay reserved for
 * real SMTP errors, and no worker ever sleeps.
 */
class DeferWhenEmailRateLimited
{
    /** @param  bool  $precheck  skip the job without running it when no slot is left */
    public function __construct(private readonly bool $precheck = true) {}

    public function handle(object $job, Closure $next): mixed
    {
        $limiter = app(EmailRateLimiter::class);

        if ($this->precheck && ! $limiter->hasCapacity() && $this->canDefer($job)) {
            $this->defer($job, $limiter->nextWindowStart());

            return null;
        }

        try {
            return $next($job);
        } catch (EmailRateLimitExceeded $exception) {
            if (! $this->canDefer($job)) {
                throw $exception;
            }
            $this->defer($job, $exception->availableAt);

            return null;
        }
    }

    private function canDefer(object $job): bool
    {
        // dispatchSync / sync connection: there is no queue to keep the job in,
        // so the caller receives EmailRateLimitExceeded instead.
        return isset($job->job) && ! $job->job instanceof SyncJob;
    }

    private function defer(object $job, CarbonInterface $availableAt): void
    {
        $queueJob = $job->job;
        $connection = $queueJob->getConnectionName();
        $queue = $queueJob->getQueue();

        $copy = clone $job;
        $copy->job = null;

        $push = function () use ($connection, $queue, $copy, $availableAt, $job): void {
            Queue::connection($connection)->later($availableAt, $copy, '', $queue);
            $job->delete();
        };

        $config = config("queue.connections.{$connection}");
        ($config['driver'] ?? null) === 'database'
            ? DB::connection($config['connection'] ?? null)->transaction($push)
            : $push();

        Log::notice('email.deferred', [
            'job' => method_exists($queueJob, 'resolveName') ? $queueJob->resolveName() : $job::class,
            'available_at' => $availableAt->toIso8601String(),
        ]);
    }
}
