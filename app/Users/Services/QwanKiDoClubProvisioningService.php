<?php

namespace App\Users\Services;

use App\Events\Models\Event;
use App\Events\Models\EventCategory;
use App\Events\Services\EventOccurrenceGeneratorService;
use App\Service\Models\Service;
use App\Users\Models\Grade;
use App\Users\Models\Group;
use App\Users\Models\Location;
use App\Users\Models\LocationGroup;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use Database\Seeders\ApplicationRights;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Provisions (and removes) the Qwan Ki Do club organizations listed in a registration-form CSV.
 *
 * Each club gets: an organization, an administrator with every tenant right, a "Qwan Ki Do"
 * location group with one branch (filială), the "Stagii" and "Antrenamente" event categories,
 * the weekly trainings (see trainings()), one sample seminar, the club fees (see services())
 * and the Qwan Ki Do grades (see gradeNames()).
 */
class QwanKiDoClubProvisioningService
{
    public const LOCATION_GROUP_NAME = 'Qwan Ki Do';

    public const CATEGORY_SEMINARS = 'Stagii';

    public const CATEGORY_TRAININGS = 'Antrenamente';

    /**
     * Fees every club starts with (RON, renewed by duration).
     *
     * @return array<int, array{name: string, description: string, price: int, duration_days: int}>
     */
    public static function services(): array
    {
        return [
            ['name' => 'Taxa anuala QKD', 'description' => 'Taxa anuală Qwan Ki Do', 'price' => 170, 'duration_days' => 365],
            ['name' => 'Taxa lunara', 'description' => 'Taxa lunară de antrenament', 'price' => 200, 'duration_days' => 30],
        ];
    }

    /**
     * Weekly trainings every club starts with (category "Antrenamente").
     *
     * @return array<int, array{title: string, description: string, days: array<int, string>, start_time: string, end_time: string}>
     */
    public static function trainings(): array
    {
        return [
            ['title' => 'Antrenament copii', 'description' => 'Antrenament Qwan Ki Do copii', 'days' => ['tuesday', 'thursday'], 'start_time' => '19:00:00', 'end_time' => '20:00:00'],
            ['title' => 'Antrenament adulți', 'description' => 'Antrenament Qwan Ki Do adulți', 'days' => ['monday', 'wednesday', 'friday'], 'start_time' => '19:00:00', 'end_time' => '21:00:00'],
        ];
    }

    /**
     * Grades in progression order (created in this order, so ID order is rank order).
     *
     * @return array<int, string>
     */
    public static function gradeNames(): array
    {
        $grades = ['Centura albă'];
        foreach (['galben', 'alb', 'roșu', 'albastru'] as $color) {
            foreach (range(1, 4) as $level) {
                $grades[] = "Cap {$color} {$level}";
            }
        }
        $grades[] = 'Centura neagră';

        return $grades;
    }

    public function __construct(private readonly EventOccurrenceGeneratorService $occurrences) {}

    /**
     * Reads the club list from a CSV export of the registration form.
     *
     * Required columns (header names are matched case- and diacritic-insensitively, extra columns
     * such as "Timestamp" are ignored): "Nume" (family name first, then given names), "Club",
     * "E-mail" and "Domeniu". The delimiter (comma or semicolon) is detected from the header.
     *
     * @return array<int, array{line: int, organization: string, slug: string, email: string, first_name: string, last_name: string}>
     */
    public function clubsFromCsv(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("CSV file not found or not readable: {$path}");
        }

        $handle = fopen($path, 'rb');
        $headerLine = (string) fgets($handle);
        $headerLine = preg_replace('/^\xEF\xBB\xBF/', '', $headerLine);
        $delimiter = substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';
        $header = array_map(fn ($column) => $this->normalizeHeader((string) $column), str_getcsv($headerLine, $delimiter, '"', ''));

        $columns = [];
        foreach (['nume' => ['nume'], 'club' => ['club'], 'email' => ['e-mail', 'email'], 'domeniu' => ['domeniu']] as $key => $aliases) {
            $index = collect($aliases)->map(fn ($alias) => array_search($alias, $header, true))->first(fn ($found) => $found !== false);
            if ($index === null) {
                fclose($handle);
                throw new InvalidArgumentException("CSV column missing: {$aliases[0]}");
            }
            $columns[$key] = $index;
        }

        $clubs = [];
        $line = 1;
        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($row === [null] || trim(implode('', $row)) === '') {
                continue;
            }

            [$firstName, $lastName] = $this->splitName((string) ($row[$columns['nume']] ?? ''));

            $clubs[] = [
                'line' => $line,
                'organization' => $this->clean((string) ($row[$columns['club']] ?? '')),
                'slug' => $this->slugFromDomain((string) ($row[$columns['domeniu']] ?? '')),
                'email' => mb_strtolower(preg_replace('/\s+/u', '', (string) ($row[$columns['email']] ?? ''))),
                'first_name' => $firstName,
                'last_name' => $lastName,
            ];
        }
        fclose($handle);

        return $clubs;
    }

    /**
     * "HONG-HA.SIFU.RO", "https://kimlan.sifu.ro/" and "Kim Lan" become "hong-ha", "kimlan" and "kim-lan".
     */
    public function slugFromDomain(string $domain): string
    {
        $domain = mb_strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = explode('/', $domain)[0];
        $domain = preg_replace('/\.sifu\.ro$/', '', $domain);

        return Str::slug($domain);
    }

    /**
     * The form asks for "Nume" with the family name first: "Hutanu Elena Emanuella" becomes
     * first_name "Elena Emanuella", last_name "Hutanu". A single word is used as the first name,
     * with "-" as the last name. Names written entirely in capitals are converted to title case.
     *
     * @return array{0: string, 1: string}
     */
    public function splitName(string $name): array
    {
        $name = $this->clean($name);
        if ($name !== '' && mb_strtoupper($name) === $name) {
            $name = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
        }

        $parts = $name === '' ? [] : explode(' ', $name);

        return match (count($parts)) {
            0 => ['', ''],
            1 => [$parts[0], '-'],
            default => [implode(' ', array_slice($parts, 1)), $parts[0]],
        };
    }

    private function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    private function normalizeHeader(string $column): string
    {
        return Str::lower(Str::ascii($this->clean($column)));
    }

    public function url(string $slug): string
    {
        return "https://{$slug}.sifu.ro";
    }

    /**
     * The organization created for a club, or null when none exists. A slug alone is not proof
     * of ownership: the club administrator e-mail must also belong to that organization.
     */
    public function findProvisioned(array $club): ?Organization
    {
        $organization = Organization::query()->where('slug', $club['slug'])->first();

        if ($organization === null) {
            return null;
        }

        $ownsAdmin = User::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('email', $club['email'])
            ->exists();

        return $ownsAdmin ? $organization : null;
    }

    /**
     * @return array{organization: Organization, user: User, location: Location, events: array<int, Event>}
     */
    public function provision(array $club, string $password, string $planCode = 'pro'): array
    {
        $planId = DB::table('organization_plans')->where('code', $planCode)->value('id');

        if ($planId === null) {
            throw new InvalidArgumentException("Unknown organization plan [{$planCode}].");
        }

        return DB::transaction(function () use ($club, $password, $planId): array {
            $organization = Organization::query()->create([
                'name' => $club['organization'],
                'slug' => $club['slug'],
                'url' => $this->url($club['slug']),
                'description' => 'Club Qwan Ki Do',
                'email' => $club['email'],
            ]);
            $organization->plan_id = $planId;
            $organization->save();

            $rights = ApplicationRights::definitions()->mapWithKeys(fn (array $right) => [
                $right['name'] => Right::query()->firstOrCreate(
                    ['name' => $right['name']],
                    ['label' => $right['label'], 'description' => $right['description']],
                ),
            ]);

            $adminGroup = Group::withoutGlobalScopes()->create([
                'name' => $this->uniqueGroupName($club['slug'].'-admin'),
                'label' => 'Administrator',
                'description' => 'Full application access.',
                'organization_id' => $organization->id,
            ]);
            $adminGroup->rights()->sync($rights->pluck('id'));

            $userGroup = Group::withoutGlobalScopes()->create([
                'name' => $this->uniqueGroupName($club['slug'].'-user'),
                'label' => 'User',
                'description' => 'Basic authenticated access.',
                'organization_id' => $organization->id,
            ]);
            $userGroup->rights()->sync([$rights->get('profile.view')->id]);

            $user = User::query()->create([
                'first_name' => $club['first_name'],
                'last_name' => $club['last_name'],
                'email' => $club['email'],
                'password' => $password,
                'active' => true,
                'organization_id' => $organization->id,
            ]);
            $user->groups()->sync([$adminGroup->id]);

            $locationGroup = LocationGroup::query()->create([
                'name' => self::LOCATION_GROUP_NAME,
                'description' => 'Organizația Qwan Ki Do',
                'organization_id' => $organization->id,
            ]);

            $location = Location::query()->create([
                'name' => 'Filiala '.$club['organization'],
                'description' => 'Filiala principală',
                'organization_id' => $organization->id,
                'location_group_id' => $locationGroup->id,
            ]);
            $user->locations()->sync([$location->id]);

            $seminars = EventCategory::query()->create([
                'organization_id' => $organization->id,
                'name' => self::CATEGORY_SEMINARS,
                'color' => '#C0392B',
                'description' => 'Stagii Qwan Ki Do',
                'is_active' => true,
            ]);
            $trainings = EventCategory::query()->create([
                'organization_id' => $organization->id,
                'name' => self::CATEGORY_TRAININGS,
                'color' => '#2980B9',
                'description' => 'Antrenamente regulate',
                'is_active' => true,
            ]);

            $this->ensureGrades($organization);
            $this->ensureServices($organization);

            $seminarDay = Carbon::today()->addMonth()->next(Carbon::SATURDAY);

            $events = [
                ...$this->createMissingTrainings($organization, $trainings, $location, $user),
                $this->createEvent([
                    'organization_id' => $organization->id,
                    'category_id' => $seminars->id,
                    'location_id' => $location->id,
                    'instructor_id' => $user->id,
                    'title' => 'Stagiu',
                    'description' => 'Stagiu Qwan Ki Do',
                    'start_time' => '10:00:00',
                    'end_time' => '13:00:00',
                    'recurrence_type' => 'once',
                    'start_date' => $seminarDay->toDateString(),
                    'end_date' => $seminarDay->toDateString(),
                    'status' => 'active',
                    'max_participants' => 50,
                ]),
            ];

            return ['organization' => $organization, 'user' => $user, 'location' => $location, 'events' => $events];
        });
    }

    /**
     * Deletes the organization and every row that belongs to it (including soft-deleted rows).
     * Private files are removed only after the transaction commits.
     */
    public function purge(Organization $organization): void
    {
        DB::transaction(function () use ($organization): void {
            $id = $organization->id;
            $users = DB::table('users')->where('organization_id', $id)->pluck('id');
            $services = DB::table('services')->where('organization_id', $id)->pluck('id');
            $groups = DB::table('groups')->where('organization_id', $id)->pluck('id');

            $deliveries = DB::table('notification_deliveries')->whereIn('user_id', $users)->pluck('id');
            DB::table('notification_attempts')->whereIn('notification_delivery_id', $deliveries)->delete();
            DB::table('notification_deliveries')->whereIn('user_id', $users)->delete();
            DB::table('sms_messages')->whereIn('user_id', $users)->orWhereIn('service_id', $services)->delete();

            foreach (['user_documents', 'report_exports', 'gdpr_exports'] as $table) {
                $files = DB::table($table)->where('organization_id', $id)->get($table === 'report_exports' ? ['path'] : ['disk', 'path']);
                DB::afterCommit(function () use ($files, $table): void {
                    foreach ($files as $file) {
                        if ($file->path) {
                            Storage::disk($table === 'report_exports' ? 'local' : $file->disk)->delete($file->path);
                        }
                    }
                });
            }

            DB::table('service_user')->whereIn('service_id', $services)->orWhereIn('user_id', $users)->delete();
            // Order matters: these tables hold restrict-on-delete references to users, grades or the organization.
            foreach ([
                'campaigns', 'articles', 'segments', 'payments', 'event_occurrences', 'events',
                'event_categories', 'services', 'custom_field_values', 'custom_fields', 'audit_logs',
                'user_documents', 'user_grades', 'grades', 'report_exports', 'gdpr_exports',
                'gdpr_requests', 'consent_records', 'smtp_settings', 'email_templates',
                'organization_limit_overrides', 'organization_event_limit_blocks', 'personal_access_tokens',
            ] as $table) {
                DB::table($table)->where('organization_id', $id)->delete();
            }
            foreach (['notification_preferences', 'push_devices', 'password_setup_tokens', 'sessions', 'group_user', 'location_user', 'personal_access_tokens'] as $table) {
                DB::table($table)->whereIn('user_id', $users)->delete();
            }
            DB::table('group_right')->whereIn('group_id', $groups)->delete();
            DB::table('groups')->whereIn('id', $groups)->delete();
            DB::table('organizations')->where('id', $id)->update(['demo_admin_user_id' => null]);
            DB::table('users')->where('organization_id', $id)->delete();
            DB::table('locations')->where('organization_id', $id)->delete();
            DB::table('location_groups')->where('organization_id', $id)->delete();
            DB::table('organizations')->where('id', $id)->delete();
        });
    }

    /**
     * Adds one event to a provisioned club. The category is found by name (created when missing),
     * the branch is the club's "Qwan Ki Do" location (or its first location), and the club
     * administrator is the instructor. Returns null when the club already has an event with the
     * same title and start date, so the command can be re-run safely.
     *
     * @param  array{title: string, category: string, description: ?string, recurrence_type: string, recurrence_days: ?array, start_date: string, end_date: ?string, start_time: string, end_time: string, max_participants: ?int}  $data
     */
    public function addEvent(Organization $organization, string $adminEmail, array $data): ?Event
    {
        return DB::transaction(function () use ($organization, $adminEmail, $data): ?Event {
            $exists = Event::withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('title', $data['title'])
                ->whereDate('start_date', $data['start_date'])
                ->exists();

            if ($exists) {
                return null;
            }

            $admin = User::withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('email', $adminEmail)
                ->firstOrFail();

            $location = $this->clubLocation($organization);
            $category = $this->findOrCreateCategory($organization, $data['category']);

            return $this->createEvent([
                'organization_id' => $organization->id,
                'category_id' => $category->id,
                'location_id' => $location?->id,
                'instructor_id' => $admin->id,
                'title' => $data['title'],
                'description' => $data['description'],
                'start_time' => $data['start_time'].':00',
                'end_time' => $data['end_time'].':00',
                'recurrence_type' => $data['recurrence_type'],
                'recurrence_days' => $data['recurrence_type'] === 'weekly' ? $data['recurrence_days'] : null,
                'start_date' => $data['start_date'],
                'end_date' => $data['recurrence_type'] === 'once' ? $data['start_date'] : $data['end_date'],
                'status' => 'active',
                'max_participants' => $data['max_participants'],
            ]);
        });
    }

    /**
     * Creates the missing Qwan Ki Do grades of a club and returns how many were added. A grade
     * that exists (or was soft-deleted by the club) is left untouched.
     */
    public function ensureGrades(Organization $organization): int
    {
        $names = self::gradeNames();
        $existing = Grade::withoutGlobalScopes()->withTrashed()
            ->where('organization_id', $organization->id)
            ->whereIn('name', $names)
            ->pluck('name')
            ->all();

        $added = 0;
        foreach ($names as $rank => $name) {
            if (in_array($name, $existing, true)) {
                continue;
            }

            Grade::query()->create([
                'organization_id' => $organization->id,
                'name' => $name,
                'description' => 'Grad Qwan Ki Do '.($rank + 1).' din '.count($names),
                'is_active' => true,
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * Creates the missing club fees (see services()) and returns how many were added. A fee with
     * the same name (even soft-deleted or edited by the club) is left untouched.
     */
    public function ensureServices(Organization $organization): int
    {
        $existing = Service::withoutGlobalScopes()->withTrashed()
            ->where('organization_id', $organization->id)
            ->pluck('name')
            ->all();

        $added = 0;
        foreach (self::services() as $service) {
            if (in_array($service['name'], $existing, true)) {
                continue;
            }

            Service::query()->create([
                'organization_id' => $organization->id,
                'name' => $service['name'],
                'description' => $service['description'],
                'type' => 'membership',
                'price' => $service['price'],
                'currency' => 'RON',
                'duration_days' => $service['duration_days'],
                'expiration_rule' => 'duration',
                'is_active' => true,
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * Creates the missing weekly trainings (see trainings()) of a provisioned club, with the CSV
     * administrator as instructor, and returns how many were added. A training with the same
     * title (even soft-deleted) is left untouched.
     */
    public function ensureTrainings(Organization $organization, string $adminEmail): int
    {
        return DB::transaction(function () use ($organization, $adminEmail): int {
            $admin = User::withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('email', $adminEmail)
                ->firstOrFail();

            return count($this->createMissingTrainings(
                $organization,
                $this->findOrCreateCategory($organization, self::CATEGORY_TRAININGS),
                $this->clubLocation($organization),
                $admin,
            ));
        });
    }

    /**
     * @return array<int, Event>
     */
    private function createMissingTrainings(Organization $organization, EventCategory $category, ?Location $location, User $instructor): array
    {
        $existing = Event::withoutGlobalScopes()->withTrashed()
            ->where('organization_id', $organization->id)
            ->pluck('title')
            ->all();
        $today = Carbon::today();

        $events = [];
        foreach (self::trainings() as $training) {
            if (in_array($training['title'], $existing, true)) {
                continue;
            }

            $events[] = $this->createEvent([
                'organization_id' => $organization->id,
                'category_id' => $category->id,
                'location_id' => $location?->id,
                'instructor_id' => $instructor->id,
                'title' => $training['title'],
                'description' => $training['description'],
                'start_time' => $training['start_time'],
                'end_time' => $training['end_time'],
                'recurrence_type' => 'weekly',
                'recurrence_days' => $training['days'],
                'start_date' => $today->toDateString(),
                'end_date' => $today->copy()->addMonths(3)->toDateString(),
                'status' => 'active',
                'max_participants' => 30,
            ]);
        }

        return $events;
    }

    /** The club branch in the "Qwan Ki Do" location group, otherwise its first location. */
    private function clubLocation(Organization $organization): ?Location
    {
        return Location::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->orderByRaw('CASE WHEN location_group_id IN (SELECT id FROM location_groups WHERE organization_id = ? AND name = ?) THEN 0 ELSE 1 END', [$organization->id, self::LOCATION_GROUP_NAME])
            ->orderBy('id')
            ->first();
    }

    private function findOrCreateCategory(Organization $organization, string $name): EventCategory
    {
        return EventCategory::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('name', $name)
            ->first()
            ?? EventCategory::query()->create([
                'organization_id' => $organization->id,
                'name' => $name,
                'is_active' => true,
            ]);
    }

    private function createEvent(array $attributes): Event
    {
        $event = Event::query()->create($attributes);
        $this->occurrences->generateForNewEvent($event);

        return $event;
    }

    private function uniqueGroupName(string $baseName): string
    {
        $baseName = Str::slug($baseName);
        $name = $baseName;
        $suffix = 1;

        while (Group::withoutGlobalScopes()->where('name', $name)->exists()) {
            $name = "{$baseName}-{$suffix}";
            $suffix++;
        }

        return $name;
    }
}
