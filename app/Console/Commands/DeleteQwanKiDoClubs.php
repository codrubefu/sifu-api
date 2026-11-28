<?php

namespace App\Console\Commands;

use App\Users\Services\QwanKiDoClubProvisioningService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class DeleteQwanKiDoClubs extends Command
{
    protected $signature = 'qwankido:delete-clubs
        {--file= : PHP file returning the club list (default: database/data/qwankido_clubs.php)}
        {--force : Delete without confirmation}';

    protected $description = 'Delete the organizations created by qwankido:create-clubs, with all their data.';

    public function handle(QwanKiDoClubProvisioningService $provisioning): int
    {
        try {
            $clubs = $provisioning->clubs($this->option('file'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        // Only organizations whose slug AND administrator e-mail match the list are touched.
        $targets = collect($clubs)
            ->map(fn (array $club) => $provisioning->findProvisioned($club))
            ->filter()
            ->unique('id')
            ->values();

        if ($targets->isEmpty()) {
            $this->info('No listed organization exists.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'Slug', 'Organization'], $targets->map(fn ($organization) => [$organization->id, $organization->slug, $organization->name])->all());

        if (! $this->option('force') && ! $this->confirm("Delete these {$targets->count()} organizations and all their data?")) {
            $this->warn('Deletion cancelled.');

            return self::SUCCESS;
        }

        foreach ($targets as $organization) {
            $provisioning->purge($organization);
        }

        $this->info("Deleted {$targets->count()} organizations.");

        return self::SUCCESS;
    }
}
