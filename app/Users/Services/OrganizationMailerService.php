<?php

namespace App\Users\Services;

use App\Users\Models\Organization;
use App\Users\Support\SmtpHostGuard;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;

class OrganizationMailerService
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    /**
     * Register a dynamic Laravel mailer built from the organization's SMTP
     * settings and return its name, or null when the organization has no usable
     * settings (callers should then fall back to the system default mailer).
     * Settings are ignored when the organization's `smtp-settings` module is
     * disabled, so mail goes through the application's own SMTP.
     */
    public function mailerNameFor(Organization $organization): ?string
    {
        if ($this->access->isModuleDisabled('smtp-settings', $organization->id)) {
            return null;
        }

        $settings = $organization->smtpSetting;

        if (! $settings || ! $settings->active || blank($settings->host) || blank($settings->from_address)) {
            return null;
        }

        // Re-checked at send time (DNS may have changed since the settings were saved).
        if (! SmtpHostGuard::isAllowed($settings->host) || ! in_array((int) $settings->port, SmtpHostGuard::ALLOWED_PORTS, true)) {
            Log::warning('Organization SMTP settings rejected: host or port not allowed; using system mailer.', [
                'organization_id' => $organization->id,
            ]);

            return null;
        }

        $mailerName = 'organization_'.$organization->id;

        config(["mail.mailers.{$mailerName}" => [
            'transport' => 'smtp',
            // Laravel derives the scheme from the port unless given: "ssl" means implicit TLS.
            'scheme' => $settings->encryption === 'ssl' ? 'smtps' : null,
            'host' => $settings->host,
            'port' => $settings->port,
            'encryption' => $settings->encryption,
            'username' => $settings->username,
            'password' => $settings->password,
            'timeout' => config('mail.mailers.smtp.timeout'),
        ]]);

        return $mailerName;
    }

    /**
     * Apply the organization's SMTP settings to a Mailable, falling back to
     * the system default mailer/from address when the organization has none.
     */
    public function apply(Mailable $mailable, Organization $organization): Mailable
    {
        $mailerName = $this->mailerNameFor($organization);

        if (! $mailerName) {
            return $mailable;
        }

        $settings = $organization->smtpSetting;

        return $mailable->mailer($mailerName)->from($settings->from_address, $settings->from_name);
    }
}
