<?php

namespace Tests\Feature;

use App\Notifications\Jobs\SendNotificationDelivery;
use App\Notifications\Mail\EmailContext;
use App\Notifications\Mail\EmailRateLimitExceeded;
use App\Notifications\Mail\RateLimitedTransport;
use App\Notifications\Models\EmailLog;
use App\Notifications\Models\NotificationDelivery;
use App\Notifications\Services\EmailRateLimiter;
use App\Users\Mail\PasswordSetupMail;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class EmailRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-29 10:15:00'));
        config(['mail.max_per_hour' => 500, 'mail.default' => 'array']);
    }

    // --- Queueing ---------------------------------------------------------------

    public function test_password_setup_mail_is_queued_not_sent_inline(): void
    {
        Queue::fake();
        $user = $this->user();

        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));

        Queue::assertPushed(SendQueuedMailable::class, fn (SendQueuedMailable $job) => $job->mailable instanceof PasswordSetupMail);
        $this->assertSame(0, EmailLog::query()->count());
    }

    public function test_cron_worker_processes_queued_mail_and_stops_when_empty(): void
    {
        $this->useDatabaseQueue();
        $user = $this->user();

        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));
        $this->assertSame(1, DB::table('jobs')->count());

        $this->assertSame(0, $this->runWorker());

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(1, $this->sentMessages());
        $log = EmailLog::query()->sole();
        $this->assertSame(EmailLog::STATUS_SENT, $log->status);
        $this->assertSame($user->organization_id, $log->organization_id);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('password.reset', $log->type);
        $this->assertSame($user->email, $log->recipients);
        $this->assertSame('Resetare parolă', $log->subject);
        $this->assertNotNull($log->sent_at);
        $this->assertSame(1, app(EmailRateLimiter::class)->used());
    }

    public function test_internal_context_headers_never_leave_the_application(): void
    {
        $user = $this->user();
        Mail::to($user->email)->send(new PasswordSetupMail($user, 'token', isNewAccount: false));

        $headers = $this->sentMessages()[0]->getOriginalMessage()->getHeaders();
        foreach ([EmailContext::ORGANIZATION, EmailContext::USER, EmailContext::TYPE, EmailContext::IDEMPOTENCY_KEY] as $header) {
            $this->assertFalse($headers->has($header), $header);
        }
    }

    public function test_notification_mail_is_logged_with_its_organization(): void
    {
        $user = $this->user(['notification_consents' => ['mail' => true]]);
        $delivery = $this->mailDelivery($user);

        SendNotificationDelivery::dispatchSync($delivery->id);

        $this->assertDatabaseHas('notification_deliveries', ['id' => $delivery->id, 'status' => 'sent']);
        $this->assertDatabaseHas('email_logs', [
            'organization_id' => $user->organization_id, 'user_id' => $user->id, 'type' => 'campaign',
            'status' => EmailLog::STATUS_SENT, 'idempotency_key' => 'notification-delivery:'.$delivery->id,
        ]);
    }

    public function test_organization_mailer_is_attributed_to_its_organization(): void
    {
        $organization = Organization::factory()->create();
        config(["mail.mailers.organization_{$organization->id}" => ['transport' => 'array']]);

        Mail::mailer("organization_{$organization->id}")->raw('Hi', fn ($m) => $m->to('a@example.com')->subject('S'));

        $this->assertDatabaseHas('email_logs', ['organization_id' => $organization->id, 'mailer' => "organization_{$organization->id}", 'status' => 'sent']);
    }

    // --- SMTP errors, retry, duplicates ---------------------------------------------

    public function test_rejected_message_is_not_counted_and_slot_is_released(): void
    {
        $this->flakyMailer([new UnexpectedResponseException('550 5.1.1 User unknown', 550)]);

        try {
            Mail::raw('Hi', fn ($m) => $m->to('a@example.com')->subject('S'));
            $this->fail('Expected SMTP failure.');
        } catch (UnexpectedResponseException) {
        }

        $log = EmailLog::query()->sole();
        $this->assertSame(EmailLog::STATUS_FAILED, $log->status);
        $this->assertFalse($log->counted);
        $this->assertStringContainsString('550', $log->error);
        $this->assertSame(0, app(EmailRateLimiter::class)->used());
    }

    public function test_ambiguous_connection_loss_keeps_the_slot(): void
    {
        $this->flakyMailer([new TransportException('Connection to "smtp" has been closed unexpectedly.')]);

        try {
            Mail::raw('Hi', fn ($m) => $m->to('a@example.com')->subject('S'));
        } catch (TransportException) {
        }

        $this->assertSame(EmailLog::STATUS_UNCERTAIN, EmailLog::query()->sole()->status);
        $this->assertSame(1, app(EmailRateLimiter::class)->used());
    }

    public function test_failed_smtp_attempt_is_retried_by_the_worker_and_then_sent(): void
    {
        $this->useDatabaseQueue();
        $transport = $this->flakyMailer([new UnexpectedResponseException('451 Try again later', 451)]);
        $user = $this->user();

        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));
        $this->runWorker();

        $this->assertSame(1, $transport->sent);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame([EmailLog::STATUS_FAILED, EmailLog::STATUS_SENT], EmailLog::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(1, app(EmailRateLimiter::class)->used());
    }

    public function test_mail_that_keeps_failing_ends_in_failed_jobs_after_three_tries(): void
    {
        $this->useDatabaseQueue();
        $error = new UnexpectedResponseException('554 Rejected', 554);
        $this->flakyMailer([$error, $error, $error, $error]);
        $user = $this->user();

        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));
        $this->runWorker();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(3, EmailLog::query()->where('status', EmailLog::STATUS_FAILED)->count());
        $this->assertSame(0, app(EmailRateLimiter::class)->used());
    }

    public function test_same_message_is_not_sent_twice(): void
    {
        $user = $this->user();
        $mail = new PasswordSetupMail($user, 'token', isNewAccount: false);

        Mail::to($user->email)->send($mail);
        Mail::to($user->email)->send($mail); // e.g. a retry after the worker died post-SMTP

        $this->assertCount(1, $this->sentMessages());
        $this->assertSame([EmailLog::STATUS_SENT, EmailLog::STATUS_DUPLICATE], EmailLog::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(1, app(EmailRateLimiter::class)->used());
    }

    // --- Global hourly limit ----------------------------------------------------------

    public function test_500_mails_pass_and_the_501st_is_blocked(): void
    {
        for ($i = 1; $i <= 500; $i++) {
            Mail::raw('Hi', fn ($m) => $m->to("u{$i}@example.com")->subject('S'));
        }

        try {
            Mail::raw('Hi', fn ($m) => $m->to('u501@example.com')->subject('S'));
            $this->fail('E-mail 501 must be blocked.');
        } catch (EmailRateLimitExceeded $exception) {
            $this->assertSame('2026-11-29 11:00:00', $exception->availableAt->toDateTimeString());
        }

        $this->assertCount(500, $this->sentMessages());
        $this->assertSame(500, EmailLog::query()->where('status', 'sent')->count());
        $this->assertSame(0, app(EmailRateLimiter::class)->remaining());
    }

    public function test_synchronous_sends_through_any_mailer_respect_the_limit(): void
    {
        config(['mail.max_per_hour' => 2, 'mail.mailers.other' => ['transport' => 'array']]);

        Mail::mailer('array')->raw('1', fn ($m) => $m->to('a@example.com'));
        Mail::mailer('other')->raw('2', fn ($m) => $m->to('b@example.com'));

        $this->expectException(EmailRateLimitExceeded::class);
        Mail::build(['transport' => 'array'])->raw('3', fn ($m) => $m->to('c@example.com'));
    }

    public function test_queued_mail_over_the_limit_stays_in_the_queue_without_using_tries(): void
    {
        $this->useDatabaseQueue();
        $this->fillWindow();
        $user = $this->user();

        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));
        $this->runWorker();
        $this->runWorker(); // a second cron run does not burn attempts either

        $job = DB::table('jobs')->sole();
        $this->assertSame(0, (int) $job->attempts);
        $this->assertNull($job->reserved_at);
        $this->assertSame(Carbon::parse('2026-11-29 11:00:00')->getTimestamp(), (int) $job->available_at);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertCount(0, $this->sentMessages());
        $this->assertSame(0, EmailLog::query()->count());
    }

    public function test_deferred_mail_is_sent_automatically_after_the_window_resets(): void
    {
        $this->useDatabaseQueue();
        $this->fillWindow();
        $user = $this->user();
        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));
        $this->runWorker();

        $this->travelTo(Carbon::parse('2026-11-29 11:00:30'));
        $this->runWorker();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(1, $this->sentMessages());
        $this->assertSame(1, app(EmailRateLimiter::class)->used());
    }

    public function test_notification_delivery_over_the_limit_is_deferred_not_failed(): void
    {
        $this->useDatabaseQueue();
        $this->fillWindow();
        $user = $this->user(['notification_consents' => ['mail' => true]]);
        $delivery = $this->mailDelivery($user);

        SendNotificationDelivery::dispatch($delivery->id);
        $this->runWorker();

        $this->assertSame(0, (int) DB::table('jobs')->sole()->attempts);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertDatabaseHas('notification_deliveries', ['id' => $delivery->id, 'status' => 'pending']);
        $this->assertDatabaseCount('notification_attempts', 0);

        $this->travelTo(Carbon::parse('2026-11-29 11:01:00'));
        $this->runWorker();
        $this->assertDatabaseHas('notification_deliveries', ['id' => $delivery->id, 'status' => 'sent']);
    }

    public function test_counter_survives_a_worker_restart(): void
    {
        config(['mail.max_per_hour' => 3]);
        foreach (['a', 'b', 'c'] as $to) {
            Mail::raw('Hi', fn ($m) => $m->to("{$to}@example.com"));
        }

        // A new worker process: fresh container instances, mailers and cache.
        Mail::purge('array');
        $this->app->forgetInstance(EmailRateLimiter::class);
        $this->app['cache']->flush();

        $this->assertSame(3, app(EmailRateLimiter::class)->used());
        $this->expectException(EmailRateLimitExceeded::class);
        Mail::raw('Hi', fn ($m) => $m->to('d@example.com'));
    }

    public function test_status_command_reports_limit_backlog_and_reset(): void
    {
        $this->useDatabaseQueue();
        $this->fillWindow();
        $user = $this->user();
        Mail::to($user->email)->queue(new PasswordSetupMail($user, 'token', isNewAccount: false));

        $this->assertSame(0, Artisan::call('email:queue-status'));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/Limit \(MAIL_MAX_PER_HOUR\)\s+\|\s+500/', $output);
        $this->assertMatchesRegularExpression('/Available slots\s+\|\s+0/', $output);
        $this->assertMatchesRegularExpression('/e-mail jobs \(ready \/ delayed\)\s+\|\s+1 \/ 0/', $output);
        $this->assertStringContainsString('Next limit reset', $output);
        $this->assertStringContainsString('2026-11-29 11:00:00', $output);
        $this->assertStringContainsString('PAUSED', $output);
    }

    // --- helpers ------------------------------------------------------------------------

    private function user(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'member'.uniqid().'@example.com', 'active' => true, ...$attributes]);
    }

    private function mailDelivery(User $user): NotificationDelivery
    {
        return NotificationDelivery::query()->create([
            'user_id' => $user->id, 'event_type' => 'campaign', 'event_key' => 'campaign:'.uniqid(), 'channel' => 'mail',
            'template' => 'campaign', 'payload' => ['message' => 'Hello'], 'consent_scope' => 'campaigns', 'status' => 'pending',
        ]);
    }

    private function useDatabaseQueue(): void
    {
        config(['queue.default' => 'database']);
    }

    private function runWorker(): int
    {
        return Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--tries' => 3, '--timeout' => 0, '--sleep' => 0]);
    }

    private function fillWindow(): void
    {
        DB::table('email_rate_limits')->insert(['window_start' => '2026-11-29 10:00:00', 'reserved' => 500, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<SentMessage> */
    private function sentMessages(): array
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(RateLimitedTransport::class, $transport);

        return array_values(iterator_to_array($transport->inner()->messages()));
    }

    /** Default mailer whose transport throws the given errors in order, then succeeds. */
    private function flakyMailer(array $errors): object
    {
        $transport = new class($errors) implements TransportInterface
        {
            public int $sent = 0;

            public function __construct(private array $errors) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                if ($this->errors !== []) {
                    throw array_shift($this->errors);
                }
                $this->sent++;

                return new SentMessage($message, $envelope ?? Envelope::create($message));
            }

            public function __toString(): string
            {
                return 'flaky://';
            }
        };
        Mail::extend('flaky', fn () => $transport);
        config(['mail.mailers.flaky' => ['transport' => 'flaky'], 'mail.default' => 'flaky']);
        Mail::purge('flaky');

        return $transport;
    }
}
