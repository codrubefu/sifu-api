<?php

namespace Tests\Feature;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Users\Models\Grade;
use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GradeExamTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_grades_get_next_position_and_expose_eligibility_fields(): void
    {
        [, $token] = $this->authenticatedUserWithRights(['grades.view', 'grades.manage']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/grades', ['name' => 'Galben'])->assertCreated()->assertJsonPath('data.position', 1);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/grades', ['name' => 'Albastru', 'min_months_in_previous_grade' => 6, 'min_attendances_since_previous_grade' => 40])
            ->assertCreated()
            ->assertJsonPath('data.position', 2)
            ->assertJsonPath('data.min_months_in_previous_grade', 6)
            ->assertJsonPath('data.min_attendances_since_previous_grade', 40);
    }

    public function test_candidates_hold_the_previous_grade_and_report_eligibility(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(12, 0));
        [$admin, $token] = $this->authenticatedUserWithRights(['grades.view']);
        $yellow = Grade::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Galben', 'position' => 1]);
        $blue = Grade::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Albastru', 'position' => 2, 'min_months_in_previous_grade' => 6, 'min_attendances_since_previous_grade' => 2]);

        $ready = $this->member($admin, 'Ana');
        $tooSoon = $this->member($admin, 'Bogdan');
        $alreadyBlue = $this->member($admin, 'Cristi');
        $this->member($admin, 'Dana');
        $ready->userGrades()->create(['organization_id' => $admin->organization_id, 'grade_id' => $yellow->id, 'obtained_at' => '2026-01-10']);
        $tooSoon->userGrades()->create(['organization_id' => $admin->organization_id, 'grade_id' => $yellow->id, 'obtained_at' => '2026-10-01']);
        $alreadyBlue->userGrades()->create(['organization_id' => $admin->organization_id, 'grade_id' => $yellow->id, 'obtained_at' => '2025-01-10']);
        $alreadyBlue->userGrades()->create(['organization_id' => $admin->organization_id, 'grade_id' => $blue->id, 'obtained_at' => '2026-02-10']);

        $occurrences = collect(['2025-12-01', '2026-03-01', '2026-04-01'])->map(fn (string $date) => $this->occurrence($admin->organization_id, $date));
        foreach ($occurrences as $occurrence) {
            $occurrence->participants()->attach($ready->id, ['status' => 'attended', 'registered_at' => now()]);
        }
        $occurrences[2]->participants()->attach($tooSoon->id, ['status' => 'attended', 'registered_at' => now()]);

        $rows = collect($this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/grades/{$blue->id}/candidates")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->json('data'))->keyBy('id');

        $this->assertTrue($rows[$ready->id]['eligible']);
        $this->assertSame(2, $rows[$ready->id]['attendances_since']);
        $this->assertSame('2026-01-10', $rows[$ready->id]['current_grade_obtained_at']);
        $this->assertSame('Galben', $rows[$ready->id]['current_grade']['name']);
        $this->assertFalse($rows[$tooSoon->id]['eligible']);
        $this->assertSame(['months', 'attendances'], $rows[$tooSoon->id]['missing']);
        $this->assertSame(['months' => 5, 'attendances' => 2], $rows[$tooSoon->id]['missing_amounts']);

        $first = collect($this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/grades/{$yellow->id}/candidates")->assertOk()->json('data'))->pluck('first_name')->all();
        $this->assertSame(['Dana'], $first);
    }

    public function test_assign_is_atomic_and_reports_invalid_ids(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['grades.manage']);
        $grade = Grade::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Galben', 'position' => 1]);
        $a = $this->member($admin, 'Ana');
        $b = $this->member($admin, 'Bogdan');
        $foreign = User::factory()->create(['organization_id' => Organization::factory()->create()->id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/grades/{$grade->id}/assign", ['user_ids' => [$a->id, $foreign->id, $b->id], 'obtained_at' => now()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids.1');
        $this->assertDatabaseCount('user_grades', 0);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/grades/{$grade->id}/assign", ['user_ids' => [$a->id], 'obtained_at' => now()->addDay()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('obtained_at');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/grades/{$grade->id}/assign", ['user_ids' => [$a->id, $b->id], 'obtained_at' => now()->toDateString(), 'description' => 'Examen iarnă'])
            ->assertCreated()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.grade.name', 'Galben');

        $this->assertDatabaseHas('user_grades', ['user_id' => $a->id, 'grade_id' => $grade->id, 'created_by' => $admin->id, 'description' => 'Examen iarnă']);
        $this->assertDatabaseHas('user_grades', ['user_id' => $b->id, 'grade_id' => $grade->id]);
    }

    public function test_assign_requires_manage_right(): void
    {
        [$admin, $token] = $this->authenticatedUserWithRights(['grades.view']);
        $grade = Grade::query()->create(['organization_id' => $admin->organization_id, 'name' => 'Galben']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/grades/{$grade->id}/assign", ['user_ids' => [$admin->id], 'obtained_at' => now()->toDateString()])
            ->assertForbidden();
    }

    private function member(User $admin, string $firstName): User
    {
        return User::factory()->create(['organization_id' => $admin->organization_id, 'first_name' => $firstName, 'last_name' => 'Test', 'active' => true]);
    }

    private function occurrence(int $organizationId, string $date): EventOccurrence
    {
        $event = Event::query()->withoutGlobalScopes()->create([
            'organization_id' => $organizationId, 'title' => 'Antrenament', 'start_time' => '18:00', 'end_time' => '19:00',
            'recurrence_type' => 'once', 'start_date' => $date, 'status' => 'active',
        ]);

        return EventOccurrence::query()->withoutGlobalScopes()->create([
            'organization_id' => $organizationId, 'event_id' => $event->id, 'occurrence_date' => $date,
            'start_datetime' => "{$date} 18:00:00", 'end_datetime' => "{$date} 19:00:00", 'status' => 'completed',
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
