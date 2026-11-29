<?php

namespace Tests\Feature\Events;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventInstructorFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_events_can_be_filtered_by_instructor_id_and_mine(): void
    {
        [$actor, $token] = $this->authenticatedUserWithRights(['events.view', 'checkins.manage']);
        $otherInstructor = User::factory()->create(['organization_id' => $actor->organization_id]);

        $mine = $this->event($actor->organization_id, $actor->id, 'Clasa mea');
        $theirs = $this->event($actor->organization_id, $otherInstructor->id, 'Clasa lui');
        $this->event($actor->organization_id, null, 'Fara instructor');

        $this->withToken($token)->getJson('/api/events')
            ->assertOk()->assertJsonCount(3, 'data');

        $this->withToken($token)->getJson("/api/events?instructor_id={$otherInstructor->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $theirs->id)
            ->assertJsonPath('data.0.instructor.id', $otherInstructor->id);

        // mine wins over instructor_id
        $this->withToken($token)->getJson("/api/events?mine=1&instructor_id={$otherInstructor->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id);
    }

    public function test_occurrences_and_current_check_in_occurrences_respect_instructor_filter(): void
    {
        [$actor, $token] = $this->authenticatedUserWithRights(['events.view', 'checkins.manage']);
        $otherInstructor = User::factory()->create(['organization_id' => $actor->organization_id]);

        $mineOccurrence = $this->occurrence($this->event($actor->organization_id, $actor->id, 'Clasa mea'));
        $theirOccurrence = $this->occurrence($this->event($actor->organization_id, $otherInstructor->id, 'Clasa lui'));

        $this->withToken($token)->getJson('/api/event-occurrences?mine=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mineOccurrence->id)
            ->assertJsonPath('data.0.event.instructor_id', $actor->id)
            ->assertJsonPath('data.0.event.instructor.id', $actor->id);

        $this->withToken($token)->getJson("/api/event-occurrences?instructor_id={$otherInstructor->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $theirOccurrence->id);

        // Without mine the front desk still sees everything happening today.
        $this->withToken($token)->getJson('/api/check-ins/occurrences/current')
            ->assertOk()->assertJsonCount(2, 'data');

        $this->withToken($token)->getJson('/api/check-ins/occurrences/current?mine=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mineOccurrence->id);
    }

    public function test_instructor_filter_is_organization_scoped(): void
    {
        [$actor, $token] = $this->authenticatedUserWithRights(['events.view']);
        $foreignOrganization = Organization::factory()->create();
        $foreignInstructor = User::factory()->create(['organization_id' => $foreignOrganization->id]);
        $this->occurrence($this->event($foreignOrganization->id, $foreignInstructor->id, 'Clasa straina'));

        $this->withToken($token)->getJson("/api/events?instructor_id={$foreignInstructor->id}")
            ->assertOk()->assertJsonCount(0, 'data');

        $this->withToken($token)->getJson("/api/event-occurrences?instructor_id={$foreignInstructor->id}")
            ->assertOk()->assertJsonCount(0, 'data');
    }

    private function event(int $organizationId, ?int $instructorId, string $title): Event
    {
        return Event::query()->create([
            'organization_id' => $organizationId,
            'instructor_id' => $instructorId,
            'title' => $title,
            'location' => 'Sala 1',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'recurrence_type' => 'once',
            'start_date' => now()->toDateString(),
            'requires_active_service' => false,
            'requires_payment' => false,
            'status' => 'active',
        ]);
    }

    private function occurrence(Event $event): EventOccurrence
    {
        return EventOccurrence::query()->create([
            'organization_id' => $event->organization_id,
            'event_id' => $event->id,
            'occurrence_date' => now()->toDateString(),
            'start_datetime' => now()->subMinutes(30),
            'end_datetime' => now()->addMinutes(30),
            'status' => 'scheduled',
        ]);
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
