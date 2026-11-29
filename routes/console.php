<?php

use App\Campaigns\Jobs\DispatchCampaign;
use App\Campaigns\Models\Campaign;
use App\Events\Jobs\ExtendRecurringEventOccurrences;
use App\Notifications\Jobs\DispatchServiceLifecycleNotifications;
use App\Notifications\Services\EmailRateLimiter;
use App\Articles\Jobs\TransitionArticlePublicationStatus;
use App\Service\Jobs\SendExpiringServiceSms;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    Campaign::query()->where('status', 'scheduled')->where('scheduled_at', '<=', now())
        ->eachById(fn (Campaign $campaign) => DispatchCampaign::dispatch($campaign->id));
})->everyMinute()->description('campaigns.dispatch-due')->withoutOverlapping();

Schedule::job(new DispatchServiceLifecycleNotifications)
    ->name('services.lifecycle-notifications')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ExtendRecurringEventOccurrences)
    ->name('extend-recurring-event-occurrences')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new SendExpiringServiceSms)->daily();
Schedule::job(new TransitionArticlePublicationStatus)
    ->name('articles.transition-publication-status')
    ->everyMinute()
    ->withoutOverlapping();

// E-mail reservations left open by a killed process become "uncertain" (slot kept
// until the window ends). Cheap; also visible through `php artisan email:queue-status`.
Schedule::call(fn () => app(EmailRateLimiter::class)->recoverStaleReservations())
    ->name('email.recover-stale-reservations')
    ->hourly()
    ->withoutOverlapping();

// Shared hosting (Hostico): drain the database queue from cron instead of a permanent
// worker. The worker exits when the queue is empty or after 120s; retry_after (180s)
// exceeds --timeout. withoutOverlapping uses an atomic cache lock (expires after 5 min
// if the process is killed), so cron runs never overlap. Kept last so the other tasks
// run before the worker starts. See docs/email-queue-hostico.md.
if (config('queue.work_via_scheduler')) {
    Schedule::command('queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3')
        ->name('queue.work-via-scheduler')
        ->everyMinute()
        ->withoutOverlapping(5);
}
