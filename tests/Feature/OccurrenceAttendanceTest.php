<?php

namespace Tests\Feature;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Service\Models\Service;
use App\Users\Models\AuditLog;
use App\Users\Models\Grade;
use App\Events\Models\TrainingGroup;
use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OccurrenceAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_roster_merges_participants_recent_attendees_and_group_members_with_verdicts(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage']);
        $service = Service::query()->create($this->serviceData($admin->organization_id, ['max_accesses' => 5]));
        $kidsGroup = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Copii']);
        $adultsGroup = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Adulti']);
        $otherGroup = TrainingGroup::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Avansati']);
        $event = $this->event(['requires_active_service' => true], [[$service->id]]);
        $event->trainingGroups()->attach([$kidsGroup->id, $adultsGroup->id]);

        $registered = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'A']);
        $regular = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'B']);
        $groupMember = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'C']);
        $adultMember = User::factory()->create(['organization_id' => $admin->organization_id, 'last_name' => 'D']);
        $stranger = User::factory()->create(['organization_id' => $admin->organization_id]);
        $this->activeService($regular, $service);
        $kidsGroup->members()->attach($groupMember->id);
        $adultsGroup->members()->attach([$adultMember->id, $groupMember->id]);
        $otherGroup->members()->attach($stranger->id);

        $past = EventOccurrence::query()->create([
            'organization_id' => $event->organization_id, 'event_id' => $event->id, 'occurrence_date' => now()->subWeek()->toDateString(),
            'start_datetime' => now()->subWeek(), 'end_datetime' => now()->subWeek()->addHour(), 'status' => 'completed',
        ]);
        $past->participants()->attach($regular->id, ['status' => 'attended', 'registered_at' => now()->subWeek()]);

        $occurrence = $this->occurrence($event);
        $occurrence->participants()->attach($registered->id, ['status' => 'registered', 'registered_at' => now()]);

        $grade = Grade::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Centura galbenă']);
        $regular->userGrades()->create(['organization_id' => $admin->organization_id, 'grade_id' => $grade->id, 'obtained_at' => now()->subYear()->toDateString()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$occurrence->id}/roster")
            ->assertOk();

        $rows = collect($response->json('data'))->keyBy('user.id');
        $this->assertSame([$registered->id, $regular->id, $groupMember->id, $adultMember->id], $rows->keys()->all());
        $this->assertFalse($rows->has($stranger->id));

        $this->assertSame('registered', $rows[$registered->id]['participant_status']);
        $this->assertSame('allowed', $rows[$registered->id]['verdict']);
        $this->assertSame('allowed', $rows[$regular->id]['verdict']);
        $this->assertSame('Centura galbenă', $rows[$regular->id]['user']['current_grade']['name']);
        $this->assertSame('refused', $rows[$groupMember->id]['verdict']);
        $this->assertSame('missing_required_service', $rows[$groupMember->id]['reason']);
        $this->assertSame([0], $rows[$groupMember->id]['missing_service_groups']);
    }

    public function test_roster_runs_a_bounded_number_of_queries(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage']);
        $service = Service::query()->create($this->serviceData($admin->organization_id));
        $occurrence = $this->occurrence($this->event(['requires_active_service' => true], [[$service->id]]));

        $count = function () use ($admin, $token, $occurrence, $service): int {
            $member = User::factory()->create(['organization_id' => $admin->organization_id]);
            $this->activeService($member, $service);
            $occurrence->participants()->attach($member->id, ['status' => 'registered', 'registered_at' => now()]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/event-occurrences/{$occurrence->id}/roster")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $count();
        $withTwo = $count();
        for ($i = 0; $i < 4; $i++) {
            $withMany = $count();
        }

        $this->assertSame($withTwo, $withMany);
    }

    public function test_attendance_consumes_access_only_for_new_participants_and_is_idempotent(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage']);
        $service = Service::query()->create($this->serviceData($admin->organization_id, ['max_accesses' => 5]));
        $occurrence = $this->occurrence($this->event(['requires_active_service' => true], [[$service->id]]));

        $registered = User::factory()->create(['organization_id' => $admin->organization_id]);
        $walkIn = User::factory()->create(['organization_id' => $admin->organization_id]);
        $absent = User::factory()->create(['organization_id' => $admin->organization_id]);
        foreach ([$registered, $walkIn, $absent] as $member) {
            $this->activeService($member, $service);
        }
        $occurrence->participants()->attach($registered->id, ['status' => 'registered', 'registered_at' => now()]);
        $occurrence->participants()->attach($absent->id, ['status' => 'registered', 'registered_at' => now()]);

        $payload = ['attended' => [$registered->id, $walkIn->id], 'absent' => [$absent->id]];

        $results = collect($this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", $payload)
            ->assertOk()
            ->json('data'))->keyBy('user_id');

        $this->assertSame('attended', $results[$registered->id]['result']);
        $this->assertSame('attended', $results[$walkIn->id]['result']);
        $this->assertSame('no_show', $results[$absent->id]['result']);
        $this->assertDatabaseHas('event_occurrence_user', ['event_occurrence_id' => $occurrence->id, 'user_id' => $registered->id, 'status' => 'attended']);
        $this->assertDatabaseHas('event_occurrence_user', ['event_occurrence_id' => $occurrence->id, 'user_id' => $walkIn->id, 'status' => 'attended']);
        $this->assertDatabaseHas('event_occurrence_user', ['event_occurrence_id' => $occurrence->id, 'user_id' => $absent->id, 'status' => 'no_show']);
        $this->assertDatabaseHas('service_user', ['user_id' => $registered->id, 'accesses_used' => 0]);
        $this->assertDatabaseHas('service_user', ['user_id' => $walkIn->id, 'accesses_used' => 1]);
        $this->assertDatabaseHas('service_user', ['user_id' => $absent->id, 'accesses_used' => 0]);
        $this->assertDatabaseHas('audit_logs', ['event_type' => AuditLog::CHECKIN_NO_SHOW, 'subject_user_id' => $absent->id]);

        $again = collect($this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", $payload)
            ->assertOk()
            ->json('data'))->keyBy('user_id');

        $this->assertSame('already_present', $again[$walkIn->id]['result']);
        $this->assertSame('no_show', $again[$absent->id]['result']);
        $this->assertDatabaseHas('service_user', ['user_id' => $walkIn->id, 'accesses_used' => 1]);
        $this->assertSame(1, DB::table('event_occurrence_user')->where('user_id', $walkIn->id)->count());
    }

    public function test_refused_member_does_not_block_others_and_override_requires_right(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage']);
        $service = Service::query()->create($this->serviceData($admin->organization_id));
        $occurrence = $this->occurrence($this->event(['requires_active_service' => true], [[$service->id]]));
        $ok = User::factory()->create(['organization_id' => $admin->organization_id]);
        $this->activeService($ok, $service);
        $unpaid = User::factory()->create(['organization_id' => $admin->organization_id]);

        $results = collect($this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$unpaid->id, $ok->id]])
            ->assertOk()
            ->json('data'))->keyBy('user_id');

        $this->assertSame('refused', $results[$unpaid->id]['result']);
        $this->assertSame('missing_required_service', $results[$unpaid->id]['reason']);
        $this->assertSame([0], $results[$unpaid->id]['missing_service_groups']);
        $this->assertSame('attended', $results[$ok->id]['result']);
        $this->assertDatabaseMissing('event_occurrence_user', ['user_id' => $unpaid->id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$unpaid->id], 'allow_override' => [$unpaid->id]])
            ->assertForbidden();
    }

    public function test_override_with_right_marks_refused_member_attended(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage', 'checkins.override']);
        $service = Service::query()->create($this->serviceData($admin->organization_id));
        $occurrence = $this->occurrence($this->event(['requires_active_service' => true], [[$service->id]]));
        $unpaid = User::factory()->create(['organization_id' => $admin->organization_id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$unpaid->id], 'allow_override' => [$unpaid->id]])
            ->assertOk()
            ->assertJsonPath('data.0.result', 'attended')
            ->assertJsonPath('data.0.reason', 'override_allowed');

        $this->assertDatabaseHas('event_occurrence_user', ['user_id' => $unpaid->id, 'status' => 'attended', 'access_override' => true]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$occurrence->id}/roster")
            ->assertOk()
            ->assertJsonPath('data.0.user.id', $unpaid->id)
            ->assertJsonPath('data.0.access_override', true);
    }

    public function test_override_reactivating_cancelled_participant_marks_it_forced(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage', 'checkins.override']);
        $service = Service::query()->create($this->serviceData($admin->organization_id));
        $occurrence = $this->occurrence($this->event(['requires_active_service' => true], [[$service->id]]));
        $unpaid = User::factory()->create(['organization_id' => $admin->organization_id]);
        $occurrence->participants()->attach($unpaid->id, ['status' => 'cancelled', 'registered_at' => now()]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$occurrence->id}/roster")
            ->assertOk()
            ->assertJsonPath('data.0.access_override', false);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$unpaid->id], 'allow_override' => [$unpaid->id]])
            ->assertOk()
            ->assertJsonPath('data.0.result', 'attended')
            ->assertJsonPath('data.0.reason', 'override_allowed');

        $this->assertDatabaseHas('event_occurrence_user', ['user_id' => $unpaid->id, 'status' => 'attended', 'access_override' => true]);
    }

    public function test_attendance_validates_payload_and_rejects_cancelled_occurrence(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage']);
        $member = User::factory()->create(['organization_id' => $admin->organization_id]);
        $occurrence = $this->occurrence($this->event());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$member->id], 'absent' => [$member->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('absent');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$member->id], 'allow_override' => [999]])
            ->assertForbidden();

        $occurrence->update(['status' => 'cancelled']);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$member->id]])
            ->assertBadRequest();
    }

    public function test_attendance_is_isolated_per_organization(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['checkins.manage']);
        $occurrence = $this->occurrence($this->event());
        $foreignOrganization = Organization::factory()->create();
        $foreign = User::factory()->create(['organization_id' => $foreignOrganization->id]);
        $foreignEvent = Event::query()->withoutGlobalScopes()->create([
            'organization_id' => $foreignOrganization->id, 'title' => 'Străin', 'start_time' => '10:00', 'end_time' => '11:00',
            'recurrence_type' => 'once', 'start_date' => now()->toDateString(), 'status' => 'active',
        ]);
        $foreignOccurrence = EventOccurrence::query()->withoutGlobalScopes()->create([
            'organization_id' => $foreignOrganization->id, 'event_id' => $foreignEvent->id, 'occurrence_date' => now()->toDateString(),
            'start_datetime' => now(), 'end_datetime' => now()->addHour(), 'status' => 'scheduled',
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$foreignOccurrence->id}/roster")
            ->assertNotFound();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/event-occurrences/{$occurrence->id}/attendance", ['attended' => [$foreign->id]])
            ->assertOk()
            ->assertJsonPath('data.0.result', 'refused')
            ->assertJsonPath('data.0.reason', 'member_not_found');

        $this->assertDatabaseMissing('event_occurrence_user', ['user_id' => $foreign->id]);
    }

    public function test_roster_requires_check_in_right(): void
    {
        [, $token] = $this->authenticatedUserWithRights(['events.view']);
        $occurrence = $this->occurrence($this->event());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/event-occurrences/{$occurrence->id}/roster")
            ->assertForbidden();
    }

    private function activeService(User $member, Service $service): void
    {
        $member->services()->attach($service->id, [
            'status' => 'active',
            'start_date' => now()->subDay(),
            'accesses_used' => 0,
            'activated_at' => now()->subDay(),
        ]);
    }

    private function event(array $overrides = [], array $serviceGroups = []): Event
    {
        $event = Event::query()->create(array_merge([
            'organization_id' => User::query()->latest('id')->value('organization_id'),
            'title' => 'Clasa test',
            'location' => 'Sala 1',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'recurrence_type' => 'once',
            'start_date' => now()->toDateString(),
            'requires_active_service' => false,
            'requires_payment' => false,
            'max_participants' => null,
            'status' => 'active',
        ], $overrides));
        $event->syncServiceGroups($serviceGroups);

        return $event;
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

    private function serviceData(int $organizationId, array $overrides = []): array
    {
        return array_merge([
            'organization_id' => $organizationId,
            'name' => 'Abonament activ',
            'description' => 'Test',
            'type' => 'membership',
            'price' => 0,
            'currency' => 'RON',
            'duration_days' => 30,
            'expiration_rule' => 'duration',
            'fixed_expires_at' => null,
            'grace_period_days' => 0,
            'max_accesses' => null,
            'max_users' => null,
            'is_active' => true,
        ], $overrides);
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
