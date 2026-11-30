<?php

namespace Tests\Feature\Events;

use App\Events\Http\Requests\BulkAddEventParticipantsRequest;
use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Events\Models\TrainingGroup;
use App\Service\Models\Service;
use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use App\Users\Services\BearerTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PERF-001: bulk participant registration evaluates eligibility for all users in a
 * constant number of queries. What still grows with the input are the inherent per-user
 * writes: the pivot insert with its `event.attached` notification hook (EventParticipant::
 * created) and, for eligible users, the transactional service-access consumption.
 */
class EventParticipantBulkQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private string $token;

    private Service $service;

    private TrainingGroup $trainingGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $this->organization->id]);
        $group = Group::query()->create(['organization_id' => $this->organization->id, 'name' => 'admins', 'label' => 'Admins']);
        foreach (['event_participants.manage', 'checkins.override'] as $name) {
            $group->rights()->attach(Right::query()->firstOrCreate(['name' => $name], ['label' => $name])->id);
        }
        $admin->groups()->attach($group);
        $this->token = app(BearerTokenService::class)->create($admin);

        $this->service = Service::query()->create([
            'organization_id' => $this->organization->id, 'name' => 'Abonament', 'price' => 100, 'currency' => 'RON',
            'duration_days' => 30, 'expiration_rule' => 'duration', 'grace_period_days' => 0, 'is_active' => true,
        ]);
        $this->trainingGroup = TrainingGroup::query()->create(['organization_id' => $this->organization->id, 'name' => 'Copii']);
    }

    public function test_forced_bulk_add_evaluates_eligibility_in_constant_queries(): void
    {
        // Users without the required service and outside the training group: every check
        // runs, nothing is consumed.
        [$smallTotal, $smallEligibility] = $this->queriesForBulkAdd($this->members(10, withService: false), force: true);
        [$largeTotal, $largeEligibility] = $this->queriesForBulkAdd($this->members(40, withService: false), force: true);

        $this->assertSame($smallEligibility, $largeEligibility, 'Eligibility queries must not depend on the number of users.');
        // Measured before the fix: ~17 queries per user. What remains is the pivot insert and
        // its notification hook (occurrence/user/event lookup, consent checks).
        $perUser = ($largeTotal - $smallTotal) / 30;
        $this->assertLessThanOrEqual(6, $perUser, "Too many queries per user: {$perUser}.");
    }

    public function test_eligible_bulk_add_grows_only_by_per_user_writes(): void
    {
        [$smallTotal, $smallEligibility] = $this->queriesForBulkAdd($this->members(10, withService: true), force: false);
        [$largeTotal, $largeEligibility] = $this->queriesForBulkAdd($this->members(40, withService: true), force: false);

        $perUser = ($largeTotal - $smallTotal) / 30;
        // Before the fix: ~24 per user. Remaining: notification hook + access consumption.
        $this->assertLessThanOrEqual(11, $perUser, "Too many queries per user: {$perUser}.");
    }

    public function test_bulk_add_rejects_more_users_than_the_limit(): void
    {
        $occurrence = $this->occurrence();
        $ids = range(1, BulkAddEventParticipantsRequest::MAX_USERS + 1);

        $this->withToken($this->token)
            ->postJson("/api/event-occurrences/{$occurrence->id}/participants/bulk", ['user_ids' => $ids])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids');
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array{0: int, 1: int} total queries, eligibility queries (before the transaction)
     */
    private function queriesForBulkAdd(array $userIds, bool $force): array
    {
        $occurrence = $this->occurrence();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($this->token)
            ->postJson("/api/event-occurrences/{$occurrence->id}/participants/bulk", ['user_ids' => $userIds, 'force' => $force])
            ->assertCreated()
            ->assertJsonCount(count($userIds), 'data');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        // Reads of the eligibility inputs: assignments, training-group membership and the
        // event's requirements. Consumption (inside the transaction) is excluded.
        $eligibility = $queries
            ->takeUntil(fn (string $sql): bool => str_starts_with(strtolower($sql), 'insert'))
            ->filter(fn (string $sql): bool => preg_match('/service_user|training_group|event_service_requirements|"services"/', $sql) === 1)
            ->count();

        return [$queries->count(), $eligibility];
    }

    /**
     * @return array<int, int>
     */
    private function members(int $count, bool $withService): array
    {
        $ids = [];
        foreach (range(1, $count) as $ignored) {
            $user = User::factory()->create(['organization_id' => $this->organization->id]);
            if ($withService) {
                $user->trainingGroups()->attach($this->trainingGroup->id);
                DB::table('service_user')->insert([
                    'service_id' => $this->service->id, 'user_id' => $user->id, 'status' => 'active',
                    'start_date' => now()->subDay(), 'expires_at' => now()->addMonth(), 'accesses_used' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $ids[] = $user->id;
        }

        return $ids;
    }

    private function occurrence(): EventOccurrence
    {
        $event = Event::query()->create([
            'organization_id' => $this->organization->id, 'title' => 'Antrenament', 'start_time' => '10:00', 'end_time' => '11:00',
            'recurrence_type' => 'once', 'start_date' => now()->toDateString(), 'requires_active_service' => true,
            'requires_payment' => false, 'max_participants' => null, 'status' => 'active',
        ]);
        $event->syncServiceGroups([[$this->service->id]]);
        $event->trainingGroups()->attach($this->trainingGroup->id);

        return EventOccurrence::query()->create([
            'event_id' => $event->id, 'organization_id' => $this->organization->id, 'occurrence_date' => now()->toDateString(),
            'start_datetime' => now()->setTime(10, 0), 'end_datetime' => now()->setTime(11, 0), 'status' => 'scheduled',
        ]);
    }
}
