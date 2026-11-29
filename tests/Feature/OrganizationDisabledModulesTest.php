<?php

namespace Tests\Feature;

use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\OrganizationDisabledModule;
use App\Users\Models\Right;
use App\Users\Models\User;
use App\Users\Services\OrganizationAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationDisabledModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_module_hides_rights_and_blocks_admin_and_member_routes(): void
    {
        [$user, $token] = $this->authenticatedUserWithRights([
            'profile.view', 'rights.view', 'groups.manage', 'user-documents.view', 'user-documents.upload',
        ]);
        $this->disableModule($user->organization_id, 'user-documents');
        $documentRight = Right::query()->where('name', 'user-documents.view')->firstOrFail();
        $member = User::factory()->create(['organization_id' => $user->organization_id]);
        $auth = ['Authorization' => "Bearer {$token}"];

        $this->withHeaders($auth)->getJson('/api/rights?per_page=100')
            ->assertOk()
            ->assertJsonMissing(['name' => 'user-documents.view'])
            ->assertJsonFragment(['name' => 'rights.view']);

        $this->withHeaders($auth)->getJson("/api/rights/{$documentRight->id}")->assertNotFound();

        $this->withHeaders($auth)->postJson('/api/groups', [
            'name' => 'docs', 'label' => 'Docs', 'right_ids' => [$documentRight->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['right_ids']);

        $this->withHeaders($auth)->getJson("/api/users/{$member->id}/documents")
            ->assertForbidden()
            ->assertJson(['message' => 'Module disabled.', 'module' => 'user-documents']);

        $this->withHeaders($auth)->getJson('/api/me/documents')
            ->assertForbidden()
            ->assertJson(['module' => 'user-documents']);

        $this->withHeaders($auth)->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.disabled_modules', ['user-documents'])
            ->assertJsonMissing(['name' => 'user-documents.view'])
            ->assertJsonFragment(['name' => 'profile.view']);
    }

    public function test_other_organizations_are_not_affected(): void
    {
        [$user, $token] = $this->authenticatedUserWithRights(['profile.view', 'user-documents.view']);
        $other = Organization::factory()->create();
        $this->disableModule($other->id, 'user-documents');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me/documents')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.disabled_modules', []);

        $this->assertTrue($user->fresh()->hasRight('user-documents.view'));
    }

    public function test_cli_disables_enables_and_validates_modules(): void
    {
        $organization = Organization::factory()->create();

        $this->artisan('organization:modules:set', ['organization' => $organization->id, '--disable' => ['user-documents', 'grades']])
            ->assertSuccessful();
        $this->assertDatabaseHas('organization_disabled_modules', ['organization_id' => $organization->id, 'module' => 'grades']);
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $organization->id, 'event_type' => 'organization.modules.updated']);
        $this->assertTrue(app(OrganizationAccessService::class)->isModuleDisabled('user-documents', $organization->id));

        $this->artisan('organization:modules:set', ['organization' => $organization->id, '--enable' => ['grades']])
            ->assertSuccessful();
        $this->assertDatabaseMissing('organization_disabled_modules', ['organization_id' => $organization->id, 'module' => 'grades']);
        $this->assertFalse(app(OrganizationAccessService::class)->isModuleDisabled('grades', $organization->id));

        $this->artisan('organization:modules:set', ['organization' => $organization->id, '--disable' => ['nope']])
            ->assertFailed();
        $this->artisan('organization:modules:set', ['organization' => 999999])->assertFailed();
        $this->artisan('organization:modules:set', ['organization' => $organization->id])->assertSuccessful();
    }

    private function disableModule(int $organizationId, string $module): void
    {
        OrganizationDisabledModule::query()->create(['organization_id' => $organizationId, 'module' => $module]);
        app(OrganizationAccessService::class)->forgetDisabledModules($organizationId);
    }

    private function authenticatedUserWithRights(array $rightNames): array
    {
        $user = User::factory()->create(['email' => fake()->unique()->safeEmail(), 'password' => 'password']);
        $group = Group::query()->create([
            'name' => fake()->unique()->slug(),
            'label' => 'Test Group',
            'organization_id' => $user->organization_id,
        ]);

        foreach ($rightNames as $rightName) {
            $group->rights()->attach(Right::query()->firstOrCreate(['name' => $rightName], ['label' => $rightName]));
        }

        $user->groups()->attach($group);

        $token = $this->postJson('/api/login', [
            'email' => $user->email,
            'organization_id' => $user->organization_id,
            'password' => 'password',
        ])->json('token');

        return [$user, $token];
    }
}
