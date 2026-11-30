<?php

namespace App\Users\Providers;

use App\Events\Support\InstructorScope;
use App\Notifications\Events\NotificationRequested;
use App\Notifications\Listeners\QueueNotificationDeliveries;
use App\Notifications\Mail\RateLimitedMailManager;
use App\Notifications\Queue\SignalSafeWorker;
use App\Users\Services\OrganizationAccessService;
use App\Users\Services\OrganizationSubscriptionService;
use DateTimeInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Queue\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Testing\Fakes\MailFake;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(OrganizationSubscriptionService::class);
        $this->app->scoped(OrganizationAccessService::class);
        $this->app->scoped(InstructorScope::class);

        // Every mailer sends through RateLimitedTransport (global hourly limit + email_logs).
        $this->app->extend('mail.manager', fn ($manager, $app) => $manager instanceof MailFake || $manager instanceof RateLimitedMailManager
            ? $manager
            : new RateLimitedMailManager($app));

        // Hosting may load pcntl but disable pcntl_alarm(); see SignalSafeWorker.
        $this->app->extend('queue.worker', fn (Worker $worker) => $worker instanceof SignalSafeWorker
            ? $worker
            : SignalSafeWorker::from($worker));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(NotificationRequested::class, QueueNotificationDeliveries::class);

        $this->registerIndexedDateMacro();

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(config('security.rate_limits.login_per_minute'))
                ->by($this->rateLimitKey($request, (string) $request->input('email'))),
            // Per-account cap independent of IP, so rotating IPs does not allow brute force.
            Limit::perHour(config('security.rate_limits.login_per_account_per_hour'))
                ->by('account|'.$request->input('organization_id').'|'.mb_strtolower((string) $request->input('email'))),
        ]);
        RateLimiter::for('callbacks', fn (Request $request) => Limit::perMinute(config('security.rate_limits.callbacks_per_minute'))
            ->by($this->rateLimitKey($request, (string) ($request->header('X-Provider-Id') ?: $request->input('external_reference')))));
        RateLimiter::for('expensive', fn (Request $request) => Limit::perMinute(config('security.rate_limits.expensive_per_minute'))
            ->by($this->rateLimitKey($request, (string) ($request->user()?->getAuthIdentifier() ?: $request->input('email')))));
    }

    /**
     * `whereDateIndexed($column, [$operator,] $date)` has the same meaning as
     * `whereDate()`, but compares the raw column against day boundaries instead
     * of wrapping it in DATE(), so MySQL can use an index on the column. It works
     * for DATE and DATETIME columns (and SQLite's string storage of both).
     */
    private function registerIndexedDateMacro(): void
    {
        QueryBuilder::macro('whereDateIndexed', function (string $column, mixed $operator, mixed $value = null): QueryBuilder {
            /** @var QueryBuilder $this */
            if (func_num_args() === 2) {
                [$value, $operator] = [$operator, '='];
            }

            $day = ($value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value))->startOfDay();
            $start = $day->toDateString();
            $next = $day->copy()->addDay()->toDateString();

            return match ($operator) {
                '=' => $this->where($column, '>=', $start)->where($column, '<', $next),
                '>=' => $this->where($column, '>=', $start),
                '>' => $this->where($column, '>=', $next),
                '<' => $this->where($column, '<', $start),
                '<=' => $this->where($column, '<', $next),
                default => throw new InvalidArgumentException("Unsupported operator [{$operator}] for whereDateIndexed."),
            };
        });
    }

    private function rateLimitKey(Request $request, string $identity): string
    {
        $organization = $request->input('organization_id') ?: $request->user()?->organization_id ?: $request->header('X-Organization-Id', 'none');

        return hash('sha256', implode('|', [$request->ip(), $organization, mb_strtolower($identity ?: 'anonymous')]));
    }
}
