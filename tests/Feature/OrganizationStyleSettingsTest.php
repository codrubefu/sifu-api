<?php

namespace Tests\Feature;

use App\Users\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationStyleSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function writeJson(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'style').'.json';
        file_put_contents($path, $content);

        return $path;
    }

    public function test_public_lookup_returns_null_style_settings_by_default(): void
    {
        Organization::factory()->create(['slug' => 'acme', 'url' => 'https://acme.test']);

        $this->getJson('/api/organizations/by-url?url=https://acme.test')
            ->assertOk()
            ->assertJsonPath('data.style_settings', null);
    }

    public function test_command_loads_style_settings_from_json_file_and_lookup_exposes_them(): void
    {
        $organization = Organization::factory()->create(['slug' => 'acme', 'url' => 'https://acme.test']);
        $file = $this->writeJson(json_encode([
            'colors' => ['primary' => ['600' => '#1d4ed8', '700' => '#1E40AF']],
            'background' => '#f8fafc',
            'sidebar' => ['background' => '#0f172a'],
            'font_family' => "'Inter', Arial, sans-serif",
        ]));

        $this->artisan('organization:style-settings', ['organization' => $organization->id, '--file' => $file])
            ->assertSuccessful()
            ->run();

        $this->getJson('/api/organizations/slug/acme')
            ->assertOk()
            ->assertJsonPath('data.style_settings.colors.primary.600', '#1d4ed8')
            ->assertJsonPath('data.style_settings.colors.primary.700', '#1E40AF')
            ->assertJsonPath('data.style_settings.background', '#f8fafc')
            ->assertJsonPath('data.style_settings.sidebar.background', '#0f172a')
            ->assertJsonPath('data.style_settings.font_family', "'Inter', Arial, sans-serif");
    }

    public function test_command_rejects_unknown_keys_and_unsafe_values_without_saving(): void
    {
        $organization = Organization::factory()->create();
        $file = $this->writeJson(json_encode([
            'colors' => ['primary' => ['600' => 'red; background:url(x)'], 'unknown' => []],
            'font_family' => 'Arial; } body { display:none',
            'logo' => 'x',
        ]));

        $this->artisan('organization:style-settings', ['organization' => $organization->id, '--file' => $file])
            ->assertFailed();

        $this->assertNull($organization->fresh()->style_settings);
    }

    public function test_command_rejects_invalid_json(): void
    {
        $organization = Organization::factory()->create();

        $this->artisan('organization:style-settings', ['organization' => $organization->id, '--file' => $this->writeJson('{not json')])
            ->assertFailed();
    }

    public function test_command_clears_style_settings(): void
    {
        $organization = Organization::factory()->create();
        $organization->style_settings = ['background' => '#ffffff'];
        $organization->save();

        $this->artisan('organization:style-settings', ['organization' => $organization->id, '--clear' => true])
            ->assertSuccessful()
            ->run();

        $this->assertNull($organization->fresh()->style_settings);
    }

    public function test_style_settings_are_not_mass_assignable(): void
    {
        $organization = Organization::factory()->create();
        $organization->fill(['style_settings' => ['background' => '#000000']])->save();

        $this->assertNull($organization->fresh()->style_settings);
    }
}
