<?php

namespace App\CheckIns\Http\Controllers\Api;

use App\CheckIns\Http\Requests\RecordAttendanceRequest;
use App\CheckIns\Services\OccurrenceAttendanceService;
use App\Events\Models\EventOccurrence;
use App\Users\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class OccurrenceAttendanceController extends Controller
{
    public function __construct(private readonly OccurrenceAttendanceService $attendance) {}

    #[OA\Get(
        path: '/event-occurrences/{occurrence}/roster',
        summary: 'Expected attendance roster for an occurrence',
        description: 'Existing participants, members who took part in the last N (config checkins.roster_recent_occurrences, default 8) occurrences of the same event and members of the event group, without duplicates. Each row carries the current grade, participant_status (null/registered/attended/no_show/cancelled), access_override (true when the participation was forced past the access checks: check-in/attendance override or forced add) and a check-in verdict (allowed/refused/requires_payment/document_expired/already_present) with missing_service_groups. Registered/no_show participants are allowed: their access was consumed at registration. Requires event_participants.manage or checkins.manage.',
        security: [['bearerAuth' => []]],
        tags: ['Check-ins'],
        parameters: [new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Roster.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'user', type: 'object', properties: [
                        new OA\Property(property: 'id', type: 'integer'),
                        new OA\Property(property: 'first_name', type: 'string'),
                        new OA\Property(property: 'last_name', type: 'string'),
                        new OA\Property(property: 'user_code', type: 'string', nullable: true),
                        new OA\Property(property: 'current_grade', type: 'object', nullable: true, properties: [
                            new OA\Property(property: 'id', type: 'integer'),
                            new OA\Property(property: 'name', type: 'string'),
                            new OA\Property(property: 'obtained_at', type: 'string', format: 'date'),
                        ]),
                    ]),
                    new OA\Property(property: 'participant_status', type: 'string', nullable: true, enum: ['registered', 'attended', 'no_show', 'cancelled']),
                    new OA\Property(property: 'verdict', type: 'string', enum: ['allowed', 'refused', 'requires_payment', 'document_expired', 'already_present']),
                    new OA\Property(property: 'access_allowed', type: 'boolean'),
                    new OA\Property(property: 'reason', type: 'string', nullable: true),
                    new OA\Property(property: 'missing_service_groups', type: 'array', items: new OA\Items(type: 'integer')),
                ])),
            ])),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function roster(Request $request, EventOccurrence $occurrence): JsonResponse
    {
        abort_unless((int) $occurrence->organization_id === (int) $request->user()->organization_id, 404);

        return response()->json([
            'success' => true,
            'data' => $this->attendance->roster($occurrence),
        ]);
    }

    #[OA\Post(
        path: '/event-occurrences/{occurrence}/attendance',
        summary: 'Record bulk attendance for an occurrence',
        description: 'attended: non-participants go through the rapid check-in flow (eligibility, access consumption, override); registered/no_show/cancelled participants become attended without consuming access again; already attended members are reported as already_present (idempotent). absent: registered/attended participants become no_show, without refund. allow_override (subset of attended) requires checkins.override, otherwise 403. Each member is processed in its own transaction, so a refusal does not undo the others. Requires event_participants.manage or checkins.manage.',
        security: [['bearerAuth' => []]],
        tags: ['Check-ins'],
        parameters: [new OA\PathParameter(name: 'occurrence', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['attended'], properties: [
            new OA\Property(property: 'attended', type: 'array', items: new OA\Items(type: 'integer')),
            new OA\Property(property: 'absent', type: 'array', items: new OA\Items(type: 'integer')),
            new OA\Property(property: 'allow_override', type: 'array', items: new OA\Items(type: 'integer')),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Per-member results.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'user_id', type: 'integer'),
                    new OA\Property(property: 'result', type: 'string', enum: ['attended', 'no_show', 'refused', 'already_present', 'skipped']),
                    new OA\Property(property: 'reason', type: 'string', nullable: true),
                    new OA\Property(property: 'missing_service_groups', type: 'array', items: new OA\Items(type: 'integer')),
                ])),
            ])),
            new OA\Response(response: 400, description: 'Occurrence cancelled.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, description: 'Unauthenticated.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Forbidden (including allow_override without checkins.override).', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not found.', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(RecordAttendanceRequest $request, EventOccurrence $occurrence): JsonResponse
    {
        abort_unless((int) $occurrence->organization_id === (int) $request->user()->organization_id, 404);

        if ($occurrence->status === 'cancelled') {
            return response()->json(['success' => false, 'message' => 'Event occurrence is cancelled.'], 400);
        }

        return response()->json([
            'success' => true,
            'data' => $this->attendance->record(
                $occurrence,
                $request->user(),
                $request->ids('attended'),
                $request->ids('absent'),
                $request->ids('allow_override'),
            ),
        ]);
    }
}
