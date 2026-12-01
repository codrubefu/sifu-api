<?php

namespace Tests\Feature;

use App\Articles\Models\Article;
use App\Campaigns\Models\Campaign;
use App\CustomFields\Models\CustomField;
use App\Events\Models\Event;
use App\Events\Models\EventCategory;
use App\Events\Models\EventOccurrence;
use App\Events\Models\TrainingGroup;
use App\Notifications\Models\EmailTemplate;
use App\Notifications\Models\PushDevice;
use App\Payments\Models\Payment;
use App\Reporting\Models\Segment;
use App\Service\Models\Service;
use App\Service\Models\ServiceUser;
use App\Users\Http\Middleware\AuthenticateBearerToken;
use App\Users\Models\GdprExport;
use App\Users\Models\GdprRequest;
use App\Users\Models\Grade;
use App\Users\Models\Group;
use App\Users\Models\Location;
use App\Users\Models\LocationGroup;
use App\Users\Models\Organization;
use App\Users\Models\Right;
use App\Users\Models\User;
use App\Users\Models\UserDocument;
use App\Users\Models\UserGrade;
use App\Users\Services\BearerTokenService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Security regression (SEC-001): route-model binding must never resolve another
 * organization's record. Every authenticated route with a bound model is called by an
 * administrator of organization A (holding every right) with organization B's IDs;
 * each call must answer 404. TestCase::call() starts every request with fresh guards,
 * as production PHP-FPM does, so binding cannot piggyback on an earlier request.
 *
 * A new bound model class without a fixture below fails the test on purpose.
 */
class CrossTenantRouteBindingTest extends TestCase
{
    use RefreshDatabase;

    /** Global (non-tenant) models: binding them across organizations is expected. */
    private const GLOBAL_MODELS = [Right::class];

    private Organization $own;

    private Organization $other;

    private User $foreignUser;

    /** @var array<class-string<Model>, int|string> */
    private array $foreignIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The HTTP kernel registers middleware groups and priority on the router.
        $this->app->make(Kernel::class);

        $this->own = Organization::factory()->create();
        $this->other = Organization::factory()->create();
        $this->foreignUser = User::factory()->create(['organization_id' => $this->other->id]);
        $this->foreignIds = $this->foreignFixtures();
    }

    public function test_every_bound_route_returns_404_for_another_organizations_record(): void
    {
        $token = $this->adminWithEveryRight();
        $checked = 0;
        $failures = [];

        foreach ($this->tenantBoundRoutes() as [$route, $bindings]) {
            $uri = '/'.$route->uri();
            foreach ($bindings as $name => $class) {
                $this->assertArrayHasKey($class, $this->foreignIds, "Missing cross-tenant fixture for {$class} ({$route->uri()}).");
                $uri = str_replace(['{'.$name.'}', '{'.$name.'?}'], (string) $this->foreignIds[$class], $uri);
            }

            if (str_contains($uri, '{')) {
                continue; // Unbound scalar parameters; not a route-model binding case.
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->withToken($token)->json($method, $uri)->getStatusCode();
                $checked++;
                if ($status !== 404) {
                    $failures[] = "{$method} {$uri} → {$status}";
                }
            }
        }

        $this->assertGreaterThan(50, $checked, 'Route discovery found suspiciously few bound routes.');
        $this->assertSame([], $failures, "Cross-tenant records were reachable:\n".implode("\n", $failures));
    }

    public function test_authentication_runs_before_route_model_binding(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn (Route $route) => $route->uri() === 'api/groups/{group}' && in_array('GET', $route->methods(), true));

        $middleware = app('router')->gatherRouteMiddleware($route);
        $authPosition = array_search(AuthenticateBearerToken::class, $middleware, true);
        $bindingPosition = array_search(SubstituteBindings::class, $middleware, true);

        $this->assertIsInt($authPosition);
        $this->assertIsInt($bindingPosition);
        $this->assertLessThan($bindingPosition, $authPosition);
    }

    public function test_own_record_is_still_reachable_with_fresh_guards(): void
    {
        $token = $this->adminWithEveryRight();
        $group = Group::query()->create(['organization_id' => $this->own->id, 'name' => 'own-staff', 'label' => 'Own staff']);

        $this->withToken($token)->getJson("/api/groups/{$group->id}")->assertOk();
        $this->withToken($token)->getJson("/api/groups/{$this->foreignIds[Group::class]}")->assertNotFound();
    }

    /**
     * @return array<int, array{0: Route, 1: array<string, class-string<Model>>}>
     */
    private function tenantBoundRoutes(): array
    {
        $routes = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (! in_array(AuthenticateBearerToken::class, app('router')->gatherRouteMiddleware($route), true)) {
                continue;
            }

            $bindings = [];
            foreach ($route->signatureParameters(['subClass' => Model::class]) as $parameter) {
                $class = $parameter->getType()?->getName();
                $inUri = in_array($parameter->getName(), $route->parameterNames(), true);
                if ($class !== null && $inUri && ! in_array($class, self::GLOBAL_MODELS, true)) {
                    $bindings[$parameter->getName()] = $class;
                }
            }

            if ($bindings !== []) {
                $routes[] = [$route, $bindings];
            }
        }

        return $routes;
    }

    private function adminWithEveryRight(): string
    {
        $admin = User::factory()->create(['organization_id' => $this->own->id]);
        $group = Group::query()->create(['organization_id' => $this->own->id, 'name' => 'all-rights', 'label' => 'All rights']);

        $rightNames = collect(app('router')->getRoutes()->getRoutes())
            ->flatMap(fn (Route $route) => $route->gatherMiddleware())
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'right:'))
            ->flatMap(fn (string $middleware) => explode(',', substr($middleware, 6)))
            ->unique();

        foreach ($rightNames as $name) {
            $group->rights()->syncWithoutDetaching([Right::query()->firstOrCreate(['name' => $name], ['label' => $name])->id]);
        }
        $group->rights()->syncWithoutDetaching(Right::query()->pluck('id'));
        $admin->groups()->attach($group);

        return app(BearerTokenService::class)->create($admin);
    }

    /**
     * Raw inserts keep model events and scopes out of fixture creation.
     *
     * @return array<class-string<Model>, int|string>
     */
    private function foreignFixtures(): array
    {
        $org = $this->other->id;
        $userId = $this->foreignUser->id;
        $now = now();
        $insert = fn (string $table, array $values): int => (int) DB::table($table)->insertGetId($values + ['created_at' => $now, 'updated_at' => $now]);
        $insertUuid = function (string $table, array $values) use ($now): string {
            $id = (string) Str::uuid();
            DB::table($table)->insert(['id' => $id] + $values + ['created_at' => $now, 'updated_at' => $now]);

            return $id;
        };

        $grade = $insert('grades', ['organization_id' => $org, 'name' => 'Foreign grade']);
        $service = $insert('services', ['organization_id' => $org, 'name' => 'Foreign pass', 'price' => 10]);
        $category = $insert('event_categories', ['organization_id' => $org, 'name' => 'Foreign category']);
        $event = $insert('events', [
            'organization_id' => $org, 'title' => 'Foreign event', 'start_time' => '10:00', 'end_time' => '11:00',
            'recurrence_type' => 'none', 'start_date' => $now->toDateString(),
        ]);
        $gdprRequest = $insertUuid('gdpr_requests', ['organization_id' => $org, 'user_id' => $userId, 'type' => 'erasure']);

        return [
            User::class => $userId,
            UserDocument::class => $insert('user_documents', [
                'organization_id' => $org, 'user_id' => $userId, 'category' => 'other', 'title' => 'Foreign document',
                'path' => 'documents/foreign.pdf', 'original_name' => 'foreign.pdf', 'mime_type' => 'application/pdf',
                'extension' => 'pdf', 'size' => 1, 'checksum' => Str::random(64),
            ]),
            GdprRequest::class => $gdprRequest,
            GdprExport::class => $insertUuid('gdpr_exports', ['organization_id' => $org, 'user_id' => $userId, 'gdpr_request_id' => $gdprRequest]),
            Group::class => $insert('groups', ['organization_id' => $org, 'name' => 'foreign-staff', 'label' => 'Foreign staff']),
            LocationGroup::class => $insert('location_groups', ['organization_id' => $org, 'name' => 'Foreign location group']),
            Location::class => $insert('locations', ['organization_id' => $org, 'name' => 'Foreign hall']),
            Grade::class => $grade,
            UserGrade::class => $insert('user_grades', ['organization_id' => $org, 'user_id' => $userId, 'grade_id' => $grade, 'obtained_at' => $now->toDateString()]),
            Service::class => $service,
            ServiceUser::class => $insert('service_user', ['service_id' => $service, 'user_id' => $userId, 'status' => 'active']),
            EventCategory::class => $category,
            TrainingGroup::class => $insert('training_groups', ['organization_id' => $org, 'name' => 'Foreign training group']),
            Event::class => $event,
            EventOccurrence::class => $insert('event_occurrences', [
                'organization_id' => $org, 'event_id' => $event, 'occurrence_date' => $now->toDateString(),
                'start_datetime' => $now, 'end_datetime' => $now->copy()->addHour(),
            ]),
            Article::class => $insert('articles', ['organization_id' => $org, 'title' => 'Foreign article', 'description' => 'Foreign']),
            CustomField::class => $insert('custom_fields', [
                'organization_id' => $org, 'entity_type' => 'user', 'name' => 'Foreign field', 'slug' => 'foreign-field', 'type' => 'text',
            ]),
            Payment::class => $insert('payments', [
                'organization_id' => $org, 'first_name' => 'Foreign', 'last_name' => 'Payer',
                'payment_type_id' => 1, 'amount' => 10, 'paid_at' => $now,
            ]),
            Segment::class => $insert('segments', ['organization_id' => $org, 'name' => 'Foreign segment', 'criteria' => '{}']),
            Campaign::class => $insert('campaigns', ['organization_id' => $org, 'name' => 'Foreign campaign', 'channel' => 'email', 'content' => 'Hello']),
            PushDevice::class => $insert('push_devices', ['user_id' => $userId, 'token' => 'foreign-token', 'token_hash' => hash('sha256', 'foreign-token')]),
            EmailTemplate::class => $insert('email_templates', ['organization_id' => $org, 'type' => 'welcome', 'subject' => 'Hi', 'body' => 'Body']),
        ];
    }
}
