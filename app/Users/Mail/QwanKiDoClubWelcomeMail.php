<?php

namespace App\Users\Mail;

use App\Notifications\Jobs\Middleware\DeferWhenEmailRateLimited;
use App\Notifications\Mail\EmailContext;
use App\Users\Models\User;
use App\Users\Services\OrganizationMailerService;
use App\Users\Services\QwanKiDoClubProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/**
 * Tells a Qwan Ki Do club administrator that the club's account is ready: where to log in, how to
 * set the password (forgot-password link, no password in clear text) and what was set up.
 */
class QwanKiDoClubWelcomeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const TYPE = 'qwankido.club_welcome';

    public string $link;

    /** Stable across retries/deferrals: a message already accepted by SMTP is not sent twice. */
    public string $idempotencyKey;

    public function __construct(public User $user)
    {
        $this->idempotencyKey = 'qwankido-welcome:'.Str::uuid();
        $origin = rtrim((string) ($user->organization?->url ?: config('app.frontend_url')), '/');
        $this->link = $origin.'/forgot-password?email='.urlencode((string) $user->email);
    }

    /** Queued copies wait for the next window instead of failing when the hourly limit is reached. */
    public function middleware(): array
    {
        return [new DeferWhenEmailRateLimited];
    }

    public function body(): string
    {
        $organization = $this->user->organization;
        $url = rtrim((string) $organization?->url, '/');
        $days = [
            'monday' => 'luni', 'tuesday' => 'marți', 'wednesday' => 'miercuri', 'thursday' => 'joi',
            'friday' => 'vineri', 'saturday' => 'sâmbătă', 'sunday' => 'duminică',
        ];

        $trainings = collect(QwanKiDoClubProvisioningService::trainings())->map(fn (array $training) => sprintf(
            '- %s: %s, %s–%s',
            $training['title'],
            implode(', ', array_map(fn (string $day) => $days[$day], $training['days'])),
            substr($training['start_time'], 0, 5),
            substr($training['end_time'], 0, 5),
        ))->implode("\n");

        $services = collect(QwanKiDoClubProvisioningService::services())
            ->map(fn (array $service) => "- {$service['name']}: {$service['price']} RON")
            ->implode("\n");

        return <<<TEXT
            Bună ziua, {$this->user->first_name},

            Contul clubului {$organization?->name} în Sifu a fost creat.

            Adresa clubului: {$url}
            Utilizator: {$this->user->email}

            Pentru primul login, setează-ți parola folosind butonul de mai jos (sau „Am uitat parola” pe pagina de login): vei primi pe email un link de setare a parolei.

            Am pregătit deja pentru club:
            - filiala clubului și gradele Qwan Ki Do;
            - taxele:
            {$services}
            - antrenamentele săptămânale (pentru următoarele 3 luni):
            {$trainings}
            - un stagiu demonstrativ.

            Le poți modifica oricând din aplicație.
            TEXT;
    }

    public function build(): self
    {
        $organization = $this->user->organization;
        $body = $this->body();

        $mail = $this
            ->subject('Contul clubului '.($organization?->name ?? '').' în Sifu este gata')
            ->view('emails.template', [
                'body' => $body,
                'organization' => $organization,
                'actionUrl' => $this->link,
                'actionLabel' => 'Setează-ți parola',
            ])
            ->text('emails.template-text', ['body' => $body, 'organization' => $organization]);

        if ($organization) {
            app(OrganizationMailerService::class)->apply($mail, $organization);
        }

        $mail->withSymfonyMessage(fn (Email $message) => EmailContext::tag(
            $message,
            $this->user->organization_id,
            $this->user->id,
            self::TYPE,
            $this->idempotencyKey,
        ));

        return $mail;
    }
}
