<?php

namespace Tests\Feature;

use App\Users\Models\Group;
use App\Users\Models\Right;
use App\Users\Models\User;
use App\Users\Services\BearerTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * SEC-003 / SEC-008 / PERF-009: limiter buckets per route family; the per-account
 * cap counts only failed logins and uses normalized keys.
 */
class AuthRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_reset_requests_do_not_lock_the_account_out_of_login(): void
    {
        Mail::fake();
        config(['security.rate_limits.login_per_account_per_hour' => 3]);
        $user = User::factory()->create(['password' => 'password']);

        foreach (range(1, 6) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"])
                ->postJson('/api/password/forgot', ['email' => $user->email, 'organization_id' => $user->organization_id]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.2.1'])
            ->postJson('/api/login', ['email' => $user->email, 'organization_id' => $user->organization_id, 'password' => 'password'])
            ->assertOk();
    }

    public function test_successful_logins_do_not_count_toward_the_account_cap_and_reset_it(): void
    {
        config(['security.rate_limits.login_per_account_per_hour' => 2]);
        $user = User::factory()->create(['password' => 'password']);
        $valid = ['email' => $user->email, 'organization_id' => $user->organization_id, 'password' => 'password'];
        $wrong = ['password' => 'wrong'] + $valid;

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.3.1'])->postJson('/api/login', $wrong)->assertUnauthorized();
        foreach (['10.0.3.2', '10.0.3.3', '10.0.3.4'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/login', $valid)->assertOk();
        }

        // The success above cleared the failure counter: two new failures are allowed again.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.3.5'])->postJson('/api/login', $wrong)->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.3.6'])->postJson('/api/login', $wrong)->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.3.7'])->postJson('/api/login', $valid)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_organization_id_spellings_share_one_account_bucket(): void
    {
        config(['security.rate_limits.login_per_account_per_hour' => 2]);
        $user = User::factory()->create(['password' => 'password']);
        $id = (string) $user->organization_id;

        foreach ([$id, '+'.$id] as $i => $spelling) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.4.{$i}"])
                ->postJson('/api/login', ['email' => strtoupper($user->email), 'organization_id' => $spelling, 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.4.9'])
            ->postJson('/api/login', ['email' => $user->email, 'organization_id' => $id, 'password' => 'wrong'])
            ->assertTooManyRequests();
    }

    public function test_report_reads_do_not_consume_the_export_budget(): void
    {
        config(['security.rate_limits.expensive_per_minute' => 2, 'security.rate_limits.reports_per_minute' => 50]);
        $token = $this->tokenWithRights(['reports.view', 'reports.export']);

        foreach (range(1, 5) as $ignored) {
            $this->withToken($token)->getJson('/api/reports/financial')->assertOk();
        }

        $this->withToken($token)->getJson('/api/reports/service-expirations/export')->assertStatus(200);
    }

    public function test_public_organization_lookup_has_its_own_ip_bucket(): void
    {
        config(['security.rate_limits.expensive_per_minute' => 1, 'security.rate_limits.public_lookup_per_minute' => 3]);

        foreach (range(1, 3) as $ignored) {
            $this->getJson('/api/organizations/slug/unknown')->assertNotFound();
        }

        $this->getJson('/api/organizations/slug/unknown')->assertTooManyRequests();
    }

    /**
     * @param  list<string>  $rightNames
     */
    private function tokenWithRights(array $rightNames): string
    {
        $user = User::factory()->create();
        $group = Group::query()->create(['organization_id' => $user->organization_id, 'name' => 'reporters', 'label' => 'Reporters']);
        foreach ($rightNames as $name) {
            $group->rights()->attach(Right::query()->firstOrCreate(['name' => $name], ['label' => $name])->id);
        }
        $user->groups()->attach($group);

        return app(BearerTokenService::class)->create($user);
    }
}
