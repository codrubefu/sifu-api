<?php

namespace Tests\Feature;

use App\Events\Models\Event;
use App\Events\Models\EventCategory;
use App\Users\Models\Grade;
use App\Users\Models\Group;
use App\Users\Models\Location;
use App\Users\Models\LocationGroup;
use App\Users\Models\Organization;
use App\Users\Models\User;
use App\Users\Services\QwanKiDoClubProvisioningService;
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

        $this->file = tempnam(sys_get_temp_dir(), 'qkd').'.csv';
        $this->writeCsv([
            ['27/11/2026 10:00:00', 'Pop Ana', 'Club Alpha', 'alpha@example.test', 'Alpha.sifu.ro'],
            ['27/11/2026 10:05:00', 'IONESCU ION  ', ' Club   Beta ', 'Beta @Example.test', 'beta'],
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_csv_rows_are_normalized(): void
    {
        file_put_contents($this->file, "\xEF\xBB\xBFTimestamp;Nume;Club;E-mail;Domeniu\n"
            ."27/11/2026;ȚURCANU EUGEN CRISTIAN ;Clubul Sportiv DAO Botoșani ;daobotosani@gmail.com;DAOBT.sifu.ro\n"
            ."27/11/2026;Sorin;HAC LON TRAO;junona2121@proton.me;TAO SU SORIN-QKD\n"
            ."\n"
            ."27/11/2026;Boca  Vasile;MANH SU TU;bok_qkd @yahoo.com;https://Ophate.sifu.ro/\n");

        $clubs = app(QwanKiDoClubProvisioningService::class)->clubsFromCsv($this->file);

        $this->assertSame([
            ['line' => 2, 'organization' => 'Clubul Sportiv DAO Botoșani', 'slug' => 'daobt', 'email' => 'daobotosani@gmail.com', 'first_name' => 'Eugen Cristian', 'last_name' => 'Țurcanu'],
            ['line' => 3, 'organization' => 'HAC LON TRAO', 'slug' => 'tao-su-sorin-qkd', 'email' => 'junona2121@proton.me', 'first_name' => 'Sorin', 'last_name' => '-'],
            ['line' => 5, 'organization' => 'MANH SU TU', 'slug' => 'ophate', 'email' => 'bok_qkd@yahoo.com', 'first_name' => 'Vasile', 'last_name' => 'Boca'],
        ], $clubs);
    }

    public function test_missing_column_or_file_fails(): void
    {
        file_put_contents($this->file, "Nume,Club,E-mail\nPop Ana,Alpha,a@example.test\n");
        $this->assertSame(1, Artisan::call('qwankido:create-clubs', ['file' => $this->file]));
        $this->assertStringContainsString('domeniu', Artisan::output());

        $this->assertSame(1, Artisan::call('qwankido:create-clubs', ['file' => $this->file.'.missing']));
        $this->assertSame(0, Organization::query()->count());
    }

    public function test_invalid_row_is_reported_without_blocking_the_others(): void
    {
        $this->writeCsv([
            ['t', 'Pop Ana', 'Club Alpha', 'not-an-email', 'alpha'],
            ['t', 'Ionescu Ion', 'Club Beta', 'beta@example.test', 'beta'],
        ]);

        $this->assertSame(1, Artisan::call('qwankido:create-clubs', ['file' => $this->file]));
        $this->assertFalse(Organization::query()->where('slug', 'alpha')->exists());
        $this->assertTrue(Organization::query()->where('slug', 'beta')->exists());
    }

    public function test_create_provisions_each_club_and_is_idempotent(): void
    {
        $this->assertSame(0, Artisan::call('qwankido:create-clubs', ['file' => $this->file]));

        $organization = Organization::query()->where('slug', 'alpha')->firstOrFail();
        $this->assertSame('https://alpha.sifu.ro', $organization->url);
        $beta = Organization::query()->where('slug', 'beta')->firstOrFail();
        $this->assertSame('Club Beta', $beta->name);
        $betaAdmin = User::withoutGlobalScopes()->where('organization_id', $beta->id)->sole();
        $this->assertSame(['beta@example.test', 'Ion', 'Ionescu'], [$betaAdmin->email, $betaAdmin->first_name, $betaAdmin->last_name]);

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

        $this->assertSame(0, Artisan::call('qwankido:create-clubs', ['file' => $this->file]));
        $this->assertSame(2, Organization::query()->whereIn('slug', ['alpha', 'beta'])->count());
    }

    public function test_delete_removes_only_listed_organizations(): void
    {
        Artisan::call('qwankido:create-clubs', ['file' => $this->file]);
        $other = Organization::query()->create(['name' => 'Other', 'slug' => 'other']);
        // Same slug as a CSV row is not enough: the admin e-mail must match too.
        $this->writeCsv([
            ['t', 'Pop Ana', 'Club Alpha', 'alpha@example.test', 'alpha'],
            ['t', 'Ionescu Ion', 'Club Beta', 'beta@example.test', 'beta'],
            ['t', 'Y X', 'Other', 'nobody@example.test', 'other'],
        ]);

        $this->assertSame(0, Artisan::call('qwankido:delete-clubs', ['file' => $this->file, '--force' => true]));

        $this->assertFalse(Organization::query()->whereIn('slug', ['alpha', 'beta'])->exists());
        $this->assertTrue(Organization::query()->whereKey($other->id)->exists());
        $this->assertFalse(User::withoutGlobalScopes()->whereIn('email', ['alpha@example.test', 'beta@example.test'])->exists());
        $this->assertSame(0, Event::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame(0, EventCategory::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame(0, LocationGroup::withoutGlobalScopes()->count());
        $this->assertFalse(Group::withoutGlobalScopes()->where('name', 'like', 'alpha-%')->exists());
    }

    public function test_each_club_gets_the_grades_in_rank_order(): void
    {
        $this->assertSame(0, Artisan::call('qwankido:create-clubs', ['file' => $this->file]));

        $organization = Organization::query()->where('slug', 'alpha')->firstOrFail();
        $names = Grade::withoutGlobalScopes()->where('organization_id', $organization->id)->orderBy('id')->pluck('name')->all();

        $this->assertSame([
            'Centura albă',
            'Cap galben 1', 'Cap galben 2', 'Cap galben 3', 'Cap galben 4',
            'Cap alb 1', 'Cap alb 2', 'Cap alb 3', 'Cap alb 4',
            'Cap roșu 1', 'Cap roșu 2', 'Cap roșu 3', 'Cap roșu 4',
            'Cap albastru 1', 'Cap albastru 2', 'Cap albastru 3', 'Cap albastru 4',
            'Centura neagră',
        ], $names);
        $this->assertSame(36, Grade::withoutGlobalScopes()->count());
    }

    public function test_rerun_adds_only_missing_grades_to_existing_clubs(): void
    {
        Artisan::call('qwankido:create-clubs', ['file' => $this->file]);
        $organization = Organization::query()->where('slug', 'alpha')->firstOrFail();
        Grade::withoutGlobalScopes()->where('organization_id', $organization->id)->where('name', 'like', 'Cap roșu%')->forceDelete();
        Grade::withoutGlobalScopes()->where('organization_id', $organization->id)->where('name', 'Centura neagră')->delete();

        $this->assertSame(0, Artisan::call('qwankido:create-clubs', ['file' => $this->file]));
        $this->assertStringContainsString('4 missing grades added', Artisan::output());

        $this->assertSame(17, Grade::withoutGlobalScopes()->where('organization_id', $organization->id)->whereNull('deleted_at')->count());
        $this->assertSame(1, Grade::withoutGlobalScopes()->where('organization_id', $organization->id)->whereNotNull('deleted_at')->count());
    }

    public function test_add_event_adds_a_one_time_seminar_to_every_club_once(): void
    {
        Artisan::call('qwankido:create-clubs', ['file' => $this->file]);

        $arguments = [
            'file' => $this->file, '--title' => 'Stagiu național', '--category' => 'Stagii',
            '--date' => now()->addDays(10)->toDateString(), '--start' => '09:00', '--end' => '17:00',
            '--max-participants' => '80',
        ];
        $this->assertSame(0, Artisan::call('qwankido:add-event', $arguments));

        foreach (['alpha', 'beta'] as $slug) {
            $organization = Organization::query()->where('slug', $slug)->firstOrFail();
            $event = Event::withoutGlobalScopes()->with('category')->where('organization_id', $organization->id)->where('title', 'Stagiu național')->sole();
            $this->assertSame('Stagii', $event->category->name);
            $this->assertSame(80, (int) $event->max_participants);
            $this->assertSame('Filiala '.$organization->name, Location::withoutGlobalScopes()->findOrFail($event->location_id)->name);
            $this->assertSame(1, $event->occurrences()->count());
            $this->assertSame(1, EventCategory::withoutGlobalScopes()->where('organization_id', $organization->id)->where('name', 'Stagii')->count());
        }

        // Re-running with the same title and date does not duplicate the event.
        $this->assertSame(0, Artisan::call('qwankido:add-event', $arguments));
        $this->assertSame(2, Event::withoutGlobalScopes()->where('title', 'Stagiu național')->count());
    }

    public function test_add_event_creates_weekly_training_and_missing_category(): void
    {
        Artisan::call('qwankido:create-clubs', ['file' => $this->file]);

        $this->assertSame(0, Artisan::call('qwankido:add-event', [
            'file' => $this->file, '--title' => 'Antrenament copii', '--category' => 'Copii',
            '--recurrence' => 'weekly', '--days' => 'Monday, wednesday',
            '--date' => now()->toDateString(), '--until' => now()->addWeeks(4)->toDateString(),
            '--start' => '17:00', '--end' => '18:00',
        ]));

        $event = Event::withoutGlobalScopes()->with('category')->where('title', 'Antrenament copii')->firstOrFail();
        $this->assertSame('Copii', $event->category->name);
        $this->assertSame(['monday', 'wednesday'], $event->recurrence_days);
        $this->assertGreaterThanOrEqual(8, $event->occurrences()->count());
    }

    public function test_add_event_rejects_invalid_options_without_writing(): void
    {
        Artisan::call('qwankido:create-clubs', ['file' => $this->file]);
        $before = Event::withoutGlobalScopes()->count();

        $this->assertSame(1, Artisan::call('qwankido:add-event', [
            'file' => $this->file, '--title' => 'X', '--recurrence' => 'weekly',
            '--date' => now()->toDateString(), '--start' => '19:00', '--end' => '18:00',
        ]));
        $this->assertSame($before, Event::withoutGlobalScopes()->count());
    }

    private function writeCsv(array $rows): void
    {
        $handle = fopen($this->file, 'wb');
        fputcsv($handle, ['Timestamp', 'Nume', 'Club', 'E-mail', 'Domeniu'], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);
    }
}
