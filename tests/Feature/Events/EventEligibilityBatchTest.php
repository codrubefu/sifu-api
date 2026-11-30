<?php

namespace Tests\Feature\Events;

use App\Events\Models\Event;
use App\Events\Models\TrainingGroup;
use App\Events\Services\EventEligibilityService;
use App\Service\Models\Service;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PERF-001: the batch evaluation used by bulk registration must agree with the per-user
 * checks (which refresh lifecycle statuses first) for every assignment state.
 */
class EventEligibilityBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_evaluation_matches_per_user_checks(): void
    {
        $organization = Organization::factory()->create();
        $service = fn (array $attributes = []) => Service::query()->create($attributes + [
            'organization_id' => $organization->id, 'name' => 'S'.fake()->unique()->numberBetween(1, 99999), 'price' => 10,
            'currency' => 'RON', 'duration_days' => 30, 'expiration_rule' => 'duration', 'grace_period_days' => 0, 'is_active' => true,
        ]);
        $karate = $service();
        $judo = $service(['grace_period_days' => 5]);
        $limited = $service(['max_accesses' => 2]);
        $inactive = $service(['is_active' => false]);
        $deleted = $service();
        $deleted->delete();

        $group = TrainingGroup::query()->create(['organization_id' => $organization->id, 'name' => 'Copii']);
        $event = Event::query()->create([
            'organization_id' => $organization->id, 'title' => 'Antrenament', 'start_time' => '10:00', 'end_time' => '11:00',
            'recurrence_type' => 'once', 'start_date' => now()->toDateString(), 'requires_active_service' => true, 'status' => 'active',
        ]);
        $event->syncServiceGroups([[$karate->id, $judo->id], [$limited->id]]);
        $event->trainingGroups()->attach($group->id);

        $now = now();
        $cases = [
            'eligible' => [[$karate, 'active', []], [$limited, 'active', ['accesses_used' => 1]]],
            'judo in grace' => [[$judo, 'active', ['expires_at' => $now->copy()->subDays(3)]], [$limited, 'active', []]],
            'judo past grace' => [[$judo, 'active', ['expires_at' => $now->copy()->subDays(6)]], [$limited, 'active', []]],
            'limited consumed' => [[$karate, 'active', []], [$limited, 'active', ['accesses_used' => 2]]],
            'reserved, starts later' => [[$karate, 'reserved', ['start_date' => $now->copy()->addDays(2)]], [$limited, 'active', []]],
            'reserved, started' => [[$karate, 'reserved', ['start_date' => $now->copy()->subDay()]], [$limited, 'active', []]],
            'suspended, resume due' => [[$karate, 'suspended', ['resume_at' => $now->copy()->subHour()]], [$limited, 'active', []]],
            'suspended, resume later' => [[$karate, 'suspended', ['resume_at' => $now->copy()->addDay()]], [$limited, 'active', []]],
            'inactive service' => [[$inactive, 'active', []], [$limited, 'active', []]],
            'deleted service' => [[$deleted, 'active', []], [$limited, 'active', []]],
            'expired status' => [[$karate, 'expired', []], [$limited, 'active', []]],
            'nothing' => [],
        ];

        $users = [];
        foreach ($cases as $label => $assignments) {
            $user = User::factory()->create(['organization_id' => $organization->id, 'first_name' => $label]);
            if (in_array($label, ['eligible', 'limited consumed', 'nothing'], true)) {
                $user->trainingGroups()->attach($group->id);
            }
            foreach ($assignments as [$assigned, $status, $overrides]) {
                DB::table('service_user')->insert($overrides + [
                    'service_id' => $assigned->id, 'user_id' => $user->id, 'status' => $status, 'accesses_used' => 0,
                    'start_date' => $now->copy()->subDays(10), 'expires_at' => $now->copy()->addDays(20),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $users[$label] = $user;
        }

        $eligibility = app(EventEligibilityService::class);
        // Batch first: the per-user checks below refresh (write) lifecycle statuses.
        $batch = $eligibility->evaluateUsersForEvent(array_map(fn (User $user): int => $user->id, $users), $event->fresh());

        foreach ($users as $label => $user) {
            $fresh = $event->fresh();
            $this->assertSame([
                'eligible' => $eligibility->canUserJoinEvent($user, $fresh),
                'missing_service_groups' => $eligibility->missingServiceGroups($user, $fresh),
                'in_training_groups' => $eligibility->isInEventTrainingGroups($user, $fresh),
            ], $batch[$user->id], "Mismatch for case '{$label}'.");
        }
    }

    public function test_event_without_service_requirement_or_training_groups_accepts_everyone(): void
    {
        $organization = Organization::factory()->create();
        $event = Event::query()->create([
            'organization_id' => $organization->id, 'title' => 'Open', 'start_time' => '10:00', 'end_time' => '11:00',
            'recurrence_type' => 'once', 'start_date' => now()->toDateString(), 'requires_active_service' => false, 'status' => 'active',
        ]);
        $user = User::factory()->create(['organization_id' => $organization->id]);

        $this->assertSame(
            [$user->id => ['eligible' => true, 'missing_service_groups' => [], 'in_training_groups' => true]],
            app(EventEligibilityService::class)->evaluateUsersForEvent([$user->id], $event),
        );
    }
}
