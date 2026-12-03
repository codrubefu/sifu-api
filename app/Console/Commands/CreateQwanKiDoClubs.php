<?php

namespace App\Console\Commands;

use App\Users\Services\QwanKiDoClubProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

class CreateQwanKiDoClubs extends Command
{
    protected $signature = 'qwankido:create-clubs
        {file : CSV export of the registration form (columns: Nume, Club, E-mail, Domeniu)}
        {--password=qwankido : Password for every club administrator}
        {--plan=pro : Organization subscription plan code}';

    protected $description = 'Create one organization (admin, Qwan Ki Do location group, branch, grades, fees, event categories, trainings and a seminar) per club row of the registration CSV.';

    public function handle(QwanKiDoClubProvisioningService $provisioning): int
    {
        try {
            $clubs = $provisioning->clubsFromCsv($this->argument('file'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $password = (string) $this->option('password');
        if (mb_strlen($password) < 8) {
            $this->error('The password must have at least 8 characters.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = false;

        foreach ($clubs as $club) {
            $slug = $club['slug'] ?: '?';

            if (($existing = $provisioning->findProvisioned($club)) !== null) {
                $added = array_filter([
                    'grades' => $provisioning->ensureGrades($existing),
                    'services' => $provisioning->ensureServices($existing),
                    'trainings' => $provisioning->ensureTrainings($existing, $club['email']),
                ]);
                $rows[] = [$club['line'], $slug, $club['organization'], $club['email'], $added === []
                    ? 'skipped (already exists)'
                    : 'already exists (missing added: '.implode(', ', array_map(
                        fn (string $kind, int $count) => "{$count} {$kind}",
                        array_keys($added),
                        $added,
                    )).')'];

                continue;
            }

            $validator = Validator::make($club, [
                'organization' => ['required', 'string', 'max:255', Rule::unique('organizations', 'name')],
                'slug' => ['required', 'string', 'max:63', 'alpha_dash', Rule::unique('organizations', 'slug')],
                'email' => ['required', 'email', 'max:255'],
                'first_name' => ['required', 'string', 'max:255'],
                'last_name' => ['required', 'string', 'max:255'],
            ]);

            if ($validator->fails()) {
                $failed = true;
                $rows[] = [$club['line'], $slug, $club['organization'], $club['email'], 'error: '.implode(' ', $validator->errors()->all())];

                continue;
            }

            try {
                $result = $provisioning->provision($club, $password, (string) $this->option('plan'));
                $rows[] = [$club['line'], $slug, $club['organization'], $club['email'], "created (ID {$result['organization']->id})"];
            } catch (Throwable $exception) {
                $failed = true;
                $rows[] = [$club['line'], $slug, $club['organization'], $club['email'], 'error: '.$exception->getMessage()];
            }
        }

        $this->table(['CSV line', 'Slug', 'Organization', 'Admin e-mail', 'Result'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
