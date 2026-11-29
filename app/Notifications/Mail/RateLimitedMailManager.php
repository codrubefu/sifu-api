<?php

namespace App\Notifications\Mail;

use App\Notifications\Services\EmailRateLimiter;
use Illuminate\Mail\MailManager;

/**
 * Laravel's MailManager with every built mailer (configured, dynamic
 * organization_* mailers and on-demand Mail::build) sending through
 * RateLimitedTransport. Wrapping happens once per mailer, at the outermost
 * transport, so failover/roundrobin children are not counted twice.
 */
class RateLimitedMailManager extends MailManager
{
    public function build($config)
    {
        $mailer = parent::build($config);

        $mailer->setSymfonyTransport(new RateLimitedTransport(
            $mailer->getSymfonyTransport(),
            $this->app->make(EmailRateLimiter::class),
            (string) ($config['name'] ?? 'ondemand'),
        ));

        return $mailer;
    }
}
