<?php

namespace App\Events\Http\Controllers\Api;

use App\Users\Support\Pagination;
use App\Events\Http\Requests\CancelEventOccurrenceRequest;
use App\Events\Http\Resources\EventOccurrenceResource;
use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Events\Support\InstructorScope;
use App\Notifications\Events\NotificationRequested;
use App\Users\Http\Controllers\Controller;
use App\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

class EventOccurrenceController extends Controller
{
    #[OA\Get(
        path: '/event-occurrences',
        summary: 'List all event occurrences',
        description: 'Returns paginated occurrences across all events for calendar views with date/status/category/instructor filters. Each occurrence embeds event.instructor ({id, name}).',
        security: [['bearerAuth' => []]],
        tags: ['Event Occurrences'],
        parameters: [
            new OA\QueryParameter(name: 'date_from', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\QueryParameter(name: 'date_to', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\QueryParameter(name: 'status', required: false, schema: new OA\Schema(type: 'string', enum: ['scheduled', 'cancelled', 'completed'])),
            new OA\QueryParameter(name: 'category_id', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'instructor_id', required: false, description: 'Only occurrences of events taught by this instructor (user id).', schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'training_group_id', required: false, description: 'Only occurrences of events addressing any of these training groups (one ID or comma-separated IDs).', schema: new OA\Schema(type: 'string'), example: '2,3'),
            new OA\QueryParameter(name: 'mine', required: false, description: 'When true, only occurrences of events where the authenticated user is the instructor (overrides instructor_id).', schema: new OA\Schema(type: 'boolean')),
            new OA\QueryParameter(name: 'per_page', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'page', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Occurrences list.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/EventOccurrence'))])),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function all(Request $request, InstructorScope $scope): AnonymousResourceCollection
    {
        $occurrences = $scope->occurrences(EventOccurrence::query(), $request->user())
            ->with(['event.category', 'event.serviceRequirements.service', 'event.instructor', 'event.trainingGroups'])
            ->withCount('participants')
            ->when(Event::instructorFilterFrom($request), fn ($query, int $instructorId) => $query->whereHas('event', fn ($eventQuery) => $eventQuery->forInstructor($instructorId)))
            ->when(Event::trainingGroupFilterFrom($request), fn ($query, array $groupIds) => $query->whereHas('event', fn ($eventQuery) => $eventQuery->forTrainingGroups($groupIds)))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('category_id'), fn ($query) => $query->whereHas('event', fn ($eventQuery) => $eventQuery->where('category_id', $request->integer('category_id'))))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDateIndexed('occurrence_date', '>=', $request->date('date_from')->toDateString()))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDateIndexed('occurrence_date', '<=', $request->date('date_to')->toDateString()))
            ->orderBy('start_datetime')
            ->paginate(Pagination::perPage($request, 200, 500));

        return EventOccurrenceResource::collection($occurrences);
    }

    #[OA\Get(
        path: '/events/{event}/occurrences',
        summary: 'List event occurrences',
        description: 'Returns paginated occurrences for an event with date/status filters and participant counts.',
        security: [['bearerAuth' => []]],
        tags: ['Event Occurrences'],
        parameters: [
            new OA\PathParameter(name: 'event', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'date_from', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\QueryParameter(name: 'date_to', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\QueryParameter(name: 'status', required: false, schema: new OA\Schema(type: 'string', enum: ['scheduled', 'cancelled', 'completed'])),
            new OA\QueryParameter(name: 'event_id', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'sort', required: false, schema: new OA\Schema(type: 'string', example: 'start_datetime')),
            new OA\QueryParameter(name: 'per_page', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'page', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Occurrences list.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/EventOccurrence'))])),
            new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(ref: '#/components/schemas/StandardSuccessResponse')),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(Request $request, Event $event): AnonymousResourceCollection
    {
        $occurrences = $event->occurrences()
            ->with(['event.category', 'event.serviceRequirements.service'])
            ->withCount('participants')
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('event_id'), fn ($query) => $query->where('event_id', $request->integer('event_id')))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDateIndexed('occurrence_date', '>=', $request->date('date_from')->toDateString()))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDateIndexed('occurrence_date', '<=', $request->date('date_to')->toDateString()))
            ->orderBy('start_datetime')
            ->paginate(Pagination::perPage($request, 15));

        return EventOccurrenceResource::collection($occurrences);
    }

    #[OA\Get(
        path: '/event-occurrences/{occurrence}',
        summary: 'Show event occurrence',
        description: 'Returns details for a concrete event occurrence including participant counts and available places.',
        security: [['bearerAuth' => []]],
        tags: ['Event Occurrences'],
        parameters: [new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Occurrence details.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EventOccurrence')])),
            new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(ref: '#/components/schemas/StandardSuccessResponse')),
            new OA\Response(response: 400, description: 'Bad request.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(EventOccurrence $occurrence): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Event occurrence retrieved successfully.',
            'data' => new EventOccurrenceResource($occurrence->load(['event.category', 'event.serviceRequirements.service', 'event.trainingGroups'])->loadCount('participants')),
        ]);
    }

    #[OA\Patch(
        path: '/event-occurrences/{occurrence}/cancel',
        summary: 'Cancel event occurrence',
        description: 'Cancels a single event occurrence and notifies its registered/attended participants. The optional reason (max 500) is stored as cancellation_reason and included, with the occurrence date and time, in the occurrence.cancelled notification.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true)])),
        tags: ['Event Occurrences'],
        parameters: [new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Occurrence cancelled.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EventOccurrence')])),
            new OA\Response(response: 400, description: 'Occurrence already cancelled or completed.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function cancel(CancelEventOccurrenceRequest $request, EventOccurrence $occurrence): JsonResponse
    {
        abort_unless((int) $occurrence->organization_id === (int) $request->user()->organization_id, 404);

        if (in_array($occurrence->status, ['cancelled', 'completed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Event occurrence is already cancelled or completed.',
            ], 400);
        }

        $reason = $request->reason();

        DB::transaction(function () use ($occurrence, $reason): void {
            $occurrence->update(['status' => 'cancelled', 'cancellation_reason' => $reason]);

            $occurrenceId = $occurrence->id;
            $start = Carbon::parse($occurrence->start_datetime);
            $payload = [
                'event' => $occurrence->event?->title ?? (string) $occurrence->event_id,
                'date' => $start->format('d.m.Y'),
                'time' => $start->format('H:i'),
                'reason' => $reason ?? '',
            ];
            $version = $occurrence->updated_at->getTimestamp();
            $type = NotificationRequested::OCCURRENCE_CANCELLED;

            DB::afterCommit(function () use ($occurrenceId, $payload, $version, $type): void {
                EventOccurrence::withoutGlobalScopes()->find($occurrenceId)
                    ?->activeParticipants()
                    ->get()
                    ->each(fn (User $user) => NotificationRequested::dispatch(
                        $user, $type, "{$type}:{$occurrenceId}:{$version}", $payload
                    ));
            });
        });

        return response()->json([
            'success' => true,
            'message' => 'Event occurrence cancelled successfully.',
            'data' => new EventOccurrenceResource($occurrence->refresh()->load(['event.category', 'event.serviceRequirements.service', 'event.trainingGroups'])->loadCount('participants')),
        ]);
    }
}
