<?php

namespace Tests\Feature;

use App\Users\Mail\EmailChangedMail;
use App\Users\Models\GdprRequest;
use App\Users\Models\Group;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use App\Users\Support\SmtpHostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        SmtpHostGuard::resolveUsing(null);

        parent::tearDown();
    }

    public function test_member_cannot_rectify_own_profile_data(): void
    {
        Mail::fake();
        [$user, $token] = $this->actorWithRights([]);
        $original = $user->only(['first_name', 'last_name', 'email', 'phone']);

        $this->withToken($token)
            ->patchJson('/api/me/privacy/rectification', ['first_name' => 'Ion', 'email' => 'attacker@example.com', 'current_password' => 'password'])
            ->assertNotFound();

        $this->withToken($token)
            ->patchJson("/api/users/{$user->id}/privacy/rectification", ['first_name' => 'Ion'])
            ->assertForbidden();

        $this->assertSame($original, $user->fresh()->only(['first_name', 'last_name', 'email', 'phone']));
        $this->assertDatabaseMissing('gdpr_requests', ['user_id' => $user->id, 'type' => 'rectification']);
        Mail::assertNothingQueued();
    }

    public function test_member_keeps_read_only_self_service_and_password_change(): void
    {
        [$user, $token] = $this->actorWithRights([]);

        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->withToken($token)->getJson('/api/me/privacy/data')->assertOk()
            ->assertJsonPath('data.profile.email', $user->email);

        $this->withToken($token)
            ->patchJson('/api/me/password', [
                'current_password' => 'password',
                'password' => 'N3w-Secure-Passw0rd!',
                'password_confirmation' => 'N3w-Secure-Passw0rd!',
            ])
            ->assertSuccessful();
    }

    public function test_admin_rectification_of_member_email_notifies_previous_address(): void
    {
        Mail::fake();
        [$operator, $token] = $this->actorWithRights(['gdpr.process']);
        $member = User::factory()->create(['organization_id' => $operator->organization_id, 'email' => fake()->unique()->safeEmail()]);
        $previous = $member->email;

        $this->withToken($token)
            ->patchJson("/api/users/{$member->id}/privacy/rectification", ['email' => 'new-address@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email', 'new-address@example.com')
            ->assertJsonMissingPath('data.push_token')
            ->assertJsonMissingPath('data.notification_consents');

        Mail::assertQueued(EmailChangedMail::class, fn (EmailChangedMail $mail) => $mail->hasTo($previous));
    }

    public function test_gdpr_processor_cannot_rectify_a_more_privileged_user(): void
    {
        [$actor, $token] = $this->actorWithRights(['gdpr.process']);
        $admin = User::factory()->create(['organization_id' => $actor->organization_id]);
        $admin->groups()->attach($this->groupWithRights($actor->organization_id, ['users.manage', 'gdpr.process']));

        $this->withToken($token)
            ->patchJson("/api/users/{$admin->id}/privacy/rectification", ['email' => 'attacker@example.com'])
            ->assertForbidden();
    }

    public function test_own_email_change_through_user_update_requires_current_password(): void
    {
        Mail::fake();
        [$user, $token] = $this->actorWithRights(['users.manage', 'users.view']);

        foreach (["/api/users/{$user->id}", "/api/administrators/{$user->id}"] as $uri) {
            $this->withToken($token)->patchJson($uri, ['email' => 'attacker@example.com'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('current_password');
            $this->withToken($token)->patchJson($uri, ['email' => 'attacker@example.com', 'current_password' => 'wrong'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('current_password');
        }
        $this->withToken($token)->patchJson("/api/users/{$user->id}", ['password' => 'NewPassw0rd!x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $this->assertNotSame('attacker@example.com', $user->fresh()->email);
        Mail::assertNothingQueued();

        $this->withToken($token)
            ->patchJson("/api/users/{$user->id}", ['email' => 'renamed@example.com', 'current_password' => 'password'])
            ->assertOk();
        $this->assertSame('renamed@example.com', $user->fresh()->email);
    }

    public function test_own_update_without_credential_change_needs_no_password(): void
    {
        [$user, $token] = $this->actorWithRights(['users.manage', 'users.view']);

        $this->withToken($token)
            ->patchJson("/api/users/{$user->id}", ['first_name' => 'Ion', 'email' => strtoupper($user->email)])
            ->assertOk();
    }

    public function test_own_email_change_through_admin_rectification_requires_current_password(): void
    {
        Mail::fake();
        [$user, $token] = $this->actorWithRights(['gdpr.process']);

        $this->withToken($token)
            ->patchJson("/api/users/{$user->id}/privacy/rectification", ['email' => 'attacker@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $this->assertNotSame('attacker@example.com', $user->fresh()->email);
    }

    public function test_gdpr_processor_cannot_request_or_process_erasure_of_a_more_privileged_user(): void
    {
        [$actor, $token] = $this->actorWithRights(['gdpr.process']);
        $owner = User::factory()->create(['organization_id' => $actor->organization_id]);
        $owner->groups()->attach($this->groupWithRights($actor->organization_id, ['users.manage', 'gdpr.process']));

        $this->withToken($token)
            ->postJson("/api/users/{$owner->id}/privacy/erasure-requests")
            ->assertForbidden();
        $this->withToken($token)
            ->postJson("/api/users/{$owner->id}/privacy/consents", ['purpose' => 'marketing', 'channel' => 'mail', 'policy_version' => 'v1', 'granted' => false])
            ->assertForbidden();

        // A request created by the owner themself (self-service) cannot be processed by the lesser actor.
        $pending = GdprRequest::query()->create([
            'organization_id' => $owner->organization_id, 'user_id' => $owner->id, 'type' => 'erasure',
            'status' => 'pending', 'requested_by' => $owner->id,
        ]);
        $this->withToken($token)
            ->postJson("/api/privacy/requests/{$pending->id}/process")
            ->assertForbidden();

        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertNotNull($owner->fresh()->email);
    }

    public function test_gdpr_processor_can_still_erase_an_equally_privileged_member(): void
    {
        [$actor, $token] = $this->actorWithRights(['gdpr.process']);
        $member = User::factory()->create(['organization_id' => $actor->organization_id]);

        $requestId = $this->withToken($token)
            ->postJson("/api/users/{$member->id}/privacy/erasure-requests")
            ->assertAccepted()
            ->json('data.id');

        $this->withToken($token)
            ->postJson("/api/privacy/requests/{$requestId}/process")
            ->assertOk();
    }

    public function test_per_page_is_capped(): void
    {
        [, $token] = $this->actorWithRights(['users.view']);

        $this->withToken($token)
            ->getJson('/api/users?per_page=100000')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);

        $this->withToken($token)
            ->getJson('/api/users?per_page=0')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1);
    }

    public function test_login_is_limited_per_account_across_ips(): void
    {
        config(['security.rate_limits.login_per_account_per_hour' => 3]);
        $user = User::factory()->create(['password' => 'password']);
        $payload = ['email' => $user->email, 'organization_id' => $user->organization_id, 'password' => 'wrong'];

        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/login', $payload)->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.4'])->postJson('/api/login', $payload)->assertTooManyRequests();
    }

    public function test_smtp_settings_reject_internal_hosts_and_ports(): void
    {
        [, $token] = $this->actorWithRights(['smtp_settings.manage', 'smtp_settings.view']);
        SmtpHostGuard::resolveUsing(fn (string $host): array => $host === 'internal.example.com' ? ['10.1.2.3'] : ['93.184.216.34']);
        $base = ['port' => 587, 'from_address' => 'no-reply@example.com'];

        foreach (['127.0.0.1', '169.254.169.254', '10.0.0.5', 'localhost', 'internal.example.com', '::1'] as $host) {
            $this->withToken($token)
                ->postJson('/api/smtp-settings', $base + ['host' => $host])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('host');
        }

        $this->withToken($token)
            ->postJson('/api/smtp-settings', ['host' => 'smtp.example.com', 'port' => 6379, 'from_address' => 'no-reply@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('port');
    }

    public function test_api_docs_are_hidden_when_disabled(): void
    {
        config(['security.api_docs.enabled' => false]);

        $this->get('/api/documentation')->assertNotFound();
    }

    /**
     * @param  list<string>  $rightNames
     */
    private function groupWithRights(int $organizationId, array $rightNames): Group
    {
        $group = Group::query()->create([
            'name' => 'group-'.fake()->unique()->numberBetween(1, 1_000_000),
            'label' => 'Group',
            'organization_id' => $organizationId,
        ]);

        foreach ($rightNames as $rightName) {
            $group->rights()->attach(Right::query()->firstOrCreate(['name' => $rightName], ['label' => $rightName]));
        }

        return $group;
    }

    /**
     * @param  list<string>  $rightNames
     * @return array{0: User, 1: string}
     */
    private function actorWithRights(array $rightNames): array
    {
        $organization = Organization::factory()->create();
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
        ]);

        if ($rightNames !== []) {
            $user->groups()->attach($this->groupWithRights($organization->id, $rightNames));
        }

        $token = $this->postJson('/api/login', [
            'email' => $user->email,
            'organization_id' => $user->organization_id,
            'password' => 'password',
        ])->json('token');

        return [$user, $token];
    }
}
