<?php

namespace Tests\Feature;

use App\Notifications\Mail\RateLimitedTransport;
use App\Notifications\Models\EmailLog;
use App\Notifications\Services\EmailRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

/**
 * Real SMTP conversations (Symfony EsmtpTransport) against a tiny SMTP server
 * running in a forked child process on 127.0.0.1.
 */
class EmailSmtpTransportTest extends TestCase
{
    use RefreshDatabase;

    private ?int $serverPid = null;

    protected function tearDown(): void
    {
        if ($this->serverPid) {
            posix_kill($this->serverPid, SIGKILL);
            pcntl_waitpid($this->serverPid, $status);
        }
        parent::tearDown();
    }

    public function test_smtp_mailer_is_wrapped_and_honours_mail_env_settings(): void
    {
        config(['mail.mailers.smtp' => array_replace(config('mail.mailers.smtp'), ['host' => 'smtp.example.test', 'port' => 465, 'scheme' => 'smtps'])]);
        Mail::purge('smtp');

        $transport = Mail::mailer('smtp')->getSymfonyTransport();

        $this->assertInstanceOf(RateLimitedTransport::class, $transport);
        $this->assertInstanceOf(EsmtpTransport::class, $transport->inner());
        $this->assertTrue($transport->inner()->getStream()->isTLS());
    }

    public function test_message_accepted_by_smtp_is_logged_as_sent(): void
    {
        $this->smtpMailer($this->startServer());

        Mail::mailer('smtp')->raw('Hello', fn ($m) => $m->to('member@example.com')->from('club@example.com')->subject('Welcome'));

        $log = EmailLog::query()->sole();
        $this->assertSame(EmailLog::STATUS_SENT, $log->status);
        $this->assertSame('member@example.com', $log->recipients);
        $this->assertSame(1, app(EmailRateLimiter::class)->used());
    }

    public function test_smtp_rejection_is_an_error_not_a_sent_mail(): void
    {
        $this->smtpMailer($this->startServer(rejectRecipients: true));

        try {
            Mail::mailer('smtp')->raw('Hello', fn ($m) => $m->to('unknown@example.com')->from('club@example.com')->subject('Welcome'));
            $this->fail('SMTP 550 must surface as an exception.');
        } catch (UnexpectedResponseException $exception) {
            $this->assertSame(550, $exception->getCode());
        }

        $log = EmailLog::query()->sole();
        $this->assertSame(EmailLog::STATUS_FAILED, $log->status);
        $this->assertNull($log->sent_at);
        $this->assertSame(0, app(EmailRateLimiter::class)->used());
    }

    public function test_unreachable_smtp_server_releases_the_slot(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket); // nothing listens on this port any more
        $this->smtpMailer($port);

        try {
            Mail::mailer('smtp')->raw('Hello', fn ($m) => $m->to('member@example.com')->from('club@example.com'));
            $this->fail('Connection failure must surface as an exception.');
        } catch (TransportExceptionInterface) {
        }

        $this->assertSame(EmailLog::STATUS_FAILED, EmailLog::query()->sole()->status);
        $this->assertSame(0, app(EmailRateLimiter::class)->used());
    }

    private function smtpMailer(int $port): void
    {
        config(['mail.mailers.smtp' => [
            'transport' => 'smtp', 'scheme' => 'smtp', 'host' => '127.0.0.1', 'port' => $port,
            'username' => null, 'password' => null, 'timeout' => 5, 'local_domain' => 'localhost',
        ]]);
        Mail::purge('smtp');
    }

    private function startServer(bool $rejectRecipients = false): int
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for the local SMTP server.');
        }
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            while ($client = @stream_socket_accept($server, 10)) {
                $this->converse($client, $rejectRecipients);
            }
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($server);
        $this->serverPid = $pid;

        return $port;
    }

    private function converse($client, bool $rejectRecipients): void
    {
        $say = fn (string $line) => fwrite($client, $line."\r\n");
        $say('220 fake.smtp ESMTP');
        while (($line = fgets($client)) !== false) {
            $command = strtoupper(substr(trim($line), 0, 4));
            match ($command) {
                'EHLO', 'HELO' => $say("250-fake.smtp\r\n250 SIZE 10240000"),
                'RCPT' => $say($rejectRecipients ? '550 5.1.1 User unknown' : '250 2.1.5 OK'),
                'DATA' => (function () use ($client, $say): void {
                    $say('354 End data with <CR><LF>.<CR><LF>');
                    while (($data = fgets($client)) !== false && rtrim($data, "\r\n") !== '.') {
                    }
                    $say('250 2.0.0 OK queued as FAKE123');
                })(),
                'QUIT' => $say('221 2.0.0 Bye'),
                default => $say('250 OK'),
            };
            if ($command === 'QUIT') {
                break;
            }
        }
        fclose($client);
    }
}
