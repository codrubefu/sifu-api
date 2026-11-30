<?php

namespace Tests\Feature\Events;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Events\Models\TrainingGroup;
use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrainingGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_crud_orders_groups_and_counts_members_and_events(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['events.manage']);
        $auth = ['Authorization' => "Bearer {$token}"];

        $advanced = $this->withHeaders($auth)->postJson('/api/training-groups', ['name' => 'Avansați', 'color' => '#dc2626', 'sort_order' => 3])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Avansați')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.members_count', 0)
            ->json('data.id');
        $beginners = $this->withHeaders($auth)->postJson('/api/training-groups', ['name' => 'Începători', 'sort_order' => 1])
            ->assertCreated()
            ->json('data.id');

        $this->withHeaders($auth)->postJson('/api/training-groups', ['name' => 'Începători'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
        $this->withHeaders($auth)->postJson('/api/training-groups', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $this->assertSame((int) $admin->organization_id, (int) TrainingGroup::query()->findOrFail($beginners)->organization_id);

        $this->withHeaders($auth)->getJson('/api/training-groups')
            ->assertOk()
            ->assertJsonPath('data.0.id', $beginners)
            ->assertJsonPath('data.1.id', $advanced);

        // PATCH without name keeps it; renaming to its own name is not a duplicate.
        $this->withHeaders($auth)->patchJson("/api/training-groups/{$advanced}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name', 'Avansați')
            ->assertJsonPath('data.is_active', false);
        $this->withHeaders($auth)->patchJson("/api/training-groups/{$advanced}", ['name' => 'Avansați'])->assertOk();
        $this->withHeaders($auth)->getJson('/api/training-groups?is_active=1')->assertOk()->assertJsonCount(1, 'data');

        $member = User::factory()->create(['organization_id' => $admin->organization_id]);
        TrainingGroup::query()->findOrFail($advanced)->members()->attach($member);
        $event = Event::query()->create($this->eventData($admin->organization_id));
        $event->trainingGroups()->attach($advanced);

        $this->withHeaders($auth)->getJson("/api/training-groups/{$advanced}")
            ->assertOk()
            ->assertJsonPath('data.members_count', 1)
            ->assertJsonPath('data.events_count', 1);

        $this->withHeaders($auth)->deleteJson("/api/training-groups/{$advanced}")->assertNoContent();
        $this->assertDatabaseMissing('training_groups', ['id' => $advanced]);
        $this->assertDatabaseMissing('training_group_user', ['training_group_id' => $advanced]);
        $this->assertDatabaseMissing('event_training_group', ['training_group_id' => $advanced]);
        $this->assertDatabaseHas('events', ['id' => $event->id, 'deleted_at' => null]);
    }

    public function test_view_right_cannot_write_and_other_organizations_are_hidden(): void
    {
        [$viewer, $token] = $this->authenticatedUserWithRights(['events.view']);
        $auth = ['Authorization' => "Bearer {$token}"];
        $own = TrainingGroup::query()->create(['organization_id' => $viewer->organization_id, 'name' => 'Adulți']);
        $foreign = TrainingGroup::query()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Adulți']);

        $this->withHeaders($auth)->getJson('/api/training-groups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
        $this->withHeaders($auth)->getJson("/api/training-groups/{$foreign->id}")->assertNotFound();
        $this->withHeaders($auth)->postJson('/api/training-groups', ['name' => 'X'])->assertForbidden();
        $this->withHeaders($auth)->putJson("/api/training-groups/{$own->id}/members", ['user_ids' => []])->assertForbidden();
    }

    public function test_sync_members_validates_organization_and_replaces_membership(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['events.manage']);
        $auth = ['Authorization' => "Bearer {$token}"];
        $group = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Copii']);
        $first = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'A']);
        $second = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'B']);
        $foreign = User::factory()->create(['organization_id' => Organization::factory()->create()->id]);

        $this->withHeaders($auth)->putJson("/api/training-groups/{$group->id}/members", ['user_ids' => [$first->id, $foreign->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user_ids.1']);

        $this->withHeaders($auth)->putJson("/api/training-groups/{$group->id}/members", ['user_ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.members_count', 2);

        $this->withHeaders($auth)->putJson("/api/training-groups/{$group->id}/members", ['user_ids' => [$second->id]])
            ->assertOk()
            ->assertJsonPath('data.members_count', 1);

        $this->withHeaders($auth)->getJson("/api/training-groups/{$group->id}/members")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second->id);
    }

    public function test_user_payload_filter_and_me_endpoint_expose_training_groups(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['users.view', 'users.manage']);
        $auth = ['Authorization' => "Bearer {$token}"];
        $kids = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Copii']);
        $foreign = TrainingGroup::query()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Copii']);
        $member = User::factory()->create(['organization_id' => $admin->organization_id, 'password' => 'password']);
        User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->withHeaders($auth)->patchJson("/api/users/{$member->id}", ['training_group_ids' => [$foreign->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['training_group_ids.0']);

        $this->withHeaders($auth)->patchJson("/api/users/{$member->id}", ['training_group_ids' => [$kids->id]])
            ->assertOk()
            ->assertJsonPath('data.training_groups.0.id', $kids->id);

        // Omitting training_group_ids keeps the membership.
        $this->withHeaders($auth)->patchJson("/api/users/{$member->id}", ['first_name' => 'Ana'])->assertOk();
        $this->assertDatabaseHas('training_group_user', ['training_group_id' => $kids->id, 'user_id' => $member->id]);

        $this->withHeaders($auth)->getJson("/api/users?training_group_id={$kids->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->id);
        $this->withHeaders($auth)->getJson("/api/users?training_group_id={$foreign->id}")->assertStatus(422);

        $memberToken = $this->postJson('/api/login', [
            'email' => $member->email,
            'organization_id' => $member->organization_id,
            'password' => 'password',
        ])->json('token');
        $this->withHeader('Authorization', "Bearer {$memberToken}")->getJson('/api/me/training-groups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Copii');
    }

    public function test_eligible_participants_flag_and_restrict_training_group_members(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['event_participants.manage']);
        $auth = ['Authorization' => "Bearer {$token}"];
        $kids = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Copii']);
        $adults = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Adulți']);
        $event = Event::query()->create($this->eventData($admin->organization_id));
        $event->trainingGroups()->attach([$kids->id, $adults->id]);
        $occurrence = EventOccurrence::query()->create([
            'organization_id' => $admin->organization_id,
            'event_id' => $event->id,
            'occurrence_date' => now()->toDateString(),
            'start_datetime' => now()->addHour(),
            'end_datetime' => now()->addHours(2),
            'status' => 'scheduled',
        ]);

        $outsider = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'Aaa']);
        $kid = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'Zzz']);
        $adult = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'Mmm']);
        $kids->members()->attach($kid);
        $adults->members()->attach($adult);

        $rows = collect($this->withHeaders($auth)->getJson("/api/event-occurrences/{$occurrence->id}/eligible-participants?per_page=100&include_ineligible=1")
            ->assertOk()
            ->json('data'));
        // Group members first (by name), then everyone else.
        $this->assertSame([$adult->id, $kid->id], $rows->take(2)->pluck('id')->all());
        $this->assertTrue($rows->firstWhere('id', $kid->id)['in_training_group']);
        $this->assertTrue($rows->firstWhere('id', $kid->id)['eligible']);
        $this->assertFalse($rows->firstWhere('id', $outsider->id)['in_training_group']);
        // Outside the event's training groups = not eligible (can be forced).
        $this->assertFalse($rows->firstWhere('id', $outsider->id)['eligible']);

        $default = $this->withHeaders($auth)->getJson("/api/event-occurrences/{$occurrence->id}/eligible-participants?per_page=100")
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing([$kid->id, $adult->id], array_column($default, 'id'));

        $restricted = $this->withHeaders($auth)->getJson("/api/event-occurrences/{$occurrence->id}/eligible-participants?training_group_only=1")
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing([$kid->id, $adult->id], array_column($restricted, 'id'));
    }

    public function test_adding_a_user_outside_the_event_training_groups_needs_force(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['event_participants.manage']);
        $auth = ['Authorization' => "Bearer {$token}"];
        $kids = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Copii']);
        $event = Event::query()->create($this->eventData($admin->organization_id));
        $event->trainingGroups()->attach($kids->id);
        $occurrence = $this->occurrenceFor($event);
        $future = $this->occurrenceFor($event, now()->addWeek());
        $kid = User::factory()->create(['organization_id' => $admin->organization_id]);
        $kids->members()->attach($kid);
        $outsider = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->withHeaders($auth)->postJson("/api/event-occurrences/{$occurrence->id}/participants", ['user_id' => $outsider->id])
            ->assertForbidden()
            ->assertJsonPath('reason', 'not_in_training_group')
            ->assertJsonPath('not_in_training_group', true);

        $this->withHeaders($auth)->postJson("/api/event-occurrences/{$occurrence->id}/participants/bulk", ['user_ids' => [$kid->id, $outsider->id]])
            ->assertForbidden()
            ->assertJsonPath('reason', 'not_in_training_group')
            ->assertJsonPath('not_in_training_group_user_ids', [$outsider->id]);
        $this->assertDatabaseMissing('event_occurrence_user', ['event_occurrence_id' => $occurrence->id]);

        // Force needs checkins.override.
        $this->withHeaders($auth)->postJson("/api/event-occurrences/{$occurrence->id}/participants", ['user_id' => $outsider->id, 'force' => true])
            ->assertForbidden()
            ->assertJsonPath('reason', 'override_not_allowed');

        // Members are added normally.
        $this->withHeaders($auth)->postJson("/api/event-occurrences/{$occurrence->id}/participants", ['user_id' => $kid->id])
            ->assertCreated()
            ->assertJsonPath('forced', false);

        [, $overrideToken] = $this->authenticatedUserWithRights(['event_participants.manage', 'checkins.override'], $admin->organization_id);
        $overrideAuth = ['Authorization' => "Bearer {$overrideToken}"];

        // Forced only past the group check: not an access override.
        $this->withHeaders($overrideAuth)->postJson("/api/event-occurrences/{$occurrence->id}/participants/bulk", [
            'user_ids' => [$outsider->id],
            'force' => true,
            'apply_to_future_occurrences' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('forced_user_ids', [$outsider->id])
            ->assertJsonPath('data.0.access_override', false)
            ->assertJsonPath('future_occurrences_updated.0.occurrence_id', $future->id)
            ->assertJsonPath('future_occurrences_updated.0.skipped.0.reason', 'not_in_training_group');
        $this->assertDatabaseMissing('event_occurrence_user', ['event_occurrence_id' => $future->id, 'user_id' => $outsider->id]);
    }

    public function test_events_without_training_groups_accept_everyone(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['event_participants.manage']);
        $occurrence = $this->occurrenceFor(Event::query()->create($this->eventData($admin->organization_id)));
        $member = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/participants", ['user_id' => $member->id])
            ->assertCreated()
            ->assertJsonPath('forced', false);
    }

    private function occurrenceFor(Event $event, ?\Illuminate\Support\Carbon $date = null): EventOccurrence
    {
        $date ??= now();

        return EventOccurrence::query()->create([
            'organization_id' => $event->organization_id,
            'event_id' => $event->id,
            'occurrence_date' => $date->toDateString(),
            'start_datetime' => $date->copy()->addHour(),
            'end_datetime' => $date->copy()->addHours(2),
            'status' => 'scheduled',
        ]);
    }

    public function test_migration_moves_legacy_event_group_into_training_groups(): void
    {
        $migration = require database_path('migrations/2026_12_01_000001_create_training_groups.php');
        $migration->down();
        $this->assertTrue(Schema::hasColumn('events', 'group_id'));

        $organization = Organization::factory()->create();
        $member = User::factory()->create(['organization_id' => $organization->id]);
        $group = Group::query()->create(['organization_id' => $organization->id, 'name' => 'Juniori', 'label' => 'Juniori']);
        $group->users()->attach($member);
        $eventId = DB::table('events')->insertGetId([...$this->eventData($organization->id), 'group_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);
        $secondEventId = DB::table('events')->insertGetId([...$this->eventData($organization->id), 'group_id' => $group->id, 'created_at' => now(), 'updated_at' => now()]);
        $plainEventId = DB::table('events')->insertGetId([...$this->eventData($organization->id), 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('events', 'group_id'));
        $trainingGroup = DB::table('training_groups')->where('organization_id', $organization->id)->where('name', 'Juniori')->first();
        $this->assertNotNull($trainingGroup);
        $this->assertSame(1, DB::table('training_groups')->count());
        $this->assertDatabaseHas('training_group_user', ['training_group_id' => $trainingGroup->id, 'user_id' => $member->id]);
        $this->assertDatabaseHas('event_training_group', ['event_id' => $eventId, 'training_group_id' => $trainingGroup->id]);
        $this->assertDatabaseHas('event_training_group', ['event_id' => $secondEventId, 'training_group_id' => $trainingGroup->id]);
        $this->assertDatabaseMissing('event_training_group', ['event_id' => $plainEventId]);
        $this->assertSame(3, DB::table('events')->count());
    }

    public function test_migration_assigns_global_legacy_group_to_each_event_organization(): void
    {
        $migration = require database_path('migrations/2026_12_01_000001_create_training_groups.php');
        $migration->down();

        $first = Organization::factory()->create();
        $second = Organization::factory()->create();
        $firstMember = User::factory()->create(['organization_id' => $first->id]);
        $secondMember = User::factory()->create(['organization_id' => $second->id]);
        $global = Group::query()->create(['organization_id' => null, 'name' => 'staff-global', 'label' => 'Staff']);
        $global->users()->attach([$firstMember->id, $secondMember->id]);
        $ownGroup = Group::query()->create(['organization_id' => $first->id, 'name' => 'staff-own', 'label' => 'Staff']);
        $firstEvent = DB::table('events')->insertGetId([...$this->eventData($first->id), 'group_id' => $global->id, 'created_at' => now(), 'updated_at' => now()]);
        $firstOwnEvent = DB::table('events')->insertGetId([...$this->eventData($first->id), 'group_id' => $ownGroup->id, 'created_at' => now(), 'updated_at' => now()]);
        $secondEvent = DB::table('events')->insertGetId([...$this->eventData($second->id), 'group_id' => $global->id, 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertSame(0, DB::table('training_groups')->whereNull('organization_id')->count());
        $firstGroupId = DB::table('event_training_group')->where('event_id', $firstEvent)->value('training_group_id');
        $secondGroupId = DB::table('event_training_group')->where('event_id', $secondEvent)->value('training_group_id');
        $this->assertDatabaseHas('training_groups', ['id' => $firstGroupId, 'organization_id' => $first->id]);
        $this->assertDatabaseHas('training_groups', ['id' => $secondGroupId, 'organization_id' => $second->id]);
        $this->assertNotSame($firstGroupId, DB::table('event_training_group')->where('event_id', $firstOwnEvent)->value('training_group_id'));
        $this->assertSame(2, DB::table('training_groups')->where('organization_id', $first->id)->count());
        $this->assertSame([$firstMember->id], DB::table('training_group_user')->where('training_group_id', $firstGroupId)->pluck('user_id')->all());
        $this->assertSame([$secondMember->id], DB::table('training_group_user')->where('training_group_id', $secondGroupId)->pluck('user_id')->all());
    }

    private function eventData(int $organizationId): array
    {
        return [
            'organization_id' => $organizationId,
            'title' => 'Antrenament',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'recurrence_type' => 'once',
            'start_date' => now()->toDateString(),
            'requires_active_service' => false,
            'requires_payment' => false,
            'status' => 'active',
        ];
    }

    private function authenticatedUserWithRights(array $rightNames, ?int $organizationId = null): array
    {
        $user = User::factory()->create(['password' => 'password', ...($organizationId ? ['organization_id' => $organizationId] : [])]);
        $group = Group::query()->create(['name' => fake()->unique()->slug(), 'label' => 'Test Group', 'organization_id' => $user->organization_id]);

        foreach ($rightNames as $rightName) {
            $right = Right::query()->firstOrCreate(['name' => $rightName], ['label' => $rightName]);
            $group->rights()->attach($right);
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
