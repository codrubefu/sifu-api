<?php

namespace App\Console\Commands;

use App\Users\Mail\QwanKiDoClubWelcomeMail;
use App\Users\Models\User;
use App\Users\Services\QwanKiDoClubProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

class NotifyQwanKiDoClubs extends Command
{
    protected $signature = 'qwankido:notify-clubs
        {file : The same registration CSV used by qwankido:create-clubs}
        {--dry-run : Only list the recipients, send nothing}
        {--force : Send without confirmation}';

    protected $description = 'E-mail the administrator of every provisioned club in the CSV that the club account is ready (login address, password setup link, what was set up).';

    public function handle(QwanKiDoClubProvisioningService $provisioning): int
    {
        try {
            $clubs = $provisioning->clubsFromCsv($this->argument('file'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        $recipients = [];

        foreach ($clubs as $club) {
            // Only organizations whose slug AND administrator e-mail match the row are used.
            $organization = $club['slug'] !== '' && $club['email'] !== '' ? $provisioning->findProvisioned($club) : null;
            $admin = $organization === null ? null : User::withoutGlobalScopes()
                ->with('organization')
                ->where('organization_id', $organization->id)
                ->where('email', $club['email'])
                ->first();

            if ($admin === null || isset($recipients[$admin->id])) {
                $rows[] = [$club['line'], $club['slug'] ?: '?', $club['email'], $admin === null ? 'skipped (club not found)' : 'skipped (duplicate row)'];

                continue;
            }

            $recipients[$admin->id] = $admin;
            $rows[] = [$club['line'], $club['slug'], $club['email'], $this->option('dry-run') ? 'would be sent' : 'to send'];
        }

        $this->table(['CSV line', 'Slug', 'Admin e-mail', 'Result'], $rows);

        if ($recipients === [] || $this->option('dry-run')) {
            $this->info(count($recipients).' e-mails would be sent.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Send the welcome e-mail to these '.count($recipients).' administrators?')) {
            $this->warn('Sending cancelled.');

            return self::SUCCESS;
        }

        foreach ($recipients as $admin) {
            Mail::to($admin->email)->queue(new QwanKiDoClubWelcomeMail($admin));
        }

        $this->info('Queued '.count($recipients).' e-mails.');

        return self::SUCCESS;
    }
}
