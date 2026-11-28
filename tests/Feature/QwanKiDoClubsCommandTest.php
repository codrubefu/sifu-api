<?php

namespace Tests\Feature;

use App\Events\Models\Event;
use App\Events\Models\EventCategory;
use App\Users\Models\Group;
use App\Users\Models\Location;
use App\Users\Models\LocationGroup;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class QwanKiDoClubsCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'qkd').'.php';
        file_put_contents($this->file, '<?php return '.var_export([
            ['organization' => 'Club Alpha', 'slug' => 'alpha', 'email' => 'alpha@example.test', 'first_name' => 'Ana', 'last_name' => 'Pop'],
            ['organization' => 'Club Beta', 'slug' => 'beta', 'email' => 'beta@example.test', 'first_name' => 'Ion', 'last_name' => 'Ionescu'],
        ], true).';');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_bundled_club_list_is_valid(): void
    {
        $clubs = require database_path('data/qwankido_clubs.php');

        $this->assertCount(19, $clubs);
        $this->assertSame(count($clubs), collect($clubs)->pluck('slug')->unique()->count());
        $this->assertSame(count($clubs), collect($clubs)->pluck('organization')->unique()->count());
        foreach ($clubs as $club) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $club['slug']);
            $this->assertNotFalse(filter_var($club['email'], FILTER_VALIDATE_EMAIL), $club['email']);
        }
    }

    public function test_create_provisions_each_club_and_is_idempotent(): void
    {
        $this->assertSame(0, Artisan::call('qwankido:create-clubs', ['--file' => $this->file]));

        $organization = Organization::query()->where('slug', 'alpha')->firstOrFail();
        $this->assertSame('https://alpha.sifu.ro', $organization->url);

        $user = User::withoutGlobalScopes()->where('organization_id', $organization->id)->where('email', 'alpha@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('qwankido', $user->password));
        $adminGroup = Group::withoutGlobalScopes()->where('name', 'alpha-admin')->firstOrFail();
        $this->assertTrue($user->groups()->whereKey($adminGroup->id)->exists());
        $this->assertTrue($adminGroup->rights()->where('name', 'users.manage')->exists());
        $this->assertTrue($adminGroup->rights()->where('name', 'events.manage')->exists());
        $this->assertFalse($adminGroup->rights()->where('name', 'rights.manage')->exists());

        $locationGroup = LocationGroup::withoutGlobalScopes()->where('organization_id', $organization->id)->sole();
        $this->assertSame('Qwan Ki Do', $locationGroup->name);
        $location = Location::withoutGlobalScopes()->where('organization_id', $organization->id)->sole();
        $this->assertSame($locationGroup->id, $location->location_group_id);
        $this->assertTrue($user->locations()->whereKey($location->id)->exists());

        $this->assertEqualsCanonicalizing(
            ['Stagii', 'Antrenamente'],
            EventCategory::withoutGlobalScopes()->where('organization_id', $organization->id)->pluck('name')->all(),
        );
        $events = Event::withoutGlobalScopes()->with('category')->where('organization_id', $organization->id)->get()->keyBy('title');
        $this->assertSame('Antrenamente', $events['Antrenament']->category->name);
        $this->assertSame('Stagii', $events['Stagiu']->category->name);
        $this->assertTrue($events['Antrenament']->occurrences()->exists());
        $this->assertSame(1, $events['Stagiu']->occurrences()->count());

        $this->assertSame(0, Artisan::call('qwankido:create-clubs', ['--file' => $this->file]));
        $this->assertSame(2, Organization::query()->whereIn('slug', ['alpha', 'beta'])->count());
    }

    public function test_delete_removes_only_listed_organizations(): void
    {
        Artisan::call('qwankido:create-clubs', ['--file' => $this->file]);
        $other = Organization::query()->create(['name' => 'Other', 'slug' => 'other']);
        // Same slug as a listed club is not enough: the admin e-mail must match too.
        file_put_contents($this->file, '<?php return '.var_export([
            ['organization' => 'Club Alpha', 'slug' => 'alpha', 'email' => 'alpha@example.test', 'first_name' => 'Ana', 'last_name' => 'Pop'],
            ['organization' => 'Club Beta', 'slug' => 'beta', 'email' => 'beta@example.test', 'first_name' => 'Ion', 'last_name' => 'Ionescu'],
            ['organization' => 'Other', 'slug' => 'other', 'email' => 'nobody@example.test', 'first_name' => 'X', 'last_name' => 'Y'],
        ], true).';');

        $this->assertSame(0, Artisan::call('qwankido:delete-clubs', ['--file' => $this->file, '--force' => true]));

        $this->assertFalse(Organization::query()->whereIn('slug', ['alpha', 'beta'])->exists());
        $this->assertTrue(Organization::query()->whereKey($other->id)->exists());
        $this->assertFalse(User::withoutGlobalScopes()->whereIn('email', ['alpha@example.test', 'beta@example.test'])->exists());
        $this->assertSame(0, Event::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame(0, EventCategory::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame(0, LocationGroup::withoutGlobalScopes()->count());
        $this->assertFalse(Group::withoutGlobalScopes()->where('name', 'like', 'alpha-%')->exists());
    }
}
