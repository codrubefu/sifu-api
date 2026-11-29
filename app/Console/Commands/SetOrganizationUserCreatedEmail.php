<?php

namespace App\Console\Commands;

use App\Users\Models\Organization;
use Illuminate\Console\Command;

/**
 * Platform-operator switch: when enabled, every user created in the
 * organization (with an email) receives an "account created" mail whose link
 * opens the SPA's forgot-password form so the user can set a password.
 */
class SetOrganizationUserCreatedEmail extends Command
{
    protected $signature = 'organization:user-created-email {organization : Organization ID}
        {--enable : Send the account-created email on user creation}
        {--disable : Do not send the account-created email}';

    protected $description = 'Toggle the "send email on user creation" option for one organization; with no option, show it.';

    public function handle(): int
    {
        $id = $this->argument('organization');
        $organization = ctype_digit((string) $id) ? Organization::find((int) $id) : null;

        if (! $organization) {
            $this->error('Invalid organization.');

            return self::FAILURE;
        }

        if ($this->option('enable') && $this->option('disable')) {
            $this->error('Use either --enable or --disable.');

            return self::FAILURE;
        }

        if ($this->option('enable') || $this->option('disable')) {
            $organization->send_user_created_email = (bool) $this->option('enable');
            $organization->save();
        }

        $this->info(sprintf(
            'Organization %d: send_user_created_email = %s',
            $organization->id,
            $organization->send_user_created_email ? 'true' : 'false',
        ));

        return self::SUCCESS;
    }
}
