<?php

namespace App\Users\Mail;

use App\Notifications\Jobs\Middleware\DeferWhenEmailRateLimited;
use App\Notifications\Mail\EmailContext;
use App\Users\Models\User;
use App\Users\Services\OrganizationMailerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/**
 * Security notice sent to the PREVIOUS address after an account e-mail change,
 * so the legitimate owner learns about a possible takeover.
 */
class EmailChangedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $idempotencyKey;

    public function __construct(
        public User $user,
        public string $previousEmail,
        public string $newEmail,
    ) {
        $this->idempotencyKey = 'email-changed:'.Str::uuid();
    }

    public function middleware(): array
    {
        return [new DeferWhenEmailRateLimited];
    }

    public function build(): self
    {
        $body = "Bună {$this->user->first_name},\n\n"
            ."Adresa de e-mail a contului tău a fost schimbată din {$this->previousEmail} în {$this->newEmail}.\n\n"
            .'Dacă nu ai făcut tu această modificare, contactează imediat administratorul organizației.';

        $mail = $this->subject('Adresa de e-mail a contului a fost schimbată')
            ->view('emails.template', ['body' => $body, 'organization' => $this->user->organization])
            ->text('emails.template-text', ['body' => $body, 'organization' => $this->user->organization]);

        if ($this->user->organization) {
            app(OrganizationMailerService::class)->apply($mail, $this->user->organization);
        }

        $mail->withSymfonyMessage(fn (Email $message) => EmailContext::tag(
            $message,
            $this->user->organization_id,
            $this->user->id,
            'account.email_changed',
            $this->idempotencyKey,
        ));

        return $mail;
    }
}
