<?php

namespace Tests\Feature;

use App\Users\Models\Location;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditCrossTenantWritesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_success_when_no_cross_tenant_write_exists(): void
    {
        $organization = Organization::factory()->create();
        $actor = User::factory()->create(['organization_id' => $organization->id]);
        $this->auditEntry($actor, $organization->id);

        $this->artisan('security:cross-tenant-writes')
            ->expectsOutputToContain('No cross-tenant writes found')
            ->assertSuccessful();
    }

    public function test_lists_writes_on_another_organizations_records(): void
    {
        $own = Organization::factory()->create();
        $other = Organization::factory()->create();
        $actor = User::factory()->create(['organization_id' => $own->id]);
        $this->auditEntry($actor, $own->id);
        $this->auditEntry($actor, $other->id);

        $this->artisan('security:cross-tenant-writes')
            ->expectsOutputToContain('1 cross-tenant audit entries found.')
            ->assertFailed();
    }

    private function auditEntry(User $actor, int $recordOrganizationId): void
    {
        DB::table('audit_logs')->insert([
            'organization_id' => $recordOrganizationId,
            'model_type' => Location::class,
            'model_id' => 1,
            'action' => 'updated',
            'event_type' => 'location.updated',
            'changed_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
