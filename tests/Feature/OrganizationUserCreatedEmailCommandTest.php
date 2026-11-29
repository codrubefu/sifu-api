<?php

namespace Tests\Feature;

use App\Users\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationUserCreatedEmailCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_toggles_and_shows_option(): void
    {
        $organization = Organization::factory()->create();

        $this->artisan('organization:user-created-email', ['organization' => $organization->id, '--enable' => true])
            ->expectsOutputToContain('send_user_created_email = true')
            ->assertSuccessful();
        $this->assertTrue($organization->fresh()->send_user_created_email);

        $this->artisan('organization:user-created-email', ['organization' => $organization->id, '--disable' => true])
            ->assertSuccessful();
        $this->assertFalse($organization->fresh()->send_user_created_email);

        $this->artisan('organization:user-created-email', ['organization' => 999999])->assertFailed();
    }
}
