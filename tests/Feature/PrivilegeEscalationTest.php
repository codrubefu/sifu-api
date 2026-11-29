<?php

namespace Tests\Feature;

use App\Users\Models\Group;
use App\Users\Models\Location;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivilegeEscalationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
    }

    public function test_user_manager_cannot_assign_himself_a_more_privileged_group(): void
    {
        [$actor, $token] = $this->actorWithRights(['users.manage', 'users.view']);
        $adminGroup = $this->groupWithRights('org-admin', ['users.manage', 'users.view', 'groups.manage', 'payments.manage']);

        $this->withToken($token)
            ->patchJson("/api/users/{$actor->id}", ['group_ids' => [$adminGroup->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group_ids');

        $this->assertDatabaseMissing('group_user', ['user_id' => $actor->id, 'group_id' => $adminGroup->id]);
    }

    public function test_user_manager_cannot_grant_a_more_privileged_group_to_another_user(): void
    {
        [, $token] = $this->actorWithRights(['users.manage', 'users.view']);
        $member = User::factory()->create(['organization_id' => $this->organization->id]);
        $adminGroup = $this->groupWithRights('org-admin', ['users.manage', 'groups.manage']);

        $this->withToken($token)
            ->patchJson("/api/clients/{$member->id}", ['group_ids' => [$adminGroup->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group_ids');

        $this->withToken($token)
            ->postJson('/api/users', [
                'first_name' => 'New', 'last_name' => 'Admin', 'email' => 'new-admin@example.com',
                'group_ids' => [$adminGroup->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group_ids');
    }

    public function test_user_manager_can_grant_groups_within_own_rights(): void
    {
        [, $token] = $this->actorWithRights(['users.manage', 'users.view']);
        $member = User::factory()->create(['organization_id' => $this->organization->id]);
        $memberGroup = $this->groupWithRights('members', ['profile.view']);

        $this->withToken($token)
            ->patchJson("/api/clients/{$member->id}", ['group_ids' => [$memberGroup->id]])
            ->assertOk();

        $this->assertDatabaseHas('group_user', ['user_id' => $member->id, 'group_id' => $memberGroup->id]);
    }

    public function test_user_manager_cannot_take_over_a_more_privileged_account(): void
    {
        [, $token] = $this->actorWithRights(['users.manage', 'users.view']);
        $admin = User::factory()->create(['organization_id' => $this->organization->id, 'email' => 'admin@example.com']);
        $admin->groups()->attach($this->groupWithRights('org-admin', ['users.manage', 'users.view', 'groups.manage']));

        $this->withToken($token)
            ->patchJson("/api/administrators/{$admin->id}", ['password' => 'Parola1234567'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');

        $this->withToken($token)
            ->patchJson("/api/administrators/{$admin->id}", ['email' => 'attacker@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');

        $this->withToken($token)
            ->deleteJson("/api/administrators/{$admin->id}")
            ->assertForbidden();

        $this->assertSame('admin@example.com', $admin->fresh()->email);
    }

    public function test_user_cannot_change_own_groups(): void
    {
        [$actor, $token] = $this->actorWithRights(['users.manage', 'users.view']);
        $otherGroup = $this->groupWithRights('members', ['profile.view']);

        $this->withToken($token)
            ->patchJson("/api/users/{$actor->id}", ['group_ids' => [$otherGroup->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group_ids');
    }

    public function test_group_manager_cannot_add_rights_he_does_not_hold(): void
    {
        [$actor, $token] = $this->actorWithRights(['groups.manage', 'groups.view']);
        $ownGroup = $actor->groups()->first();
        $usersManage = Right::query()->firstOrCreate(['name' => 'users.manage'], ['label' => 'users.manage']);

        $this->withToken($token)
            ->patchJson("/api/groups/{$ownGroup->id}", ['right_ids' => [...$ownGroup->rights()->pluck('rights.id'), $usersManage->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('right_ids');

        $this->withToken($token)
            ->postJson('/api/groups', ['name' => 'escalated', 'label' => 'Escalated', 'right_ids' => [$usersManage->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('right_ids');
    }

    public function test_group_manager_cannot_modify_a_more_privileged_group(): void
    {
        [, $token] = $this->actorWithRights(['groups.manage', 'groups.view']);
        $adminGroup = $this->groupWithRights('org-admin', ['groups.manage', 'users.manage']);

        $this->withToken($token)
            ->patchJson("/api/groups/{$adminGroup->id}", ['label' => 'Hijacked'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group');

        $this->withToken($token)
            ->deleteJson("/api/groups/{$adminGroup->id}")
            ->assertForbidden();
    }

    public function test_global_rows_are_read_only_for_tenants(): void
    {
        [, $token] = $this->actorWithRights(['groups.manage', 'groups.view', 'locations.manage', 'locations.view']);
        $globalGroup = Group::query()->create(['name' => 'global-staff', 'label' => 'Global staff', 'organization_id' => null]);
        $globalLocation = Location::query()->create(['name' => 'Global location', 'organization_id' => null]);

        $this->withToken($token)
            ->patchJson("/api/groups/{$globalGroup->id}", ['label' => 'Changed'])
            ->assertForbidden();
        $this->withToken($token)->deleteJson("/api/groups/{$globalGroup->id}")->assertForbidden();
        $this->withToken($token)
            ->patchJson("/api/locations/{$globalLocation->id}", ['description' => 'Changed'])
            ->assertForbidden();
        $this->withToken($token)->deleteJson("/api/locations/{$globalLocation->id}")->assertForbidden();

        $this->assertDatabaseHas('groups', ['id' => $globalGroup->id, 'label' => 'Global staff']);
        $this->assertDatabaseHas('locations', ['id' => $globalLocation->id]);
    }

    public function test_global_groups_cannot_be_assigned_to_users(): void
    {
        [, $token] = $this->actorWithRights(['users.manage', 'users.view']);
        $member = User::factory()->create(['organization_id' => $this->organization->id]);
        $globalGroup = Group::query()->create(['name' => 'global-admin', 'label' => 'Global admin', 'organization_id' => null]);

        $this->withToken($token)
            ->patchJson("/api/users/{$member->id}", ['group_ids' => [$globalGroup->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group_ids.0');
    }

    /**
     * @param  list<string>  $rightNames
     */
    private function groupWithRights(string $name, array $rightNames): Group
    {
        $group = Group::query()->create([
            'name' => $name.'-'.fake()->unique()->numberBetween(1, 1_000_000),
            'label' => $name,
            'organization_id' => $this->organization->id,
        ]);

        foreach ($rightNames as $rightName) {
            $group->rights()->attach(Right::query()->firstOrCreate(['name' => $rightName], ['label' => $rightName]));
        }

        return $group;
    }

    /**
     * @param  list<string>  $rightNames
     * @return array{0: User, 1: string}
     */
    private function actorWithRights(array $rightNames): array
    {
        $user = User::factory()->create([
            'organization_id' => $this->organization->id,
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
        ]);
        $user->groups()->attach($this->groupWithRights('actor', $rightNames));

        $token = $this->postJson('/api/login', [
            'email' => $user->email,
            'organization_id' => $user->organization_id,
            'password' => 'password',
        ])->json('token');

        return [$user, $token];
    }
}
