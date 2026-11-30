<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Event',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'category_id', type: 'integer', nullable: true, example: 3),
        new OA\Property(property: 'location_id', type: 'integer', nullable: true, example: 4),
        new OA\Property(property: 'instructor_id', type: 'integer', nullable: true, example: 12),
        new OA\Property(property: 'category', ref: '#/components/schemas/EventCategory', nullable: true),
        new OA\Property(property: 'title', type: 'string', example: 'Yoga Class'),
        new OA\Property(property: 'description', type: 'string', nullable: true, example: 'Weekly yoga session.'),
        new OA\Property(property: 'location_text', type: 'string', nullable: true, example: 'Room A', description: 'Free-text fallback location label, used for ad-hoc events without a structured location_id.'),
        new OA\Property(
            property: 'location',
            nullable: true,
            description: 'Resolved location_id relation. Null when location_id is not set.',
            properties: [new OA\Property(property: 'id', type: 'integer', example: 4), new OA\Property(property: 'name', type: 'string', example: 'Sala Centrala')],
            type: 'object',
        ),
        new OA\Property(
            property: 'instructor',
            nullable: true,
            description: 'Resolved instructor_id relation (minimal fields only). Null when instructor_id is not set.',
            properties: [new OA\Property(property: 'id', type: 'integer', example: 12), new OA\Property(property: 'name', type: 'string', example: 'Ion Popescu')],
            type: 'object',
        ),
        new OA\Property(
            property: 'training_groups',
            type: 'array',
            description: 'Training groups (audience) the event addresses, ordered by sort_order then name. Present when eager loaded.',
            items: new OA\Items(ref: '#/components/schemas/TrainingGroupSummary'),
        ),
        new OA\Property(property: 'start_time', type: 'string', example: '10:00'),
        new OA\Property(property: 'end_time', type: 'string', example: '11:00'),
        new OA\Property(property: 'recurrence_type', type: 'string', enum: ['once', 'weekly', 'monthly'], example: 'weekly'),
        new OA\Property(property: 'recurrence_days', type: 'array', nullable: true, items: new OA\Items(type: 'string'), example: ['monday', 'wednesday']),
        new OA\Property(property: 'monthly_day', type: 'integer', nullable: true, example: 15),
        new OA\Property(property: 'start_date', type: 'string', format: 'date', example: '2026-06-01'),
        new OA\Property(property: 'end_date', type: 'string', format: 'date', nullable: true, example: '2026-12-31'),
        new OA\Property(property: 'requires_active_service', type: 'boolean', example: true),
        new OA\Property(
            property: 'service_groups',
            type: 'array',
            description: 'Required service groups, ordered by group index. Inside a group any one active service is enough (OR); every group must be satisfied (AND). Empty when requires_active_service is false, or when any active service is accepted. Present when the relation is loaded (event list/detail, occurrences, check-in, user events).',
            items: new OA\Items(type: 'array', items: new OA\Items(ref: '#/components/schemas/EventServiceSummary')),
            example: [[['id' => 1, 'name' => 'Taxa lunara', 'type' => 'membership', 'price' => '150.00', 'currency' => 'RON', 'max_accesses' => null, 'is_active' => true], ['id' => 2, 'name' => 'Taxa anuala', 'type' => 'membership', 'price' => '1500.00', 'currency' => 'RON', 'max_accesses' => null, 'is_active' => true]], [['id' => 5, 'name' => 'Taxa FRAM', 'type' => 'membership', 'price' => '100.00', 'currency' => 'RON', 'max_accesses' => null, 'is_active' => true]]],
        ),
        new OA\Property(property: 'requires_payment', type: 'boolean', example: true, description: 'When true, the event requires a payment before participation.'),
        new OA\Property(property: 'payment_amount', type: 'string', nullable: true, example: '49.99', description: 'Required when requires_payment is true.'),
        new OA\Property(property: 'payment_type', type: 'string', nullable: true, example: 'EUR', description: 'Currency code for payment_amount (e.g. EUR, RON). Required when requires_payment is true.'),
        new OA\Property(property: 'organization_id', type: 'integer', nullable: true, example: 1),
        new OA\Property(property: 'max_participants', type: 'integer', nullable: true, example: 20),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'inactive', 'cancelled'], example: 'active'),
        new OA\Property(property: 'occurrences_count', type: 'integer', example: 12),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'EventServiceSummary',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 5),
        new OA\Property(property: 'name', type: 'string', example: 'Taxa FRAM'),
        new OA\Property(property: 'type', type: 'string', nullable: true, example: 'membership'),
        new OA\Property(property: 'price', type: 'string', nullable: true, example: '100.00'),
        new OA\Property(property: 'currency', type: 'string', nullable: true, example: 'RON'),
        new OA\Property(property: 'max_accesses', type: 'integer', nullable: true, example: null, description: 'null/0 = unlimited (nothing is consumed for that group).'),
        new OA\Property(property: 'is_active', type: 'boolean', example: true),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'MissingRequiredServiceResponse',
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'message', type: 'string', example: 'User does not have the required active service.'),
        new OA\Property(property: 'data', nullable: true, example: null),
        new OA\Property(property: 'errors', type: 'array', items: new OA\Items, example: []),
        new OA\Property(property: 'reason', type: 'string', enum: ['missing_required_service', 'not_in_training_group'], example: 'missing_required_service'),
        new OA\Property(property: 'missing_service_groups', type: 'array', items: new OA\Items(type: 'integer'), example: [1], description: 'Indices of the event service_groups the user does not satisfy. Empty when the event accepts any active service or when reason=not_in_training_group.'),
        new OA\Property(property: 'not_in_training_group', type: 'boolean', example: false, description: 'True when the event addresses training groups and the user is a member of none of them (reason is missing_required_service when services are missing too). Absent on participant update.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'EventCategory',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 3),
        new OA\Property(property: 'name', type: 'string', example: 'Fitness'),
        new OA\Property(property: 'color', type: 'string', nullable: true, example: '#2563eb'),
        new OA\Property(property: 'description', type: 'string', nullable: true, example: 'Fitness and training classes.'),
        new OA\Property(property: 'is_active', type: 'boolean', example: true),
        new OA\Property(property: 'events_count', type: 'integer', example: 8),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time', nullable: true),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'EventOccurrence',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'event_id', type: 'integer', example: 1),
        new OA\Property(property: 'event', ref: '#/components/schemas/Event', nullable: true),
        new OA\Property(property: 'occurrence_date', type: 'string', format: 'date', example: '2026-06-01'),
        new OA\Property(property: 'start_datetime', type: 'string', format: 'date-time', example: '2026-06-01 10:00:00'),
        new OA\Property(property: 'end_datetime', type: 'string', format: 'date-time', example: '2026-06-01 11:00:00'),
        new OA\Property(property: 'status', type: 'string', enum: ['scheduled', 'cancelled', 'completed'], example: 'scheduled'),
        new OA\Property(property: 'cancellation_reason', type: 'string', maxLength: 500, nullable: true, example: 'Sala închisă; ne vedem joi.'),
        new OA\Property(property: 'organization_id', type: 'integer', nullable: true, example: 1),
        new OA\Property(property: 'participant_status', type: 'string', nullable: true, enum: ['registered', 'attended', 'cancelled', 'no_show'], example: 'registered'),
        new OA\Property(property: 'registered_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, example: 'Prefers front row.'),
        new OA\Property(property: 'participants_count', type: 'integer', example: 8),
        new OA\Property(property: 'available_places', type: 'integer', nullable: true, example: 12),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'EventParticipant',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 35),
        new OA\Property(property: 'first_name', type: 'string', example: 'John'),
        new OA\Property(property: 'last_name', type: 'string', example: 'Doe'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
        new OA\Property(property: 'status', type: 'string', enum: ['registered', 'attended', 'cancelled', 'no_show'], example: 'registered'),
        new OA\Property(property: 'registered_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, example: 'Prefers front row.'),
        new OA\Property(property: 'access_override', type: 'boolean', example: false, description: 'Exception marker: true when the participant was admitted past the access checks (check-in override or forced add) without consuming a service access.'),
        new OA\Property(property: 'pivot_id', type: 'integer', example: 120, description: 'event_occurrence_user.id; payments use it as model_id (model_type=event_occurrence_user).'),
        new OA\Property(property: 'invoice_number', type: 'string', nullable: true, example: 'INV000012', description: 'Set by POST /event-occurrences/{occurrence}/participants/{user}/invoice (paid events only).'),
        new OA\Property(property: 'invoiced_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(
            property: 'payment',
            description: 'Only on list and invoice-generation responses. Latest confirmed payment for this participation, else latest payment; null when none.',
            properties: [
                new OA\Property(property: 'id', type: 'integer', example: 55),
                new OA\Property(property: 'status', type: 'string', example: 'confirmed'),
                new OA\Property(property: 'amount', type: 'number', format: 'float', example: 49.99),
                new OA\Property(property: 'receipt_number', type: 'string', nullable: true, example: 'REC000010'),
                new OA\Property(property: 'paid_at', type: 'string', format: 'date-time', nullable: true),
            ],
            type: 'object',
            nullable: true,
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'EventEligibleParticipant',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 35),
        new OA\Property(property: 'user_code', type: 'string', nullable: true, example: 'USR00000000000000000000000000001'),
        new OA\Property(property: 'first_name', type: 'string', example: 'John'),
        new OA\Property(property: 'last_name', type: 'string', example: 'Doe'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
        new OA\Property(property: 'phone', type: 'string', nullable: true, example: '+40740123456'),
        new OA\Property(property: 'active', type: 'boolean', example: true),
        new OA\Property(property: 'has_active_service', type: 'boolean', example: true),
        new OA\Property(property: 'active_services', type: 'array', items: new OA\Items(type: 'object')),
        new OA\Property(property: 'eligible', type: 'boolean', example: false, description: 'False only with include_ineligible=1 for users that do not satisfy the event service requirement or, when the event addresses training groups, are not a member of any of them.'),
        new OA\Property(property: 'missing_service_groups', type: 'array', items: new OA\Items(type: 'integer'), example: [1], description: 'Indices of the event service_groups the user does not satisfy. Empty when the services are satisfied or when the event only requires any active service.'),
        new OA\Property(property: 'in_training_group', type: 'boolean', example: true, description: 'Member of one of the training groups the event addresses.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'StoreEventRequest',
    required: ['title', 'start_time', 'end_time', 'recurrence_type', 'start_date', 'status'],
    properties: [
        new OA\Property(property: 'title', type: 'string', example: 'Yoga Class'),
        new OA\Property(property: 'category_id', type: 'integer', nullable: true, example: 3),
        new OA\Property(property: 'location_id', type: 'integer', nullable: true, example: 4, description: 'Must belong to the authenticated user organization.'),
        new OA\Property(property: 'instructor_id', type: 'integer', nullable: true, example: 12, description: 'Must belong to the authenticated user organization.'),
        new OA\Property(property: 'training_group_ids', type: 'array', items: new OA\Items(type: 'integer'), example: [2, 3], description: 'Training groups the event addresses (audience). Each must be visible to the organization. On update, omitting it keeps the current groups; [] clears them.'),
        new OA\Property(property: 'description', type: 'string', nullable: true, example: 'Weekly yoga session.'),
        new OA\Property(property: 'location', type: 'string', nullable: true, example: 'Room A', description: 'Free-text fallback location label, used for ad-hoc events without a structured location_id.'),
        new OA\Property(property: 'start_time', type: 'string', example: '10:00'),
        new OA\Property(property: 'end_time', type: 'string', example: '11:00'),
        new OA\Property(property: 'recurrence_type', type: 'string', enum: ['once', 'weekly', 'monthly'], example: 'weekly'),
        new OA\Property(property: 'recurrence_days', type: 'array', nullable: true, items: new OA\Items(type: 'string'), example: ['monday', 'wednesday']),
        new OA\Property(property: 'monthly_day', type: 'integer', nullable: true, example: 15),
        new OA\Property(property: 'start_date', type: 'string', format: 'date', example: '2026-06-01'),
        new OA\Property(property: 'end_date', type: 'string', format: 'date', nullable: true, example: '2026-12-31'),
        new OA\Property(property: 'requires_active_service', type: 'boolean', example: true),
        new OA\Property(
            property: 'service_groups',
            type: 'array',
            description: 'Required service groups as service IDs: OR inside a group, AND between groups, e.g. [[1,2],[5]] = (1 or 2) and 5. Empty groups are dropped; a service may appear only once in the whole event; every service must be visible to the organization. Forced to [] when requires_active_service is false. With requires_active_service=true and [] any active service is accepted. On update, omitting it keeps the current groups.',
            items: new OA\Items(type: 'array', minItems: 1, items: new OA\Items(type: 'integer')),
            example: [[1, 2], [5]],
        ),
        new OA\Property(property: 'requires_payment', type: 'boolean', example: true, description: 'When true, payment_amount and payment_type must be provided.'),
        new OA\Property(property: 'payment_amount', type: 'number', format: 'float', nullable: true, example: 49.99, description: 'Required when requires_payment is true.'),
        new OA\Property(property: 'payment_type', type: 'string', nullable: true, maxLength: 3, example: 'EUR', description: 'Currency code for payment_amount (e.g. EUR, RON). Required when requires_payment is true.'),
        new OA\Property(property: 'max_participants', type: 'integer', nullable: true, example: 20),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'inactive', 'cancelled'], example: 'active'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'UpdateEventRequest',
    allOf: [new OA\Schema(ref: '#/components/schemas/StoreEventRequest')],
)]
#[OA\Schema(
    schema: 'StoreEventCategoryRequest',
    required: ['name'],
    properties: [
        new OA\Property(property: 'name', type: 'string', example: 'Fitness'),
        new OA\Property(property: 'color', type: 'string', nullable: true, example: '#2563eb'),
        new OA\Property(property: 'description', type: 'string', nullable: true, example: 'Fitness and training classes.'),
        new OA\Property(property: 'is_active', type: 'boolean', example: true),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'UpdateEventCategoryRequest',
    allOf: [new OA\Schema(ref: '#/components/schemas/StoreEventCategoryRequest')],
)]
#[OA\Schema(
    schema: 'TrainingGroupSummary',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 2),
        new OA\Property(property: 'name', type: 'string', example: 'Începători'),
        new OA\Property(property: 'color', type: 'string', nullable: true, example: '#16a34a'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'TrainingGroup',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 2),
        new OA\Property(property: 'name', type: 'string', example: 'Începători'),
        new OA\Property(property: 'description', type: 'string', nullable: true, example: 'Primul an de antrenament.'),
        new OA\Property(property: 'color', type: 'string', nullable: true, example: '#16a34a'),
        new OA\Property(property: 'is_active', type: 'boolean', example: true),
        new OA\Property(property: 'sort_order', type: 'integer', example: 0),
        new OA\Property(property: 'members_count', type: 'integer', example: 18),
        new OA\Property(property: 'events_count', type: 'integer', example: 3),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'StoreTrainingGroupRequest',
    required: ['name'],
    properties: [
        new OA\Property(property: 'name', type: 'string', example: 'Începători', description: 'Unique per organization.'),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'color', type: 'string', nullable: true, maxLength: 20, example: '#16a34a'),
        new OA\Property(property: 'is_active', type: 'boolean', example: true),
        new OA\Property(property: 'sort_order', type: 'integer', minimum: 0, example: 0),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'SyncTrainingGroupMembersRequest',
    required: ['user_ids'],
    properties: [
        new OA\Property(property: 'user_ids', type: 'array', items: new OA\Items(type: 'integer'), example: [35, 36], description: 'Full member list (sync). Users must belong to the organization and be visible to the actor; members the actor cannot see are left untouched.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'AddEventParticipantRequest',
    required: ['user_id'],
    properties: [
        new OA\Property(property: 'user_id', type: 'integer', example: 35),
        new OA\Property(property: 'status', type: 'string', enum: ['registered', 'attended', 'cancelled', 'no_show'], example: 'registered'),
        new OA\Property(property: 'registered_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, example: 'Paid at reception.'),
        new OA\Property(property: 'force', type: 'boolean', example: false, description: 'Requires checkins.override. Adds the user even when required services are missing; no access is consumed and the participation is marked access_override.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'BulkAddEventParticipantsRequest',
    required: ['user_ids'],
    properties: [
        new OA\Property(property: 'user_ids', description: 'Distinct user IDs, at most 200 per request (422 above the limit).', type: 'array', maxItems: 200, minItems: 1, items: new OA\Items(type: 'integer'), example: [35, 36, 37]),
        new OA\Property(property: 'status', type: 'string', enum: ['registered', 'attended', 'cancelled', 'no_show'], example: 'registered'),
        new OA\Property(property: 'registered_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, example: 'Adaugati rapid din lista de eligibili.'),
        new OA\Property(property: 'apply_to_future_occurrences', type: 'boolean', nullable: true, example: false, description: 'When true, also mirrors this bulk add (best effort) onto the sibling scheduled future occurrences (today or later) of the same event.'),
        new OA\Property(property: 'force', type: 'boolean', example: false, description: 'Requires checkins.override. Users missing required services are added to the target occurrence anyway, without consuming accesses, marked access_override. Never applied to future occurrences.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'BulkAddEventParticipantsResponse',
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Participants added successfully.'),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/EventParticipant')),
        new OA\Property(property: 'requires_payment', type: 'boolean', example: false, description: 'Informational only: mirrors the parent event requires_payment flag. Never blocks the bulk add.'),
        new OA\Property(property: 'forced_user_ids', type: 'array', items: new OA\Items(type: 'integer'), example: [9], description: 'Users added through force: missing required services (no access consumed, access_override) and/or outside the event training groups (accesses consumed normally when services are satisfied). Empty when nothing was forced.'),
        new OA\Property(
            property: 'future_occurrences_updated',
            type: 'array',
            description: 'Present only when the request had `apply_to_future_occurrences: true`. One entry per sibling scheduled future occurrence (today or later) of the same event, excluding the target occurrence.',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'occurrence_id', type: 'integer', example: 124),
                    new OA\Property(property: 'occurrence_date', type: 'string', format: 'date', example: '2026-09-16'),
                    new OA\Property(property: 'added_user_ids', type: 'array', items: new OA\Items(type: 'integer'), example: [5, 7]),
                    new OA\Property(
                        property: 'skipped',
                        type: 'array',
                        items: new OA\Items(properties: [
                            new OA\Property(property: 'user_id', type: 'integer', example: 9),
                            new OA\Property(property: 'reason', type: 'string', enum: ['already_registered', 'missing_required_service', 'not_in_training_group', 'capacity_full', 'service_access_unavailable'], example: 'already_registered'),
                            new OA\Property(property: 'missing_service_groups', type: 'array', items: new OA\Items(type: 'integer'), example: [1], description: 'Only with reason=missing_required_service: indices of the unmet service_groups.'),
                        ], type: 'object'),
                    ),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'UpdateEventParticipantRequest',
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['registered', 'attended', 'cancelled', 'no_show'], example: 'attended'),
        new OA\Property(property: 'registered_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'notes', type: 'string', nullable: true, example: 'A intarziat.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'StandardSuccessResponse',
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Operation completed successfully.'),
        new OA\Property(property: 'data', nullable: true),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'ErrorResponse',
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'message', type: 'string', example: 'Forbidden.'),
        new OA\Property(property: 'data', nullable: true),
        new OA\Property(property: 'errors', type: 'array', items: new OA\Items(type: 'string'), example: []),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'ValidationErrorResponse',
    properties: [
        new OA\Property(property: 'message', type: 'string', example: 'The title field is required.'),
        new OA\Property(
            property: 'errors',
            type: 'object',
            additionalProperties: new OA\AdditionalProperties(type: 'array', items: new OA\Items(type: 'string')),
        ),
    ],
    type: 'object',
)]
class EventSchemas {}
