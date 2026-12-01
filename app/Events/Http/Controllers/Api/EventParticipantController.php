<?php

namespace App\Events\Http\Controllers\Api;

use App\Users\Support\Pagination;
use App\Events\Http\Requests\AddEventParticipantRequest;
use App\Events\Http\Requests\BulkAddEventParticipantsRequest;
use App\Events\Http\Requests\UpdateEventParticipantRequest;
use App\Events\Http\Resources\EventEligibleParticipantResource;
use App\Events\Http\Resources\EventParticipantResource;
use App\Events\Models\EventOccurrence;
use App\Events\Models\EventParticipant;
use App\Events\Services\EventEligibilityService;
use App\Events\Services\EventParticipantInvoiceService;
use App\Events\Services\EventParticipantService;
use App\Events\Services\OccurrenceAttendancePdfService;
use App\Service\Services\ServiceLifecycleService;
use App\Users\Http\Controllers\Controller;
use App\Users\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;

class EventParticipantController extends Controller
{
    public function __construct(
        private readonly EventParticipantService $participants,
        private readonly ServiceLifecycleService $serviceLifecycle,
        private readonly EventEligibilityService $eligibility,
        private readonly EventParticipantInvoiceService $invoices,
    )
    {
    }

    #[OA\Get(
        path: '/event-occurrences/{occurrence}/participants',
        summary: 'List occurrence participants',
        description: 'Returns paginated users registered for a concrete event occurrence.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [
            new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'per_page', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'page', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'sort', required: false, schema: new OA\Schema(type: 'string', example: 'last_name')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Participants list.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/EventParticipant'))])),
            new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(ref: '#/components/schemas/StandardSuccessResponse')),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(EventOccurrence $occurrence): AnonymousResourceCollection
    {
        $participants = $occurrence->participants()->orderBy('last_name')->orderBy('first_name')->paginate(Pagination::perPage(default: 15));
        $this->loadPayments($participants->getCollection());

        return EventParticipantResource::collection($participants);
    }

    public function downloadPdf(Request $request, EventOccurrence $occurrence, OccurrenceAttendancePdfService $pdf): Response
    {
        abort_unless((int) $occurrence->organization_id === (int) $request->user()->organization_id, 404);

        return $pdf->download($occurrence);
    }

    #[OA\Get(
        path: '/event-occurrences/{occurrence}/eligible-participants',
        summary: 'List users eligible for quick add',
        description: 'Returns users that can be added to a concrete event occurrence: visible in the current organization, not already participants, matching the active-service requirement when the event requires one, and members of the event\'s training groups when it addresses any. With `include_ineligible=1`, users that do not satisfy the service requirement or are outside the training groups are returned too. Every item carries `eligible` (services satisfied and, when the event addresses training groups, member of one of them), `missing_service_groups` (indices of the unmet event `service_groups`; empty when the services are satisfied or when the event only requires any active service) and `in_training_group`. Ineligible users can be added only with `force: true`, which needs `checkins.override`. Members of the event\'s training groups come first; with `training_group_only=1` only they are returned (no effect when the event addresses no training group).',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [
            new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'search', required: false, schema: new OA\Schema(type: 'string')),
            new OA\QueryParameter(name: 'include_ineligible', required: false, description: 'When true, also returns users missing the required services or outside the event training groups (marked `eligible: false`).', schema: new OA\Schema(type: 'boolean')),
            new OA\QueryParameter(name: 'training_group_only', required: false, description: 'When true and the event addresses training groups, only their members are returned.', schema: new OA\Schema(type: 'boolean')),
            new OA\QueryParameter(name: 'per_page', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'page', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Eligible users list.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/EventEligibleParticipant'))])),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function eligible(Request $request, EventOccurrence $occurrence): AnonymousResourceCollection
    {
        $occurrence->load('event.serviceRequirements.service');
        $event = $occurrence->event;
        $serviceGroups = $event?->serviceGroupIds() ?? [];
        $includeIneligible = $request->boolean('include_ineligible');
        $trainingGroupMembers = DB::table('training_group_user')
            ->join('event_training_group', 'event_training_group.training_group_id', '=', 'training_group_user.training_group_id')
            ->where('event_training_group.event_id', $event?->id ?? 0)
            ->select('training_group_user.user_id');
        $eventHasTrainingGroups = $event !== null && DB::table('event_training_group')->where('event_id', $event->id)->exists();

        $users = User::query()
            ->with('activeServices')
            ->when($eventHasTrainingGroups && ($request->boolean('training_group_only') || ! $includeIneligible), fn ($query) => $query->whereIn('users.id', $trainingGroupMembers))
            ->whereDoesntHave('eventOccurrences', fn ($query) => $query->whereKey($occurrence->id))
            ->when(! $includeIneligible && $event?->requires_active_service, function ($query) use ($serviceGroups): void {
                if ($serviceGroups === []) {
                    $query->whereHas('activeServices');

                    return;
                }

                // AND between groups, OR inside a group.
                foreach ($serviceGroups as $serviceIds) {
                    $query->whereHas('activeServices', fn ($query) => $query->whereIn('services.id', $serviceIds));
                }
            })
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
            ->when($eventHasTrainingGroups, fn ($query) => $query->orderByRaw(
                'case when users.id in ('.$trainingGroupMembers->toSql().') then 0 else 1 end',
                $trainingGroupMembers->getBindings(),
            ))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(Pagination::perPage($request, 15));

        $memberIds = $eventHasTrainingGroups
            ? (clone $trainingGroupMembers)->whereIn('training_group_user.user_id', $users->getCollection()->pluck('id'))->pluck('user_id')->map(fn ($id): int => (int) $id)->flip()
            : collect();

        $users->through(function (User $user) use ($event, $memberIds, $eventHasTrainingGroups): EventEligibleParticipantResource {
            $verdict = $event === null
                ? ['eligible' => true, 'missing_service_groups' => []]
                : $this->eligibility->evaluateWithLoadedServices($user, $event);
            $inTrainingGroup = $memberIds->has($user->id);
            // Outside the event's training groups = not eligible (can still be forced).
            $eligible = $verdict['eligible'] && (! $eventHasTrainingGroups || $inTrainingGroup);

            return new EventEligibleParticipantResource($user, $eligible, $verdict['missing_service_groups'], $inTrainingGroup);
        });

        return EventEligibleParticipantResource::collection($users);
    }

    #[OA\Post(
        path: '/event-occurrences/{occurrence}/participants',
        summary: 'Add occurrence participant',
        description: 'Adds a user to an occurrence after duplicate, capacity, and active-service eligibility checks. The user must satisfy every required service group of the event (any one service per group). One access is consumed atomically per group (unlimited services in a group consume nothing). A 403 missing_required_service response lists the unmet group indices in `missing_service_groups`. When the event addresses training groups the user must be a member of one of them, otherwise 403 reason=not_in_training_group; both 403 responses carry `not_in_training_group` (bool) so a client can report both problems at once. With `force: true` (requires `checkins.override`, otherwise 403 reason=override_not_allowed) the user is added anyway and the response has `forced: true`; a user missing required services consumes no access and is marked `access_override: true`, while a user forced only past the training-group check consumes accesses normally. Duplicate and capacity checks still block a forced add. The response always includes a `requires_payment` flag mirroring the parent event; it is informational only and never blocks the addition.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AddEventParticipantRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Success.', content: new OA\JsonContent(ref: '#/components/schemas/StandardSuccessResponse')),
            new OA\Response(response: 201, description: 'Participant added.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EventParticipant'), new OA\Property(property: 'requires_payment', type: 'boolean', example: false), new OA\Property(property: 'forced', type: 'boolean', example: false, description: 'True when the user lacked required services or training-group membership and was added through `force`.')])),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden, missing_required_service (with missing_service_groups), not_in_training_group, or override_not_allowed when `force` is sent without `checkins.override`.', content: new OA\JsonContent(ref: '#/components/schemas/MissingRequiredServiceResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(AddEventParticipantRequest $request, EventOccurrence $occurrence): JsonResponse
    {
        $data = $request->validated();
        $force = (bool) ($data['force'] ?? false);

        if ($force && ! $request->user()->hasRight('checkins.override')) {
            return $this->overrideNotAllowed();
        }

        $user = User::query()->findOrFail($data['user_id']);
        $occurrence->load('event.serviceRequirements.service');

        $result = $this->participants->evaluate($user, $occurrence, $force);

        if (! $result->ok) {
            return match ($result->reason) {
                'already_registered' => $this->error('User is already registered for this occurrence.', 422),
                'missing_required_service' => $this->error('User does not have the required active service.', 403, [
                    'reason' => 'missing_required_service',
                    'missing_service_groups' => $result->missingServiceGroups,
                    'not_in_training_group' => $result->notInTrainingGroup,
                ]),
                'not_in_training_group' => $this->error('User is not a member of the event training groups.', 403, [
                    'reason' => 'not_in_training_group',
                    'missing_service_groups' => [],
                    'not_in_training_group' => true,
                ]),
                default => $this->error('Event occurrence has reached the maximum number of participants.', 400),
            };
        }

        DB::transaction(function () use ($occurrence, $user, $data, $result): void {
            // Forcing past missing services is an exception, like a check-in override: no access
            // is consumed. Forcing only past the training-group check consumes normally.
            if (! $result->skipsServiceAccess()) {
                $this->serviceLifecycle->consumeEventAccess($user, $occurrence->event);
            }
            $occurrence->participants()->attach($user->id, [
                'status' => $data['status'] ?? 'registered',
                'registered_at' => $data['registered_at'] ?? now(),
                'notes' => $data['notes'] ?? null,
                'access_override' => $result->skipsServiceAccess(),
            ]);
        });

        $participant = $occurrence->participants()->whereKey($user->id)->firstOrFail();

        return response()->json([
            'success' => true,
            'message' => 'Participant added successfully.',
            'data' => new EventParticipantResource($participant),
            'requires_payment' => $result->requiresPayment,
            'forced' => $result->forced,
        ], 201);
    }

    #[OA\Post(
        path: '/event-occurrences/{occurrence}/participants/bulk',
        summary: 'Add multiple occurrence participants',
        description: 'Adds multiple users to an occurrence after duplicate, capacity, and active-service eligibility checks. Each user must satisfy every required service group; one access is consumed per group per user. When the event addresses training groups each user must also be a member of one of them. Without force, ineligible users give 403 with reason `missing_required_service` (if any user lacks services) or `not_in_training_group`, plus `missing_service_user_ids` and `not_in_training_group_user_ids`. The operation on the target occurrence is atomic. With `force: true` (requires `checkins.override`, otherwise 403 reason=override_not_allowed) ineligible users are added anyway on the target occurrence only and are listed in `forced_user_ids`; those missing required services consume no access and are marked `access_override: true`, those forced only past the training-group check consume normally, as do eligible users. Duplicate and capacity checks still block. The response always includes a `requires_payment` flag mirroring the parent event; it is informational only and never blocks the addition. When `apply_to_future_occurrences` is true, the same users are also mirrored (best effort, never forced) onto the sibling scheduled future occurrences (today or later) of the same event; per-occurrence/per-user failures there (already registered, missing required service, not in the event training groups, full capacity, no service access to consume) are reported in `future_occurrences_updated` instead of failing the whole request.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BulkAddEventParticipantsRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Participants added.', content: new OA\JsonContent(ref: '#/components/schemas/BulkAddEventParticipantsResponse')),
            new OA\Response(response: 400, description: 'Not enough available places for the selected active participant status.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden, one of the selected users is not eligible for the active-service requirement or is outside the event training groups (without force; reason missing_required_service / not_in_training_group with missing_service_user_ids and not_in_training_group_user_ids), or override_not_allowed when `force` is sent without `checkins.override`.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error or one of the selected users is already registered for this occurrence.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function bulkStore(BulkAddEventParticipantsRequest $request, EventOccurrence $occurrence): JsonResponse
    {
        $data = $request->validated();
        $userIds = $data['user_ids'];
        $status = $data['status'] ?? 'registered';
        $force = (bool) ($data['force'] ?? false);

        if ($force && ! $request->user()->hasRight('checkins.override')) {
            return $this->overrideNotAllowed();
        }

        $occurrence->load('event.serviceRequirements.service');

        if ($this->participants->isAlreadyRegistered($occurrence, $userIds)) {
            return $this->error('One or more users are already registered for this occurrence.', 422);
        }

        $users = User::query()->whereKey($userIds)->get();

        if ($users->count() !== count($userIds)) {
            return $this->error('One or more users were not found.', 404);
        }

        $forcedUserIds = [];
        $accessOverrideUserIds = [];
        $missingServiceUserIds = [];
        $notInTrainingGroupUserIds = [];
        $evaluation = $this->participants->evaluateUsers($users->modelKeys(), $occurrence);
        foreach ($users as $user) {
            $missingServices = ! $evaluation[(int) $user->id]['eligible'];
            $notInTrainingGroup = ! $evaluation[(int) $user->id]['in_training_groups'];

            if ($missingServices) {
                $missingServiceUserIds[] = (int) $user->id;
                $accessOverrideUserIds[] = (int) $user->id;
            }
            if ($notInTrainingGroup) {
                $notInTrainingGroupUserIds[] = (int) $user->id;
            }
            if ($missingServices || $notInTrainingGroup) {
                $forcedUserIds[] = (int) $user->id;
            }
        }

        if (! $force && $forcedUserIds !== []) {
            return $missingServiceUserIds !== []
                ? $this->error('One or more users do not have the required active service.', 403, [
                    'reason' => 'missing_required_service',
                    'missing_service_user_ids' => $missingServiceUserIds,
                    'not_in_training_group_user_ids' => $notInTrainingGroupUserIds,
                ])
                : $this->error('One or more users are not members of the event training groups.', 403, [
                    'reason' => 'not_in_training_group',
                    'missing_service_user_ids' => [],
                    'not_in_training_group_user_ids' => $notInTrainingGroupUserIds,
                ]);
        }

        $activeStatuses = ['registered', 'attended'];
        if (in_array($status, $activeStatuses, true) && ! $this->participants->hasAvailableCapacity($occurrence, count($userIds))) {
            return $this->error('Event occurrence does not have enough available places.', 400);
        }

        $requiresPayment = $this->participants->requiresPayment($occurrence);

        DB::transaction(function () use ($occurrence, $userIds, $users, $data, $status, $accessOverrideUserIds): void {
            $attributes = [];
            foreach ($userIds as $userId) {
                $isForced = in_array((int) $userId, $accessOverrideUserIds, true);
                $user = $users->firstWhere('id', $userId);
                // Users forced past missing services are an exception, like a check-in override:
                // no access is consumed. Users forced only past the training-group check consume.
                if ($user !== null && ! $isForced) {
                    $this->serviceLifecycle->consumeEventAccess($user, $occurrence->event);
                }
                $attributes[$userId] = [
                    'status' => $status,
                    'registered_at' => $data['registered_at'] ?? now(),
                    'notes' => $data['notes'] ?? null,
                    'access_override' => $isForced,
                ];
            }

            $occurrence->participants()->attach($attributes);
        });

        $participants = $occurrence->participants()->whereKey($userIds)->orderBy('last_name')->orderBy('first_name')->get();

        $response = [
            'success' => true,
            'message' => 'Participants added successfully.',
            'data' => EventParticipantResource::collection($participants),
            'requires_payment' => $requiresPayment,
            'forced_user_ids' => $forcedUserIds,
        ];

        if ($data['apply_to_future_occurrences'] ?? false) {
            $response['future_occurrences_updated'] = $this->applyToFutureOccurrences($occurrence, $users, $status, $data);
        }

        return response()->json($response, 201);
    }

    /**
     * Best-effort mirror of a bulk add onto the sibling future occurrences of
     * the same event (same recurring series). Unlike the primary target
     * occurrence handled above, a failure for one user or one occurrence
     * (already registered, no capacity, missing required service, or no
     * available service access to consume) never aborts the whole operation;
     * it is only reported back per occurrence so the caller can show a
     * summary such as "added to N future occurrences, M skipped".
     *
     * "Future" means scheduled occurrences of the same event with
     * `occurrence_date` today or later (today inclusive, matching
     * `EventOccurrenceGeneratorService::regenerateFutureOpenOccurrences`),
     * excluding the occurrence explicitly targeted by this request and
     * excluding cancelled/completed occurrences.
     *
     * @param \Illuminate\Support\Collection<int, User> $users
     * @return array<int, array{occurrence_id: int, occurrence_date: string, added_user_ids: array<int, int>, skipped: array<int, array{user_id: int, reason: string}>}>
     */
    private function applyToFutureOccurrences(EventOccurrence $occurrence, \Illuminate\Support\Collection $users, string $status, array $data): array
    {
        $activeStatuses = ['registered', 'attended'];

        $futureOccurrences = $occurrence->event->occurrences()
            ->where('id', '!=', $occurrence->id)
            ->where('status', 'scheduled')
            ->whereDateIndexed('occurrence_date', '>=', now()->toDateString())
            ->orderBy('occurrence_date')
            ->get();

        $summary = [];
        $userIds = $users->modelKeys();
        // One batch evaluation for the whole series (same event); users whose service access
        // was consumed are re-evaluated before the next occurrence, as the per-user checks
        // did before (PERF-001).
        $evaluation = $futureOccurrences->isEmpty() ? [] : $this->participants->evaluateUsers($userIds, $occurrence);
        $consumedUserIds = [];
        $consumes = (bool) $occurrence->event->requires_active_service;
        $maxParticipants = $occurrence->event->max_participants;

        foreach ($futureOccurrences as $futureOccurrence) {
            $addedUserIds = [];
            $skipped = [];

            if ($consumedUserIds !== []) {
                $evaluation = array_replace($evaluation, $this->participants->evaluateUsers($consumedUserIds, $futureOccurrence));
                $consumedUserIds = [];
            }

            $registered = $futureOccurrence->participants()->whereKey($userIds)->pluck('users.id')
                ->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
            $availablePlaces = $maxParticipants === null || ! in_array($status, $activeStatuses, true)
                ? null
                : $maxParticipants - $futureOccurrence->activeParticipants()->count();

            foreach ($users as $user) {
                $result = $evaluation[(int) $user->id];

                if (isset($registered[(int) $user->id])) {
                    $skipped[] = ['user_id' => $user->id, 'reason' => 'already_registered'];
                    continue;
                }

                if (! $result['eligible']) {
                    $skipped[] = [
                        'user_id' => $user->id,
                        'reason' => 'missing_required_service',
                        'missing_service_groups' => $result['missing_service_groups'],
                    ];
                    continue;
                }

                if (! $result['in_training_groups']) {
                    $skipped[] = ['user_id' => $user->id, 'reason' => 'not_in_training_group'];
                    continue;
                }

                if ($availablePlaces !== null && $availablePlaces < 1) {
                    $skipped[] = ['user_id' => $user->id, 'reason' => 'capacity_full'];
                    continue;
                }

                try {
                    DB::transaction(function () use ($futureOccurrence, $user, $status, $data): void {
                        $this->serviceLifecycle->consumeEventAccess($user, $futureOccurrence->event);
                        $futureOccurrence->participants()->attach($user->id, [
                            'status' => $status,
                            'registered_at' => $data['registered_at'] ?? now(),
                            'notes' => $data['notes'] ?? null,
                        ]);
                    });
                } catch (\Illuminate\Validation\ValidationException) {
                    $skipped[] = ['user_id' => $user->id, 'reason' => 'service_access_unavailable'];
                    continue;
                }

                $addedUserIds[] = $user->id;
                if ($availablePlaces !== null) {
                    $availablePlaces--;
                }
                if ($consumes) {
                    $consumedUserIds[] = (int) $user->id;
                }
            }

            $summary[] = [
                'occurrence_id' => $futureOccurrence->id,
                'occurrence_date' => $futureOccurrence->occurrence_date->toDateString(),
                'added_user_ids' => $addedUserIds,
                'skipped' => $skipped,
            ];
        }

        return $summary;
    }

    #[OA\Patch(
        path: '/event-occurrences/{occurrence}/participants/{user}',
        summary: 'Update occurrence participant',
        description: 'Updates the participant pivot data for a concrete event occurrence.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [
            new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\PathParameter(name: 'user', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateEventParticipantRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Participant updated.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EventParticipant')])),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden, or missing_required_service (with missing_service_groups).', content: new OA\JsonContent(ref: '#/components/schemas/MissingRequiredServiceResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(UpdateEventParticipantRequest $request, EventOccurrence $occurrence, User $user): JsonResponse
    {
        $participant = $occurrence->participants()->whereKey($user->id)->first();

        if (! $participant) {
            return $this->error('Participant not found for this occurrence.', 404);
        }

        $data = $request->validated();
        $currentStatus = $participant->pivot->status;
        $nextStatus = $data['status'] ?? $currentStatus;
        $activeStatuses = ['registered', 'attended'];
        $isActivatingParticipant = ! in_array($currentStatus, $activeStatuses, true)
            && in_array($nextStatus, $activeStatuses, true);

        if ($isActivatingParticipant) {
            $occurrence->load('event.serviceRequirements.service');

            if (! $this->participants->isEligible($user, $occurrence)) {
                return $this->error('User does not have the required active service.', 403, [
                    'reason' => 'missing_required_service',
                    'missing_service_groups' => $this->participants->missingServiceGroups($user, $occurrence),
                ]);
            }

            if (! $this->participants->hasAvailableCapacity($occurrence)) {
                return $this->error('Event occurrence has reached the maximum number of participants.', 400);
            }
        }

        $attributes = [];
        foreach (['status', 'registered_at', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }

        $occurrence->participants()->updateExistingPivot($user->id, $attributes);

        $participant = $occurrence->participants()->whereKey($user->id)->firstOrFail();

        return response()->json([
            'success' => true,
            'message' => 'Participant updated successfully.',
            'data' => new EventParticipantResource($participant),
        ]);
    }

    #[OA\Delete(
        path: '/event-occurrences/{occurrence}/participants/{user}',
        summary: 'Remove occurrence participant',
        description: 'Removes a user from the participant list for a concrete event occurrence.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [
            new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\PathParameter(name: 'user', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Participant removed.', content: new OA\JsonContent(ref: '#/components/schemas/StandardSuccessResponse')),
            new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(ref: '#/components/schemas/StandardSuccessResponse')),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(EventOccurrence $occurrence, User $user): JsonResponse
    {
        if (! $occurrence->participants()->whereKey($user->id)->exists()) {
            return $this->error('Participant not found for this occurrence.', 404);
        }

        $occurrence->participants()->detach($user->id);

        return response()->json([
            'success' => true,
            'message' => 'Participant removed successfully.',
            'data' => null,
        ]);
    }

    #[OA\Post(
        path: '/event-occurrences/{occurrence}/participants/{user}/invoice',
        summary: 'Generate participant invoice',
        description: 'Issues (idempotently) an invoice number from the organization invoice sequence for a participation in a paid event (requires_payment + payment_amount > 0). Repeated calls return the same number. Amount = event payment_amount, currency = event payment_type.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [
            new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\PathParameter(name: 'user', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Invoice number assigned (or already present).', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EventParticipant')])),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Occurrence (other organization) or participant not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'reason=event_not_payable (event without requires_payment/payment_amount) or reason=participant_cancelled.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function generateInvoice(Request $request, EventOccurrence $occurrence, User $user): JsonResponse
    {
        $participant = $this->participantOrFail($request, $occurrence, $user);
        $occurrence->loadMissing('event');

        if (! EventParticipantInvoiceService::isPayable($occurrence->event)) {
            return $this->error('Event does not require payment; no invoice can be issued.', 422, ['reason' => 'event_not_payable']);
        }
        if (blank($participant->invoice_number) && $participant->status === 'cancelled') {
            return $this->error('Cancelled participations cannot be invoiced.', 422, ['reason' => 'participant_cancelled']);
        }

        $this->invoices->generate($participant);

        $member = $occurrence->participants()->whereKey($user->id)->firstOrFail();
        $this->loadPayments(new EloquentCollection([$member]));

        return response()->json([
            'success' => true,
            'message' => 'Invoice generated successfully.',
            'data' => new EventParticipantResource($member),
        ]);
    }

    #[OA\Get(
        path: '/event-occurrences/{occurrence}/participants/{user}/invoice/{format}',
        summary: 'Download participant invoice',
        description: 'Downloads the participant invoice as PDF (default) or UBL e-Factura XML. 404 when no invoice number was generated.',
        security: [['bearerAuth' => []]],
        tags: ['Event Participants'],
        parameters: [
            new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\PathParameter(name: 'user', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\PathParameter(name: 'format', required: true, description: 'Optional in practice; omitted = pdf.', schema: new OA\Schema(type: 'string', enum: ['pdf', 'xml'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Invoice document.', content: [new OA\MediaType(mediaType: 'application/pdf'), new OA\MediaType(mediaType: 'application/xml')]),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found or no invoice generated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function invoice(Request $request, EventOccurrence $occurrence, User $user, string $format = 'pdf'): Response
    {
        $participant = $this->participantOrFail($request, $occurrence, $user);
        abort_if(blank($participant->invoice_number), 404);

        return $format === 'xml'
            ? $this->invoices->xmlDownload($participant)
            : $this->invoices->download($participant);
    }

    private function participantOrFail(Request $request, EventOccurrence $occurrence, User $user): EventParticipant
    {
        abort_unless((int) $occurrence->organization_id === (int) $request->user()->organization_id, 404);

        return EventParticipant::query()
            ->where('event_occurrence_id', $occurrence->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }

    /**
     * Eager-load payments on the pivots of a participant (User) collection.
     */
    private function loadPayments(\Illuminate\Support\Collection $members): void
    {
        $pivots = $members->pluck('pivot')->filter();
        if ($pivots->isNotEmpty()) {
            (new EloquentCollection($pivots->all()))->load('payments');
        }
    }

    private function overrideNotAllowed(): JsonResponse
    {
        return $this->error('Forcing participants requires the checkins.override right.', 403, [
            'reason' => 'override_not_allowed',
        ]);
    }

    /**
     * @param array<string, mixed> $extra additional top-level keys (e.g. `reason`, `missing_service_groups`)
     */
    private function error(string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => [],
            ...$extra,
        ], $status);
    }
}
