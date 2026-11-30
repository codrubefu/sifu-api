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
use Tests\TestCase;

class InstructorScopeTest extends TestCase
{
    use RefreshDatabase;

    private const INSTRUCTOR_RIGHTS = ['events.view', 'event_participants.view', 'event_participants.manage', 'checkins.manage', 'users.view'];

    public function test_scoped_instructor_sees_only_own_events_and_occurrences(): void
    {
        [$instructor, $token] = $this->authenticatedUserWithRights([...self::INSTRUCTOR_RIGHTS, 'events.scope_own']);
        [$own, $ownOccurrence] = $this->eventWithOccurrence($instructor->organization_id, $instructor->id, 'Copii');
        [$foreign, $foreignOccurrence] = $this->eventWithOccurrence($instructor->organization_id, null, 'Adulți');

        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/events')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);

        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/event-occurrences')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ownOccurrence->id);

        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/check-ins/occurrences/current')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ownOccurrence->id);

        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/events/{$foreign->id}")->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/events/{$foreign->id}/occurrences")->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/event-occurrences/{$foreignOccurrence->id}")->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/events/{$own->id}")->assertOk();
    }

    public function test_scoped_instructor_cannot_act_on_foreign_occurrence_participants(): void
    {
        [$instructor, $token] = $this->authenticatedUserWithRights([...self::INSTRUCTOR_RIGHTS, 'events.scope_own']);
        [, $ownOccurrence] = $this->eventWithOccurrence($instructor->organization_id, $instructor->id, 'Copii');
        [, $foreignOccurrence] = $this->eventWithOccurrence($instructor->organization_id, null, 'Adulți');
        $member = User::factory()->create(['organization_id' => $instructor->organization_id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$foreignOccurrence->id}/participants")->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$foreignOccurrence->id}/participants", ['user_id' => $member->id])->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$foreignOccurrence->id}/roster")->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$foreignOccurrence->id}/attendance", ['attended' => [$member->id]])->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/check-ins/confirm', ['user_id' => $member->id, 'occurrence_id' => $foreignOccurrence->id])->assertForbidden();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/check-ins/confirm', ['user_id' => $member->id, 'occurrence_id' => $ownOccurrence->id])->assertOk();
        $this->assertDatabaseMissing('event_occurrence_user', ['event_occurrence_id' => $foreignOccurrence->id]);
    }

    public function test_scoped_instructor_lists_only_members_linked_to_own_events(): void
    {
        [$instructor, $token] = $this->authenticatedUserWithRights([...self::INSTRUCTOR_RIGHTS, 'events.scope_own']);
        $kids = TrainingGroup::query()->create(['organization_id' => $instructor->organization_id, 'name' => 'Copii']);
        $adults = TrainingGroup::query()->create(['organization_id' => $instructor->organization_id, 'name' => 'Adulți']);
        [$ownEvent, $ownOccurrence] = $this->eventWithOccurrence($instructor->organization_id, $instructor->id, 'Copii');
        [$foreignEvent, $foreignOccurrence] = $this->eventWithOccurrence($instructor->organization_id, null, 'Adulți');
        $ownEvent->trainingGroups()->attach($kids->id);
        $foreignEvent->trainingGroups()->attach($adults->id);

        $participant = User::factory()->create(['organization_id' => $instructor->organization_id]);
        $groupMember = User::factory()->create(['organization_id' => $instructor->organization_id]);
        $stranger = User::factory()->create(['organization_id' => $instructor->organization_id]);
        $ownOccurrence->participants()->attach($participant->id, ['status' => 'attended', 'registered_at' => now()]);
        $foreignOccurrence->participants()->attach($stranger->id, ['status' => 'attended', 'registered_at' => now()]);
        $kids->members()->attach($groupMember->id);
        $adults->members()->attach(User::factory()->create(['organization_id' => $instructor->organization_id])->id);

        $ids = collect($this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/users?per_page=50')
            ->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$participant->id, $groupMember->id], $ids);

        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/users/{$stranger->id}")->assertNotFound();
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/users/{$participant->id}")->assertOk();

        // User-code search applies the same instructor scope (SEC-004).
        $participant->update(['user_code' => 'CODE-OWN']);
        $stranger->update(['user_code' => 'CODE-STRANGER']);
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/users/search/user-code?search=CODE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $participant->id);
    }

    public function test_instructor_without_scope_sees_everything(): void
    {
        [$instructor, $token] = $this->authenticatedUserWithRights(self::INSTRUCTOR_RIGHTS);
        $this->eventWithOccurrence($instructor->organization_id, $instructor->id, 'Copii');
        [$foreign] = $this->eventWithOccurrence($instructor->organization_id, null, 'Adulți');

        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/events')->assertOk()->assertJsonCount(2, 'data');
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/events/{$foreign->id}")->assertOk();
    }

    public function test_events_manage_overrides_scope_own(): void
    {
        [$manager, $token] = $this->authenticatedUserWithRights(['events.view', 'events.manage', 'events.scope_own']);
        $this->eventWithOccurrence($manager->organization_id, $manager->id, 'Copii');
        $this->eventWithOccurrence($manager->organization_id, null, 'Adulți');

        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/events')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_scope_does_not_leak_other_organization_events(): void
    {
        [$instructor, $token] = $this->authenticatedUserWithRights([...self::INSTRUCTOR_RIGHTS, 'events.scope_own']);
        $other = Organization::factory()->create();
        Event::query()->withoutGlobalScopes()->create($this->eventData($other->id, $instructor->id, 'Străin'));

        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/events')->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * @return array{0: Event, 1: EventOccurrence}
     */
    private function eventWithOccurrence(int $organizationId, ?int $instructorId, string $title, array $overrides = []): array
    {
        $event = Event::query()->withoutGlobalScopes()->create(array_merge($this->eventData($organizationId, $instructorId, $title), $overrides));
        $occurrence = EventOccurrence::query()->withoutGlobalScopes()->create([
            'organization_id' => $organizationId,
            'event_id' => $event->id,
            'occurrence_date' => now()->toDateString(),
            'start_datetime' => now()->subMinutes(10),
            'end_datetime' => now()->addHour(),
            'status' => 'scheduled',
        ]);

        return [$event, $occurrence];
    }

    private function eventData(int $organizationId, ?int $instructorId, string $title): array
    {
        return [
            'organization_id' => $organizationId,
            'instructor_id' => $instructorId,
            'title' => $title,
            'start_time' => '10:00',
            'end_time' => '11:00',
            'recurrence_type' => 'once',
            'start_date' => now()->toDateString(),
            'requires_active_service' => false,
            'requires_payment' => false,
            'status' => 'active',
        ];
    }

    private function authenticatedUserWithRights(array $rightNames): array
    {
        Organization::factory()->create();
        $user = User::factory()->create(['password' => 'password']);
        $group = Group::query()->create(['name' => fake()->unique()->slug(), 'label' => 'Test Group']);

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
