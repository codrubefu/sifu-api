<?php

namespace App\Users\Http\Controllers\Api;

use App\Events\Http\Resources\EventOccurrenceResource;
use App\Events\Support\InstructorScope;
use App\Notifications\Events\NotificationRequested;
use App\Service\Models\Service;
use App\Service\Services\ServiceDocumentSequenceService;
use App\Service\Services\ServiceLifecycleService;
use App\Users\Http\Controllers\Controller;
use App\Users\Http\Requests\ListUsersRequest;
use App\Users\Http\Requests\StoreUserRequest;
use App\Users\Http\Requests\SyncUserServicesRequest;
use App\Users\Http\Requests\UpdateUserRequest;
use App\Users\Http\Resources\ActivityResource;
use App\Users\Http\Resources\UserCodeSearchResource;
use App\Users\Http\Resources\UserResource;
use App\Users\Mail\EmailChangedMail;
use App\Users\Mail\PasswordSetupMail;
use App\Users\Models\AuditLog;
use App\Users\Models\GdprRequest;
use App\Users\Models\Scopes\LocationAccessScope;
use App\Users\Models\User;
use App\Users\Models\UserDocument;
use App\Users\Services\BusinessActivityLogger;
use App\Users\Services\GdprErasureService;
use App\Users\Services\OrganizationAccessService;
use App\Users\Support\Pagination;
use App\Users\Support\PrivilegeGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class UserController extends Controller
{
    private const USER_CODE_SEARCH_MIN_LENGTH = 3;

    public function __construct(
        private readonly OrganizationAccessService $organizationAccess,
        private readonly BusinessActivityLogger $activityLogger,
        private readonly GdprErasureService $gdprErasureService,
        private readonly ServiceDocumentSequenceService $documentSequences,
        private readonly InstructorScope $instructorScope,
    ) {}

    public function index(ListUsersRequest $request): AnonymousResourceCollection
    {
        return $this->userList($request);
    }

    public function administrators(ListUsersRequest $request): AnonymousResourceCollection
    {
        return $this->userList($request, hasGroups: true, exceptOnlyRight: 'profile.view');
    }

    public function clients(ListUsersRequest $request): AnonymousResourceCollection
    {
        return $this->userList($request, onlyRight: 'profile.view');
    }

    /**
     * Same organization, location and instructor scopes as every other member list (SEC-004).
     * A search shorter than USER_CODE_SEARCH_MIN_LENGTH returns an empty page instead of the
     * whole member base; LIKE wildcards in the input are matched literally.
     */
    public function searchByUserCode(Request $request): AnonymousResourceCollection
    {
        $search = trim($request->string('search')->toString());
        // "!" as LIKE escape character: portable across MySQL and SQLite (a backslash is not).
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);

        $users = $this->instructorScope->members(User::query(), $request->user())
            ->with(['activeServices', 'activeUserGrade.grade'])
            ->when(
                mb_strlen($search) >= self::USER_CODE_SEARCH_MIN_LENGTH,
                fn ($query) => $query->whereRaw("users.user_code like ? escape '!'", ["%{$escaped}%"]),
                fn ($query) => $query->whereRaw('1 = 0'),
            )
            ->orderBy('user_code', 'asc')
            ->paginate(Pagination::perPage($request, 15));

        return UserCodeSearchResource::collection($users);
    }

    private function userList(
        ListUsersRequest $request,
        ?bool $hasGroups = null,
        ?string $onlyRight = null,
        ?string $exceptOnlyRight = null,
    ): AnonymousResourceCollection {
        $scoped = $this->instructorScope->members(User::query(), $request->user())
            ->when($hasGroups === true, fn ($query) => $query->has('groups'))
            ->when($hasGroups === false, fn ($query) => $query->doesntHave('groups'))
            ->when($onlyRight !== null, function ($query) use ($onlyRight): void {
                $query->where(function ($query) use ($onlyRight): void {
                    $query->whereDoesntHave('groups.rights')
                        ->orWhere(function ($query) use ($onlyRight): void {
                            $query->whereHas('groups.rights', fn ($query) => $query->where('name', $onlyRight))
                                ->whereDoesntHave('groups.rights', fn ($query) => $query->where('name', '!=', $onlyRight));
                        });
                });
            })
            ->when($exceptOnlyRight !== null, function ($query) use ($exceptOnlyRight): void {
                $query->where(function ($query) use ($exceptOnlyRight): void {
                    $query->whereDoesntHave('groups.rights', fn ($query) => $query->where('name', $exceptOnlyRight))
                        ->orWhereHas('groups.rights', fn ($query) => $query->where('name', '!=', $exceptOnlyRight));
                });
            });

        // Total of the list before search/filters, so the UI can show "N of TOTAL".
        $scopeTotal = (clone $scoped)->count();
        // Without search or filters the paginated total is the same number: reuse it
        // instead of running the (scope-heavy) COUNT query a second time.
        $unfiltered = $request->string('search')->isEmpty()
            && array_diff_key($request->validated(), ['sort' => true]) === [];

        $users = $scoped
            ->with($this->userRelationsForResponse($request->user()?->organization_id))
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request): void {
                $search = $request->string('search')->toString();

                $query->where(function ($query) use ($search): void {
                    $query->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('user_code', 'like', "%{$search}%");
                });
            })
            ->tap(fn ($query) => $this->applyListFilters($query, $request))
            ->tap(fn ($query) => $this->applyListSort($query, $request->validated('sort', 'name')))
            ->paginate(Pagination::perPage($request, 15), total: $unfiltered ? $scopeTotal : null);

        return UserResource::collection($users)->additional(['meta' => ['scope_total' => $scopeTotal]]);
    }

    /**
     * Optional list filters (all combined with AND). "Active service" uses the same
     * definition as User::activeServices(), see ServiceLifecycleService::constrainToEffectivelyActive().
     *
     * @param  Builder<User>  $query
     */
    private function applyListFilters($query, ListUsersRequest $request): void
    {
        $filters = $request->validated();
        $lifecycle = app(ServiceLifecycleService::class);
        $now = now();
        $activeService = fn ($query) => $lifecycle->constrainToEffectivelyActive($query, $now);

        if (array_key_exists('active', $filters)) {
            $query->where('users.active', (bool) (int) $filters['active']);
        }

        if (array_key_exists('has_active_service', $filters)) {
            (bool) (int) $filters['has_active_service']
                ? $query->whereHas('services', $activeService)
                : $query->whereDoesntHave('services', $activeService);
        }

        if (array_key_exists('service_id', $filters)) {
            $serviceId = (int) $filters['service_id'];
            $query->whereHas('services', function ($query) use ($activeService, $serviceId): void {
                $query->where('services.id', $serviceId);
                $activeService($query);
            });
        }

        if (array_key_exists('service_expiring_days', $filters)) {
            $until = $now->copy()->addDays((int) $filters['service_expiring_days']);
            $query->whereHas('services', function ($query) use ($activeService, $until): void {
                $query->whereNotNull('service_user.expires_at')
                    ->where('service_user.expires_at', '<=', $until);
                $activeService($query);
            });
        }

        if (array_key_exists('grade_id', $filters)) {
            $gradeId = (int) $filters['grade_id'];
            $query->whereHas('activeUserGrade', fn ($query) => $query->where('user_grades.grade_id', $gradeId));
        }

        if (array_key_exists('location_id', $filters)) {
            $locationId = (int) $filters['location_id'];
            $query->whereHas('locations', fn ($query) => $query->where('locations.id', $locationId));
        }

        if (array_key_exists('training_group_id', $filters)) {
            $trainingGroupId = (int) $filters['training_group_id'];
            $query->whereHas('trainingGroups', fn ($query) => $query->where('training_groups.id', $trainingGroupId));
        }

        if (array_key_exists('document_expired', $filters)) {
            $expiredDocument = fn ($query) => $query
                ->where('user_documents.status', UserDocument::STATUS_ACTIVE)
                ->whereNotNull('user_documents.expires_at')
                ->whereDateIndexed('user_documents.expires_at', '<', $now->toDateString());

            (bool) (int) $filters['document_expired']
                ? $query->whereHas('documents', $expiredDocument)
                : $query->whereDoesntHave('documents', $expiredDocument);
        }
    }

    /**
     * @param  Builder<User>  $query
     */
    private function applyListSort($query, string $sort): void
    {
        match ($sort) {
            'created_at' => $query->orderBy('users.created_at')->orderBy('users.id'),
            '-created_at' => $query->orderByDesc('users.created_at')->orderByDesc('users.id'),
            'id' => $query->orderBy('users.id'),
            '-id' => $query->orderByDesc('users.id'),
            default => $query->orderBy('users.last_name')->orderBy('users.first_name'),
        };
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();
        $groupIds = $data['group_ids'] ?? [];
        $locationIds = $data['location_ids'] ?? [];
        $trainingGroupIds = $data['training_group_ids'] ?? [];
        $serviceAssignments = $this->serviceAssignments($data);
        unset($data['group_ids']);
        unset($data['training_group_ids']);
        unset($data['location_ids']);
        unset($data['service_ids']);
        unset($data['services']);

        if (array_key_exists('password', $data) && blank($data['password'])) {
            unset($data['password']);
        }

        $user = DB::transaction(function () use ($data, $groupIds, $locationIds, $trainingGroupIds, $serviceAssignments): User {
            $user = User::query()->create($data);
            $user->groups()->sync($groupIds);
            $user->locations()->sync($locationIds);
            $user->trainingGroups()->sync($trainingGroupIds);
            $this->attachServiceAssignments($user, $serviceAssignments);

            return $user;
        });

        if (filled($user->email) && $user->organization?->send_user_created_email) {
            DB::afterCommit(fn () => $this->sendAccountCreatedEmail($user));
        }

        return (new UserResource($this->loadUserForResponse($user, $request->user()?->organization_id, true)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Only sent when the organization enabled `send_user_created_email`. No
     * token is issued here: the link opens the forgot-password form, which
     * mails a regular reset link when the user asks for one.
     */
    private function sendAccountCreatedEmail(User $user): void
    {
        Mail::to($user->email)->queue(new PasswordSetupMail($user, null, isNewAccount: true));
    }

    public function show(User $user): UserResource
    {
        $this->abortIfUserIsNotVisible($user);

        return new UserResource($this->loadUserForResponse($user, request()->user()?->organization_id, true));
    }

    public function events(Request $request, User $user): AnonymousResourceCollection
    {
        $this->abortIfUserIsNotVisible($user);

        return EventOccurrenceResource::collection(
            $user->eventOccurrences()
                ->with(['event.category', 'event.serviceRequirements.service'])
                ->orderByDesc('start_datetime')
                ->paginate(Pagination::perPage($request, 15))
        );
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $this->abortIfUserIsNotVisible($user);

        $data = $request->validated();
        $groupIds = $data['group_ids'] ?? null;
        $locationIds = $data['location_ids'] ?? null;
        $trainingGroupIds = $data['training_group_ids'] ?? null;
        $hasServiceAssignments = array_key_exists('service_ids', $data) || array_key_exists('services', $data);
        $serviceAssignments = $this->serviceAssignments($data);
        unset($data['current_password']);
        unset($data['group_ids']);
        unset($data['training_group_ids']);
        unset($data['location_ids']);
        unset($data['service_ids']);
        unset($data['services']);

        if (array_key_exists('password', $data) && blank($data['password'])) {
            unset($data['password']);
        }

        $previousEmail = $user->email;

        DB::transaction(function () use ($user, $data, $groupIds, $locationIds, $trainingGroupIds, $hasServiceAssignments, $serviceAssignments): void {
            $user->update($data);

            if ($groupIds !== null) {
                $user->groups()->sync($groupIds);
            }

            if ($locationIds !== null) {
                $user->locations()->sync($locationIds);
            }

            if ($trainingGroupIds !== null) {
                $user->trainingGroups()->sync($trainingGroupIds);
            }

            if ($hasServiceAssignments) {
                $previous = $user->services()->get()->keyBy('id');
                $assignedIds = collect($serviceAssignments)->pluck('id');
                $this->detachMissingServiceAssignments($user, $assignedIds->all());
                $this->attachServiceAssignments($user, $serviceAssignments, $previous);
                $previous->except($assignedIds->all())->each(function (Service $service) use ($user): void {
                    $this->activityLogger->record(AuditLog::SERVICE_SUSPENDED, $user, $service, [], [
                        'service_id' => $service->id,
                    ]);
                });
            }
        });

        if (filled($previousEmail) && mb_strtolower((string) $previousEmail) !== mb_strtolower((string) $user->email)) {
            Mail::to($previousEmail)->queue(new EmailChangedMail($user, $previousEmail, (string) $user->email));
        }

        return new UserResource($this->loadUserForResponse($user, $request->user()?->organization_id, true));
    }

    public function syncServices(SyncUserServicesRequest $request, User $user): UserResource
    {
        $this->abortIfUserIsNotVisible($user);

        DB::transaction(function () use ($request, $user): void {
            $previous = $user->services()->get()->keyBy('id');
            $assignments = $this->serviceAssignments($request->validated());
            $assignedIds = collect($assignments)->pluck('id');
            $this->detachMissingServiceAssignments($user, $assignedIds->all());
            $this->attachServiceAssignments($user, $assignments, $previous);

            $previous->except($assignedIds->all())->each(function (Service $service) use ($user): void {
                $this->activityLogger->record(AuditLog::SERVICE_SUSPENDED, $user, $service, [], [
                    'service_id' => $service->id,
                ]);
            });
        });

        return new UserResource($this->loadUserForResponse($user, request()->user()?->organization_id, true));
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->abortIfUserIsNotVisible($user);

        if ($request->user()?->is($user)) {
            return response()->json([
                'message' => 'You cannot delete your own user account.',
            ], 422);
        }

        abort_if(PrivilegeGuard::targetExceedsActor($request->user(), $user), 403, 'You cannot delete a user with higher privileges than yours.');

        if ($error = $this->organizationAccess->deleteBlockedByManyToManyResponse(
            $user,
            ['groups', 'locations', 'services', 'eventOccurrences'],
        )) {
            return response()->json($error, 422);
        }

        $gdprRequest = GdprRequest::query()->create([
            'organization_id' => $user->organization_id, 'user_id' => $user->id, 'type' => 'erasure',
            'status' => 'pending', 'requested_by' => $request->user()->id,
        ]);
        $this->gdprErasureService->execute($gdprRequest, $user, $request->user());

        return response()->json(status: 204);
    }

    private function serviceAssignments(array $data): array
    {
        if (array_key_exists('services', $data)) {
            return collect($data['services'])
                ->map(fn (array $service): array => [
                    'id' => $service['id'],
                    'start_date' => $service['start_date'] ?? now()->toDateString(),
                ])
                ->all();
        }

        return collect($data['service_ids'] ?? [])
            ->map(fn (int $serviceId): array => [
                'id' => $serviceId,
                'start_date' => now()->toDateString(),
            ])
            ->all();
    }

    private function userRelationsForResponse(?int $organizationId, bool $includeServices = false): array
    {
        $relations = [
            'parent' => fn ($query) => $query->withoutGlobalScope(LocationAccessScope::class),
            'groups.rights' => fn ($query) => $this->organizationAccess->applyAvailableRightsFilter($query, $organizationId),
            'locations',
            'trainingGroups',
            'activeServices',
            'activeUserGrade.grade',
            'userGrades.grade',
        ];

        if ($includeServices) {
            $relations[] = 'services';
        }

        return $relations;
    }

    private function loadUserForResponse(User $user, ?int $organizationId, bool $includeServices = false): User
    {
        return $user->load($this->userRelationsForResponse($organizationId, $includeServices));
    }

    private function abortIfUserIsNotVisible(User $user): void
    {
        abort_unless($this->instructorScope->members(User::query(), request()->user())->whereKey($user->getKey())->exists(), 404);
    }

    private function attachServiceAssignments(User $user, array $assignments, mixed $previousServices = []): void
    {
        $previous = collect($previousServices)->keyBy('id');

        foreach ($assignments as $assignment) {
            $service = Service::query()->findOrFail($assignment['id']);
            $startDate = CarbonImmutable::parse($assignment['start_date'])->startOfDay();
            $startDateValue = $startDate->toDateString();
            $expiresAt = $this->serviceExpiresAt($service, $startDate);

            if ($previous->has($service->id)) {
                $previousPivot = $previous->get($service->id)->pivot;
                $user->services()->updateExistingPivot($service->id, [
                    'start_date' => $startDateValue,
                    'expires_at' => $expiresAt,
                ]);

                $previousStartDate = $previousPivot?->start_date === null
                    ? null
                    : CarbonImmutable::parse($previousPivot->start_date)->toDateString();

                if ($previousStartDate !== $startDateValue) {
                    $this->activityLogger->record(AuditLog::SERVICE_RENEWED, $user, $service, [], [
                        'service_id' => $service->id,
                        'start_date' => $startDateValue,
                    ]);
                }

                continue;
            }

            $pivotData = [
                'bill_number' => $this->documentSequences->nextBill((int) $user->organization_id),
                'status' => $this->serviceInitialStatus($service, $startDate),
                'start_date' => $startDateValue,
                'expires_at' => $expiresAt,
                'activated_at' => (float) $service->price > 0 ? null : now(),
            ];

            $user->services()->attach($service->id, $pivotData);

            DB::afterCommit(function () use ($user, $service, $startDate): void {
                NotificationRequested::dispatch(
                    $user->fresh(),
                    NotificationRequested::SERVICE_ACTIVATED,
                    "service.activated:{$user->id}:{$service->id}:{$startDate->toDateString()}",
                    ['service' => $service->name],
                );
            });

            $this->activityLogger->record(
                AuditLog::SERVICE_ASSIGNED,
                $user,
                $service,
                [],
                ['service_id' => $service->id, 'start_date' => $startDate->toDateString()],
            );
        }
    }

    private function detachMissingServiceAssignments(User $user, array $assignedIds): void
    {
        $query = $user->serviceAssignments();

        if ($assignedIds === []) {
            $query->delete();

            return;
        }

        $query->whereNotIn('service_id', $assignedIds)->delete();
    }

    public function activity(Request $request, User $user): AnonymousResourceCollection
    {
        $this->abortIfUserIsNotVisible($user);

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $activities = AuditLog::query()
            ->where('organization_id', $request->user()->organization_id)
            ->where('subject_user_id', $user->id)
            ->when($validated['type'] ?? null, fn ($query, $type) => $query->where('event_type', $type))
            ->when($validated['from'] ?? null, fn ($query, $from) => $query->whereDateIndexed('created_at', '>=', $from))
            ->when($validated['to'] ?? null, fn ($query, $to) => $query->whereDateIndexed('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15);

        return ActivityResource::collection($activities);
    }

    private function serviceExpiresAt(Service $service, CarbonImmutable $startDate): ?string
    {
        return match ($service->expiration_rule) {
            'none' => null,
            'fixed_date' => $service->fixed_expires_at?->toDateString(),
            default => $service->duration_days === null ? null : $startDate->addDays($service->duration_days)->toDateString(),
        };
    }

    private function serviceInitialStatus(Service $service, CarbonImmutable $startDate): string
    {
        if ((float) $service->price > 0) {
            return 'pending';
        }

        return $startDate->isFuture() ? 'reserved' : 'active';
    }
}
