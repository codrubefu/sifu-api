<?php

namespace Tests\Feature;

use App\Notifications\Mail\EmailRateLimitExceeded;
use App\Notifications\Models\EmailLog;
use App\Notifications\Services\EmailRateLimiter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Reservation/locking of the global e-mail limit, tested apart from mail delivery.
 * The concurrency tests run real parallel processes (pcntl_fork) against a shared
 * database: file-backed SQLite always, MySQL when EMAIL_TEST_MYSQL_DSN is set.
 */
class EmailRateLimiterLockingTest extends TestCase
{
    private ?string $sqliteFile = null;

    private string $previousDefault;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDefault = config('database.default');
        $this->sqliteFile = tempnam(sys_get_temp_dir(), 'email-limit-').'.sqlite';
        touch($this->sqliteFile);
        $this->useConnection('email_limit_sqlite', array_replace(config('database.connections.sqlite'), [
            'database' => $this->sqliteFile, 'busy_timeout' => 15000, 'foreign_key_constraints' => true,
        ]));
        $this->travelTo(Carbon::parse('2026-11-29 10:15:00'));
    }

    protected function tearDown(): void
    {
        DB::purge(config('database.default'));
        config(['database.default' => $this->previousDefault]);
        if ($this->sqliteFile && file_exists($this->sqliteFile)) {
            unlink($this->sqliteFile);
        }
        parent::tearDown();
    }

    public function test_reservation_takes_one_slot_and_blocks_at_the_limit(): void
    {
        config(['mail.max_per_hour' => 2]);
        $limiter = app(EmailRateLimiter::class);

        $first = $limiter->reserve(['type' => 't']);
        $limiter->reserve(['type' => 't']);

        $this->assertSame(EmailLog::STATUS_RESERVED, $first->status);
        $this->assertSame(2, $limiter->used());
        $this->assertFalse($limiter->hasCapacity());
        try {
            $limiter->reserve(['type' => 't']);
            $this->fail('Third reservation must be refused.');
        } catch (EmailRateLimitExceeded $exception) {
            $this->assertSame(2, $exception->limit);
        }
        $this->assertSame(2, EmailLog::query()->count(), 'A refused reservation records nothing.');
    }

    public function test_release_returns_the_slot_exactly_once(): void
    {
        config(['mail.max_per_hour' => 1]);
        $limiter = app(EmailRateLimiter::class);
        $log = $limiter->reserve([]);

        $limiter->release($log, new RuntimeException('550'));
        $limiter->release($log, new RuntimeException('550'));

        $this->assertSame(0, $limiter->used());
        $this->assertSame(EmailLog::STATUS_FAILED, $log->fresh()->status);
        $limiter->reserve([]); // capacity is back
        $this->assertSame(1, $limiter->used());
    }

    public function test_release_after_the_window_ended_does_not_touch_the_new_window(): void
    {
        config(['mail.max_per_hour' => 5]);
        $limiter = app(EmailRateLimiter::class);
        $log = $limiter->reserve([]);

        $this->travelTo(Carbon::parse('2026-11-29 11:05:00'));
        $limiter->reserve([]);
        $limiter->release($log, new RuntimeException('late failure'));

        $this->assertSame(1, $limiter->used());
        $this->assertSame(0, (int) DB::table('email_rate_limits')->where('window_start', '2026-11-29 10:00:00')->value('reserved'));
    }

    public function test_interrupted_reservations_become_uncertain_and_keep_their_slot_until_the_window_ends(): void
    {
        config(['mail.max_per_hour' => 1]);
        $limiter = app(EmailRateLimiter::class);
        $limiter->reserve([]); // the process "dies" here

        $this->travelTo(Carbon::parse('2026-11-29 10:40:00'));
        $this->assertSame(1, $limiter->recoverStaleReservations());
        $this->assertSame(EmailLog::STATUS_UNCERTAIN, EmailLog::query()->sole()->status);
        $this->assertFalse($limiter->hasCapacity());

        $this->travelTo(Carbon::parse('2026-11-29 11:00:01'));
        $this->assertTrue($limiter->hasCapacity());
    }

    public function test_concurrent_processes_on_sqlite_never_exceed_the_limit(): void
    {
        $this->assertConcurrentReservationsRespectLimit();
    }

    public function test_concurrent_processes_on_mysql_never_exceed_the_limit(): void
    {
        $dsn = getenv('EMAIL_TEST_MYSQL_DSN');
        if (! $dsn) {
            $this->markTestSkipped('Set EMAIL_TEST_MYSQL_DSN/USER/PASSWORD to an isolated test MySQL server.');
        }
        $user = getenv('EMAIL_TEST_MYSQL_USER');
        $password = getenv('EMAIL_TEST_MYSQL_PASSWORD');
        $database = 'email_limit_test_'.bin2hex(random_bytes(6));
        (new PDO($dsn, $user, $password))->exec("CREATE DATABASE `{$database}`");
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=([^;]+)/', $dsn, $port);

        try {
            $this->useConnection('email_limit_mysql', array_replace(config('database.connections.mysql'), [
                'url' => null, 'host' => $host[1] ?? '127.0.0.1', 'port' => $port[1] ?? '3306',
                'database' => $database, 'username' => $user, 'password' => $password,
            ]));
            $this->assertConcurrentReservationsRespectLimit();
        } finally {
            DB::purge('email_limit_mysql');
            (new PDO($dsn, $user, $password))->exec("DROP DATABASE `{$database}`");
        }
    }

    private function assertConcurrentReservationsRespectLimit(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for real concurrent processes.');
        }
        config(['mail.max_per_hour' => 7]);
        $connection = config('database.default');
        DB::purge($connection); // no PDO handle may be shared with children

        $children = [];
        for ($i = 0; $i < 4; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($pair[0]);
                fread($pair[1], 1); // start together
                $taken = 0;
                $refused = 0;
                try {
                    for ($j = 0; $j < 5; $j++) {
                        try {
                            app(EmailRateLimiter::class)->reserve(['type' => "child-{$i}"]);
                            $taken++;
                        } catch (EmailRateLimitExceeded) {
                            $refused++;
                        }
                    }
                    fwrite($pair[1], "{$taken}:{$refused}");
                } catch (\Throwable $error) {
                    fwrite($pair[1], 'error:'.$error->getMessage());
                }
                fclose($pair[1]);
                DB::disconnect($connection);
                exit(0);
            }
            fclose($pair[1]);
            $children[] = [$pid, $pair[0]];
        }
        foreach ($children as [, $socket]) {
            fwrite($socket, '1');
        }

        $taken = 0;
        $refused = 0;
        foreach ($children as [$pid, $socket]) {
            stream_set_timeout($socket, 30);
            $result = stream_get_contents($socket);
            fclose($socket);
            pcntl_waitpid($pid, $status);
            $this->assertMatchesRegularExpression('/^\d+:\d+$/', $result, $result);
            [$t, $r] = array_map('intval', explode(':', $result));
            $taken += $t;
            $refused += $r;
        }

        $this->assertSame(7, $taken);
        $this->assertSame(13, $refused);
        $this->assertSame(7, app(EmailRateLimiter::class)->used());
        $this->assertSame(7, EmailLog::query()->count());
    }

    private function useConnection(string $name, array $config): void
    {
        config(["database.connections.{$name}" => $config, 'database.default' => $name]);
        DB::purge($name);
        $this->assertSame(0, Artisan::call('migrate', ['--database' => $name, '--force' => true]), Artisan::output());
    }
}
