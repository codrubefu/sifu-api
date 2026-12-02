<?php

namespace Tests\Feature;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MemberActivityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-02 12:00:00');
        $this->organization = Organization::query()->create(['name' => 'Activity Org', 'slug' => 'activity-org']);
        $this->event = Event::query()->create([
            'organization_id' => $this->organization->id,
            'title' => 'Antrenament copii',
            'description' => null,
            'location' => 'Sala 1',
            'start_time' => '18:00',
            'end_time' => '19:00',
            'recurrence_type' => 'once',
            'start_date' => '2026-11-01',
            'requires_active_service' => false,
            'requires_payment' => false,
            'status' => 'active',
        ]);
    }

    public function test_events_can_be_split_into_upcoming_and_past(): void
    {
        [$member, $token] = $this->member();
        $past = $this->attendSession($member, '2026-11-20 18:00:00', 'attended');
        $older = $this->attendSession($member, '2026-11-10 18:00:00', 'no_show');
        $later = $this->attendSession($member, '2026-12-20 18:00:00', 'registered');
        $soon = $this->attendSession($member, '2026-12-05 18:00:00', 'registered');

        $this->withToken($token)->getJson('/api/me/events?period=upcoming')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $soon->id)
            ->assertJsonPath('data.1.id', $later->id);

        $this->withToken($token)->getJson('/api/me/events?period=past')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $past->id)
            ->assertJsonPath('data.0.participant_status', 'attended')
            ->assertJsonPath('data.1.id', $older->id);

        $this->withToken($token)->getJson('/api/me/events')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.id', $later->id);

        $this->withToken($token)->getJson('/api/me/events?period=everything')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
    }

    public function test_attendance_summary_counts_only_own_started_sessions(): void
    {
        [$member, $token] = $this->member();
        $other = User::factory()->create(['organization_id' => $this->organization->id]);

        $this->attendSession($member, '2026-11-28 18:00:00', 'attended');
        $this->attendSession($member, '2026-11-25 18:00:00', 'attended');
        $this->attendSession($member, '2026-10-01 18:00:00', 'attended');
        $this->attendSession($member, '2026-11-21 18:00:00', 'no_show');
        $this->attendSession($member, '2026-11-18 18:00:00', 'cancelled');
        $this->attendSession($member, '2026-11-30 18:00:00', 'registered');
        $this->attendSession($member, '2026-11-15 18:00:00', 'attended', 'cancelled');
        $next = $this->attendSession($member, '2026-12-04 18:00:00', 'registered');
        $this->attendSession($member, '2026-12-03 18:00:00', 'registered', 'cancelled');
        $this->attendSession($other, '2026-11-29 18:00:00', 'attended');

        $this->withToken($token)->getJson('/api/me/attendance-summary')
            ->assertOk()
            ->assertJsonPath('data.attended', 3)
            ->assertJsonPath('data.no_show', 1)
            ->assertJsonPath('data.cancelled', 1)
            ->assertJsonPath('data.unmarked', 1)
            ->assertJsonPath('data.attendance_rate', 75)
            ->assertJsonPath('data.attended_last_30_days', 2)
            ->assertJsonPath('data.last_attended_at', '2026-11-28 18:00:00')
            ->assertJsonPath('data.next_occurrence.id', $next->id)
            ->assertJsonPath('data.next_occurrence.event.title', 'Antrenament copii');
    }

    public function test_attendance_summary_is_empty_without_sessions_and_supports_children(): void
    {
        [$parent, $token] = $this->member();
        $child = User::factory()->create(['organization_id' => $this->organization->id, 'parent_user_id' => $parent->id]);
        $stranger = User::factory()->create(['organization_id' => $this->organization->id]);
        $this->attendSession($child, '2026-11-28 18:00:00', 'attended');

        $this->withToken($token)->getJson('/api/me/attendance-summary')
            ->assertOk()
            ->assertJsonPath('data.attended', 0)
            ->assertJsonPath('data.attendance_rate', null)
            ->assertJsonPath('data.next_occurrence', null);

        $this->withToken($token)->getJson("/api/me/attendance-summary?child_id={$child->id}")
            ->assertOk()
            ->assertJsonPath('data.attended', 1)
            ->assertJsonPath('data.attendance_rate', 100);

        $this->withToken($token)->getJson("/api/me/attendance-summary?child_id={$stranger->id}")
            ->assertNotFound();
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function member(): array
    {
        $member = User::factory()->create([
            'organization_id' => $this->organization->id,
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
        ]);

        $token = $this->postJson('/api/login', [
            'email' => $member->email,
            'organization_id' => $this->organization->id,
            'password' => 'password',
        ])->json('token');

        return [$member, $token];
    }

    private function attendSession(User $user, string $start, string $participantStatus, string $occurrenceStatus = 'scheduled'): EventOccurrence
    {
        $startAt = Carbon::parse($start);
        $occurrence = EventOccurrence::query()->create([
            'organization_id' => $this->organization->id,
            'event_id' => $this->event->id,
            'occurrence_date' => $startAt->toDateString(),
            'start_datetime' => $startAt->toDateTimeString(),
            'end_datetime' => $startAt->copy()->addHour()->toDateTimeString(),
            'status' => $occurrenceStatus,
        ]);
        $occurrence->participants()->attach($user->id, ['status' => $participantStatus, 'registered_at' => '2026-10-01 09:00:00']);

        return $occurrence;
    }
}
