<?php

namespace App\Console\Commands;

use App\Notifications\Models\EmailLog;
use App\Notifications\Services\EmailRateLimiter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EmailQueueStatus extends Command
{
    protected $signature = 'email:queue-status';

    protected $description = 'Show the global hourly e-mail limit, queue backlog, failed jobs and processing status';

    /** Payload markers of jobs that send e-mail (notification deliveries may also be SMS/push). */
    private const MAIL_JOB_MARKERS = ['SendQueuedMailable', 'SendNotificationDelivery'];

    public function handle(EmailRateLimiter $limiter): int
    {
        $limiter->recoverStaleReservations();

        $now = Carbon::now();
        $window = $limiter->currentWindowStart();
        $limit = $limiter->limit();
        $used = $limiter->used();
        $remaining = max(0, $limit - $used);

        $connection = (string) config('queue.default');
        $queueConfig = (array) config("queue.connections.{$connection}");
        $jobs = $this->jobStats($queueConfig, $now);
        $failed = $this->failedStats();

        $windowLogs = EmailLog::query()->where('window_start', $window->toDateTimeString())
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $this->table(['Metric', 'Value'], [
            ['Limit (MAIL_MAX_PER_HOUR)', $limit],
            ['Current window', $window->toDateTimeString().' → '.$window->addHour()->toDateTimeString().' ('.config('app.timezone').')'],
            ['Slots used in window', $used],
            ['  sent / in flight / uncertain', ($windowLogs[EmailLog::STATUS_SENT] ?? 0).' / '.($windowLogs[EmailLog::STATUS_RESERVED] ?? 0).' / '.($windowLogs[EmailLog::STATUS_UNCERTAIN] ?? 0)],
            ['  failed (slot released)', $windowLogs[EmailLog::STATUS_FAILED] ?? 0],
            ['Available slots', $remaining],
            ['Next limit reset', $limiter->nextWindowStart()->toDateTimeString().' (in '.$now->diffForHumans($limiter->nextWindowStart(), ['syntax' => Carbon::DIFF_ABSOLUTE]).')'],
            ['Queue connection', $connection.' (worker via scheduler: '.(config('queue.work_via_scheduler') ? 'yes' : 'no').')'],
            ['Pending jobs ready / delayed', $jobs['ready'].' / '.$jobs['delayed']],
            ['  of which e-mail jobs (ready / delayed)', $jobs['mail_ready'].' / '.$jobs['mail_delayed']],
            ['Jobs in progress / stuck', $jobs['reserved'].' / '.$jobs['stuck']],
            ['Next delayed job at', $jobs['next_available'] ?? '-'],
            ['Failed jobs (all / e-mail)', $failed['all'].' / '.$failed['mail']],
            ['Processing status', $this->status($jobs, $remaining, $limiter)],
        ]);

        return self::SUCCESS;
    }

    private function jobStats(array $queueConfig, Carbon $now): array
    {
        $empty = ['ready' => 0, 'delayed' => 0, 'mail_ready' => 0, 'mail_delayed' => 0, 'reserved' => 0, 'stuck' => 0, 'next_available' => null];
        if (($queueConfig['driver'] ?? null) !== 'database') {
            return $empty;
        }

        $table = fn () => DB::connection($queueConfig['connection'] ?? null)->table($queueConfig['table'] ?? 'jobs');
        $mail = function ($query): void {
            $query->where(function ($inner): void {
                foreach (self::MAIL_JOB_MARKERS as $marker) {
                    $inner->orWhere('payload', 'like', '%'.$marker.'%');
                }
            });
        };
        $ts = $now->getTimestamp();
        $staleBefore = $ts - (int) ($queueConfig['retry_after'] ?? 90);
        $next = $table()->whereNull('reserved_at')->where('available_at', '>', $ts)->min('available_at');

        return [
            'ready' => $table()->whereNull('reserved_at')->where('available_at', '<=', $ts)->count(),
            'delayed' => $table()->whereNull('reserved_at')->where('available_at', '>', $ts)->count(),
            'mail_ready' => $table()->whereNull('reserved_at')->where('available_at', '<=', $ts)->where($mail)->count(),
            'mail_delayed' => $table()->whereNull('reserved_at')->where('available_at', '>', $ts)->where($mail)->count(),
            'reserved' => $table()->whereNotNull('reserved_at')->where('reserved_at', '>=', $staleBefore)->count(),
            // Reserved longer than retry_after: the worker died; the next run retries them.
            'stuck' => $table()->whereNotNull('reserved_at')->where('reserved_at', '<', $staleBefore)->count(),
            'next_available' => $next ? Carbon::createFromTimestamp((int) $next)->toDateTimeString() : null,
        ];
    }

    private function failedStats(): array
    {
        $config = (array) config('queue.failed');
        if (! in_array($config['driver'] ?? null, ['database', 'database-uuids'], true)) {
            return ['all' => 'n/a', 'mail' => 'n/a'];
        }
        $table = fn () => DB::connection($config['database'] ?? null)->table($config['table'] ?? 'failed_jobs');

        return [
            'all' => $table()->count(),
            'mail' => $table()->where(function ($query): void {
                foreach (self::MAIL_JOB_MARKERS as $marker) {
                    $query->orWhere('payload', 'like', '%'.$marker.'%');
                }
            })->count(),
        ];
    }

    private function status(array $jobs, int $remaining, EmailRateLimiter $limiter): string
    {
        if ($remaining === 0 && ($jobs['mail_ready'] + $jobs['mail_delayed']) > 0) {
            return 'PAUSED — hourly limit reached; e-mail resumes after '.$limiter->nextWindowStart()->toDateTimeString();
        }
        if ($jobs['reserved'] > 0) {
            return 'PROCESSING — a worker is running';
        }
        if ($jobs['stuck'] > 0) {
            return 'RECOVERING — jobs from an interrupted worker will be retried by the next run';
        }
        if ($jobs['ready'] > 0) {
            return 'WAITING — jobs are ready; the next cron run will process them';
        }
        if ($jobs['delayed'] > 0) {
            return 'SCHEDULED — only delayed jobs; next at '.$jobs['next_available'];
        }

        return 'IDLE — queue empty';
    }
}
