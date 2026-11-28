<?php

namespace App\Users\Services;

use App\Events\Models\Event;
use App\Events\Models\EventCategory;
use App\Events\Services\EventOccurrenceGeneratorService;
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
 * Provisions (and removes) the Qwan Ki Do club organizations listed in database/data/qwankido_clubs.php.
 *
 * Each club gets: an organization, an administrator with every tenant right, a "Qwan Ki Do"
 * location group with one branch (filială), the "Stagii" and "Antrenamente" event categories,
 * and one sample event in each category.
 */
class QwanKiDoClubProvisioningService
{
    public const LOCATION_GROUP_NAME = 'Qwan Ki Do';

    public const CATEGORY_SEMINARS = 'Stagii';

    public const CATEGORY_TRAININGS = 'Antrenamente';

    public function __construct(private readonly EventOccurrenceGeneratorService $occurrences) {}

    /**
     * @return array<int, array{organization: string, slug: string, email: string, first_name: string, last_name: string}>
     */
    public function clubs(?string $path = null): array
    {
        $path ??= database_path('data/qwankido_clubs.php');

        if (! is_file($path)) {
            throw new InvalidArgumentException("Club list not found: {$path}");
        }

        $clubs = require $path;

        if (! is_array($clubs)) {
            throw new InvalidArgumentException("Club list must return an array: {$path}");
        }

        return array_values($clubs);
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

            $today = Carbon::today();
            $seminarDay = $today->copy()->addMonth()->next(Carbon::SATURDAY);

            $events = [
                $this->createEvent([
                    'organization_id' => $organization->id,
                    'category_id' => $trainings->id,
                    'location_id' => $location->id,
                    'instructor_id' => $user->id,
                    'title' => 'Antrenament',
                    'description' => 'Antrenament Qwan Ki Do',
                    'start_time' => '18:00:00',
                    'end_time' => '19:30:00',
                    'recurrence_type' => 'weekly',
                    'recurrence_days' => ['tuesday', 'thursday'],
                    'start_date' => $today->toDateString(),
                    'end_date' => $today->copy()->addMonths(3)->toDateString(),
                    'status' => 'active',
                    'max_participants' => 30,
                ]),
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
