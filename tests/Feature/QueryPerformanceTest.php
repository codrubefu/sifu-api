<?php

namespace Tests\Feature;

use App\Users\Models\Group;
use App\Users\Models\Location;
use App\Users\Models\Right;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pins the behavior of the query optimizations described in
 * docs/database-performance-audit.md (same results, fewer queries).
 */
class QueryPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_scope_keeps_its_visibility_rules_without_a_separate_lookup_query(): void
    {
        [$admin, $token] = $this->loginWithRights(['users.view']);
        $hq = Location::query()->create(['name' => 'HQ']);
        $remote = Location::query()->create(['name' => 'Remote']);
        $shared = $this->member('shared', [$hq]);
        $unassigned = $this->member('unassigned', []);
        $other = $this->member('other', [$remote]);

        // Without locations the admin sees everyone.
        $this->assertSame(['other', 'shared', 'unassigned'], $this->listedMembers($token));

        // With a location: shared-location members and members without locations only.
        $admin->locations()->attach($hq);
        $this->assertSame(['shared', 'unassigned'], $this->listedMembers($token));

        // The scope is evaluated inside the users query: no standalone lookup of
        // the authenticated user's locations.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson('/api/users')->assertOk();
        $lookups = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql): bool => Str::startsWith(Str::lower($sql), 'select "location_id" from "location_user"'));
        DB::disableQueryLog();
        $this->assertCount(0, $lookups);

        $this->assertNotNull($shared->id);
        $this->assertNotNull($unassigned->id);
        $this->assertNotNull($other->id);
    }

    public function test_user_list_reuses_the_scope_total_only_when_unfiltered(): void
    {
        [$admin, $token] = $this->loginWithRights(['users.view']);
        $this->member('active-a', [], ['active' => true]);
        $this->member('active-b', [], ['active' => true]);
        $this->member('inactive', [], ['active' => false]);
        $scopeTotal = User::query()->where('organization_id', $admin->organization_id)->count();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson('/api/users?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', $scopeTotal)
            ->assertJsonPath('meta.scope_total', $scopeTotal)
            ->assertJsonCount(2, 'data');
        $counts = collect(DB::getQueryLog())->pluck('query')
            // Laravel >= 13.4x quotes the alias ("aggregate"); accept both spellings.
            ->filter(fn (string $sql): bool => preg_match('/count\(\*\) as "?aggregate"? from "users"/', Str::lower($sql)) === 1);
        DB::disableQueryLog();
        $this->assertCount(1, $counts);

        // Search and filters keep their own (filtered) total.
        $this->withToken($token)->getJson('/api/users?active=0')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.scope_total', $scopeTotal);
        $this->withToken($token)->getJson('/api/users?search=perf-active')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.scope_total', $scopeTotal);
    }

    /**
     * @param  array<int, Location>  $locations
     * @param  array<string, mixed>  $attributes
     */
    private function member(string $name, array $locations, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'organization_id' => User::query()->withoutGlobalScopes()->where('email', 'perf-admin@example.com')->value('organization_id'),
            'first_name' => $name,
            'last_name' => 'Member',
            'email' => "perf-{$name}@example.com",
        ], $attributes));

        foreach ($locations as $location) {
            $user->locations()->attach($location);
        }

        return $user;
    }

    /**
     * @return array<int, string>
     */
    private function listedMembers(string $token): array
    {
        return collect($this->withToken($token)->getJson('/api/users?search=perf-&per_page=100')->assertOk()->json('data'))
            ->pluck('email')
            ->reject(fn (string $email): bool => $email === 'perf-admin@example.com')
            ->map(fn (string $email): string => Str::between($email, 'perf-', '@'))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $rightNames
     * @return array{0: User, 1: string}
     */
    private function loginWithRights(array $rightNames): array
    {
        $user = User::factory()->create(['email' => 'perf-admin@example.com', 'password' => 'password']);
        $group = Group::query()->create(['name' => 'perf-admins', 'label' => 'Admins']);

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
