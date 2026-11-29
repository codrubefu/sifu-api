<?php

namespace App\Users\Mail;

use App\Notifications\Jobs\Middleware\DeferWhenEmailRateLimited;
use App\Notifications\Mail\EmailContext;
use App\Notifications\Services\EmailTemplateService;
use App\Users\Models\User;
use App\Users\Services\OrganizationMailerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

class PasswordSetupMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $link;

    /** Stable across retries/deferrals: a message already accepted by SMTP is not sent twice. */
    public string $idempotencyKey;

    public function __construct(
        public User $user,
        ?string $token,
        public bool $isNewAccount = true,
    ) {
        $this->idempotencyKey = 'password-setup:'.Str::uuid();
        $frontendUrl = $user->organization?->url ?: config('app.frontend_url');
        $origin = self::toOrigin((string) $frontendUrl);
        $email = urlencode((string) $user->email);

        // New accounts get a link to the forgot-password form (email prefilled);
        // the user requests a reset link from there to set the first password.
        $this->link = $isNewAccount || blank($token)
            ? $origin.'/forgot-password?email='.$email
            : $origin.'/set-password?token='.$token.'&email='.$email;
    }

    /**
     * Reduce a configured frontend URL down to its origin (scheme + host + port),
     * dropping any path/query/fragment. `organizations.url` and `FRONTEND_URL` are
     * meant to hold just the origin the SPA is served from; a value mistakenly
     * copied from a browser address bar (e.g. "http://host/erp/members") would
     * otherwise get baked into every password-setup link and 404 in the SPA,
     * which only registers `/set-password` at the site root.
     */
    private static function toOrigin(string $url): string
    {
        $parts = parse_url($url);

        if (! isset($parts['scheme'], $parts['host'])) {
            return rtrim($url, '/');
        }

        $origin = $parts['scheme'].'://'.$parts['host'];

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    /** Queued copies wait for the next window instead of failing when the hourly limit is reached. */
    public function middleware(): array
    {
        return [new DeferWhenEmailRateLimited];
    }

    public function build(): self
    {
        $mail = $this
            ->subject($this->isNewAccount ? 'Bine ai venit! Setează-ți parola' : 'Resetare parolă')
            ->view('emails.users.password-setup');

        if ($this->isNewAccount) {
            $content = app(EmailTemplateService::class)->render($this->user, 'account.created', ['setup_url' => $this->link]);
            $mail->subject($content['subject'])
                ->view('emails.template', [
                    'body' => $content['body'],
                    'organization' => $this->user->organization,
                    'actionUrl' => $this->link,
                    'actionLabel' => 'Setează-ți parola',
                ])
                ->text('emails.template-text', ['body' => $content['body'], 'organization' => $this->user->organization]);
        }

        if ($this->user->organization) {
            app(OrganizationMailerService::class)->apply($mail, $this->user->organization);
        }

        $mail->withSymfonyMessage(fn (Email $message) => EmailContext::tag(
            $message,
            $this->user->organization_id,
            $this->user->id,
            $this->isNewAccount ? 'account.created' : 'password.reset',
            $this->idempotencyKey,
        ));

        return $mail;
    }
}
