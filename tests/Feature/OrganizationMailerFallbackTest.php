<?php

namespace Tests\Feature;

use App\Users\Models\Organization;
use App\Users\Models\OrganizationDisabledModule;
use App\Users\Models\SmtpSetting;
use App\Users\Services\OrganizationAccessService;
use App\Users\Services\OrganizationMailerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationMailerFallbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_without_smtp_settings_uses_application_mailer(): void
    {
        $organization = Organization::factory()->create();

        $this->assertNull(app(OrganizationMailerService::class)->mailerNameFor($organization));
    }

    public function test_inactive_or_incomplete_smtp_settings_fall_back_to_application_mailer(): void
    {
        $organization = Organization::factory()->create();
        $settings = SmtpSetting::query()->withoutGlobalScopes()->create($this->payload($organization->id, ['active' => false]));

        $this->assertNull(app(OrganizationMailerService::class)->mailerNameFor($organization->fresh()));

        $settings->forceFill(['active' => true, 'host' => ''])->save();
        $this->assertNull(app(OrganizationMailerService::class)->mailerNameFor($organization->fresh()));
    }

    public function test_active_smtp_settings_register_organization_mailer(): void
    {
        $organization = Organization::factory()->create();
        SmtpSetting::query()->withoutGlobalScopes()->create($this->payload($organization->id));

        $name = app(OrganizationMailerService::class)->mailerNameFor($organization->fresh());

        $this->assertSame('organization_'.$organization->id, $name);
        $this->assertSame('smtp.example.com', config("mail.mailers.{$name}.host"));
    }

    public function test_disabled_smtp_module_falls_back_to_application_mailer(): void
    {
        $organization = Organization::factory()->create();
        SmtpSetting::query()->withoutGlobalScopes()->create($this->payload($organization->id));
        OrganizationDisabledModule::query()->create(['organization_id' => $organization->id, 'module' => 'smtp-settings']);
        app(OrganizationAccessService::class)->forgetDisabledModules($organization->id);

        $this->assertNull(app(OrganizationMailerService::class)->mailerNameFor($organization->fresh()));
    }

    private function payload(int $organizationId, array $overrides = []): array
    {
        return array_merge([
            'organization_id' => $organizationId,
            'host' => 'smtp.example.com',
            'port' => 587,
            'username' => 'mailer',
            'password' => 'secret',
            'encryption' => 'tls',
            'from_address' => 'no-reply@example.com',
            'from_name' => 'Example Org',
            'active' => true,
        ], $overrides);
    }
}
