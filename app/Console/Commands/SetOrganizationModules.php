<?php

namespace App\Console\Commands;

use App\Users\Models\Organization;
use App\Users\Models\OrganizationDisabledModule;
use App\Users\Services\OrganizationAccessService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Platform-operator switch for whole modules ("zones") per organization.
 * A disabled module overrides every group right: its rights are hidden and
 * rejected, and its routes (including the member's /me/* ones) answer 403.
 */
class SetOrganizationModules extends Command
{
    protected $signature = 'organization:modules:set {organization : Organization ID}
        {--disable=* : Module to disable (repeatable)}
        {--enable=* : Module to enable again (repeatable)}';

    protected $description = 'Disable or re-enable modules (zones) for one organization; with no option, list them.';

    public function handle(OrganizationAccessService $access): int
    {
        $id = $this->argument('organization');
        $organization = ctype_digit((string) $id) ? Organization::find((int) $id) : null;
        $disable = array_values(array_unique($this->option('disable')));
        $enable = array_values(array_unique($this->option('enable')));
        $available = $access->availableModules();

        if (! $organization) {
            $this->error('Invalid organization.');

            return self::FAILURE;
        }

        $unknown = array_diff([...$disable, ...$enable], $available);
        if ($unknown !== []) {
            $this->error('Unknown module(s): '.implode(', ', $unknown).'. Available: '.implode(', ', $available).'.');

            return self::FAILURE;
        }

        if (array_intersect($disable, $enable) !== []) {
            $this->error('Do not disable and enable the same module in one command.');

            return self::FAILURE;
        }

        if ($disable !== [] || $enable !== []) {
            DB::transaction(function () use ($organization, $disable, $enable, $access): void {
                $before = $this->storedModules($organization->id);

                OrganizationDisabledModule::query()
                    ->where('organization_id', $organization->id)
                    ->whereIn('module', $enable)
                    ->delete();

                foreach ($disable as $module) {
                    OrganizationDisabledModule::query()->firstOrCreate([
                        'organization_id' => $organization->id,
                        'module' => $module,
                    ]);
                }

                $after = $this->storedModules($organization->id);
                $access->forgetDisabledModules($organization->id);

                if ($before !== $after) {
                    DB::table('audit_logs')->insert([
                        'organization_id' => $organization->id,
                        'model_type' => Organization::class,
                        'model_id' => $organization->id,
                        'action' => 'updated',
                        'event_type' => 'organization.modules.updated',
                        'old_values' => json_encode(['disabled_modules' => $before]),
                        'new_values' => json_encode(['disabled_modules' => $after]),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
        }

        $disabled = $access->disabledModulesForOrganization($organization->id);
        $this->line(json_encode([
            'organization_id' => $organization->id,
            'disabled_modules' => $disabled,
            'enabled_modules' => array_values(array_diff($available, $disabled)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function storedModules(int $organizationId): array
    {
        return OrganizationDisabledModule::query()
            ->where('organization_id', $organizationId)
            ->orderBy('module')
            ->pluck('module')
            ->all();
    }
}
