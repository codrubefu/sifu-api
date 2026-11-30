<?php

namespace App\CheckIns\Services;

use App\Events\Models\EventOccurrence;
use App\Events\Services\EventEligibilityService;
use App\Events\Services\EventParticipantService;
use App\Users\Models\AuditLog;
use App\Users\Models\User;
use App\Users\Models\UserDocument;
use App\Users\Models\UserGrade;
use App\Users\Services\BusinessActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Instructor attendance on one occurrence: the expected roster and bulk
 * attended/absent marking. Access is consumed only when a member joins the
 * occurrence here for the first time (same flow as rapid check-in); members
 * already registered consumed their access at registration.
 */
class OccurrenceAttendanceService
{
    public function __construct(
        private readonly CheckInService $checkIns,
        private readonly EventParticipantService $participants,
        private readonly EventEligibilityService $eligibility,
        private readonly BusinessActivityLogger $activityLogger,
    ) {}

    /**
     * Existing participants ∪ members who took part in the last N occurrences
     * of the same event ∪ members of the event's group.
     *
     * @return array<int, array<string, mixed>>
     */
    public function roster(EventOccurrence $occurrence): array
    {
        $occurrence->loadMissing('event.serviceRequirements.service');
        $event = $occurrence->event;

        $pivots = DB::table('event_occurrence_user')
            ->where('event_occurrence_id', $occurrence->id)
            ->get(['user_id', 'status', 'access_override']);

        $statuses = $pivots->mapWithKeys(fn ($row): array => [(int) $row->user_id => $row->status])->all();
        $overrides = $pivots->filter(fn ($row): bool => (bool) $row->access_override)
            ->mapWithKeys(fn ($row): array => [(int) $row->user_id => true])->all();

        $recentOccurrenceIds = EventOccurrence::query()
            ->where('event_id', $occurrence->event_id)
            ->whereKeyNot($occurrence->id)
            ->where('status', '!=', 'cancelled')
            ->where('start_datetime', '<', $occurrence->start_datetime)
            ->orderByDesc('start_datetime')
            ->limit(max(0, (int) config('checkins.roster_recent_occurrences', 8)))
            ->pluck('id');

        $recentIds = $recentOccurrenceIds->isEmpty() ? collect() : DB::table('event_occurrence_user')
            ->whereIn('event_occurrence_id', $recentOccurrenceIds)
            ->whereIn('status', ['registered', 'attended'])
            ->distinct()
            ->pluck('user_id');

        // Members of every training group the event addresses.
        $groupIds = $event === null ? collect() : DB::table('training_group_user')
            ->join('event_training_group', 'event_training_group.training_group_id', '=', 'training_group_user.training_group_id')
            ->where('event_training_group.event_id', $event->id)
            ->distinct()
            ->pluck('training_group_user.user_id');

        $ids = collect(array_keys($statuses))->merge($recentIds)->merge($groupIds)
            ->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        // User global scopes keep the roster inside the actor's organization/locations.
        $members = User::query()
            ->whereIn('id', $ids)
            ->with('activeServices')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        $memberIds = $members->pluck('id');

        $expiredDocumentUserIds = UserDocument::query()
            ->whereIn('user_id', $memberIds)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->whereDateIndexed('expires_at', '<', now()->toDateString())
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        $currentGrades = UserGrade::query()
            ->with('grade:id,name')
            ->whereIn('user_id', $memberIds)
            ->orderBy('obtained_at')
            ->orderBy('id')
            ->get()
            ->keyBy('user_id');

        $requiresPayment = $event ? (bool) $event->requires_payment : false;
        $hasCapacity = $this->participants->hasAvailableCapacity($occurrence);

        return $members->map(function (User $member) use ($statuses, $overrides, $expiredDocumentUserIds, $currentGrades, $event, $requiresPayment, $hasCapacity): array {
            $status = $statuses[$member->id] ?? null;
            $evaluation = $event ? $this->eligibility->evaluateWithLoadedServices($member, $event) : ['eligible' => true, 'missing_service_groups' => []];
            $grade = $currentGrades->get($member->id);

            [$verdict, $reason] = match (true) {
                $status === 'attended' => ['already_present', 'already_present'],
                ! $member->active => ['refused', 'member_inactive'],
                $expiredDocumentUserIds->has($member->id) => ['document_expired', 'document_expired'],
                in_array($status, ['registered', 'no_show'], true) => ['allowed', null],
                $requiresPayment => ['requires_payment', 'requires_payment'],
                ! $evaluation['eligible'] => ['refused', 'missing_required_service'],
                ! $hasCapacity => ['refused', 'capacity_full'],
                default => ['allowed', null],
            };

            return [
                'user' => [
                    'id' => $member->id,
                    'first_name' => $member->first_name,
                    'last_name' => $member->last_name,
                    'user_code' => $member->user_code,
                    'current_grade' => $grade?->grade ? ['id' => $grade->grade->id, 'name' => $grade->grade->name, 'obtained_at' => $grade->obtained_at] : null,
                ],
                'participant_status' => $status,
                'access_override' => isset($overrides[$member->id]),
                'verdict' => $verdict,
                'access_allowed' => $verdict === 'allowed',
                'reason' => $reason,
                'missing_service_groups' => $reason === 'missing_required_service' ? $evaluation['missing_service_groups'] : [],
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $attended
     * @param  array<int, int>  $absent
     * @param  array<int, int>  $allowOverride
     * @return array<int, array<string, mixed>>
     */
    public function record(EventOccurrence $occurrence, User $actor, array $attended, array $absent, array $allowOverride): array
    {
        $overrideIds = array_flip(array_map('intval', $allowOverride));
        $members = User::query()->whereIn('id', array_merge($attended, $absent))->get()->keyBy('id');
        $results = [];

        foreach (array_unique(array_map('intval', $attended)) as $userId) {
            $member = $members->get($userId);
            $results[] = $member
                ? $this->attend($member, $occurrence, $actor, isset($overrideIds[$userId]))
                : ['user_id' => $userId, 'result' => 'refused', 'reason' => 'member_not_found'];
        }

        foreach (array_diff(array_unique(array_map('intval', $absent)), $attended) as $userId) {
            $member = $members->get($userId);
            $results[] = $member
                ? $this->markAbsent($member, $occurrence, $actor)
                : ['user_id' => $userId, 'result' => 'skipped', 'reason' => 'member_not_found'];
        }

        return $results;
    }

    private function attend(User $member, EventOccurrence $occurrence, User $actor, bool $allowOverride): array
    {
        $status = $this->participantStatus($occurrence, $member->id);

        if ($status === null) {
            return $this->checkInNewParticipant($member, $occurrence, $actor, $allowOverride);
        }

        if ($status === 'attended') {
            return ['user_id' => $member->id, 'result' => 'already_present', 'reason' => 'already_present'];
        }

        $forced = false;

        if ($status === 'cancelled') {
            $refusal = $this->reactivationRefusal($member, $occurrence);
            if ($refusal !== null && ! ($allowOverride && $actor->hasRight('checkins.override'))) {
                $this->log(AuditLog::CHECKIN_REFUSED, $member, $occurrence, $actor, 'refused', $refusal['reason']);

                return ['user_id' => $member->id, 'result' => 'refused'] + $refusal;
            }
            $forced = $refusal !== null;
        }

        // registered/no_show/cancelled → attended: access was consumed at registration, nothing to consume again.
        // A cancelled participant reactivated past a refusal is marked as a forced exception (access_override).
        $updated = $this->transition($occurrence, $member->id, ['registered', 'no_show', 'cancelled'], 'attended', $forced);

        if (! $updated) {
            return ['user_id' => $member->id, 'result' => 'already_present', 'reason' => 'already_present'];
        }

        $verdict = $forced ? 'override_allowed' : 'allowed';
        $this->log(AuditLog::CHECKIN_ACCEPTED, $member, $occurrence, $actor, $verdict, $forced ? 'override_allowed' : null);

        return array_filter([
            'user_id' => $member->id,
            'result' => 'attended',
            'reason' => $forced ? 'override_allowed' : null,
        ], fn ($value): bool => $value !== null);
    }

    private function checkInNewParticipant(User $member, EventOccurrence $occurrence, User $actor, bool $allowOverride): array
    {
        try {
            $result = $this->checkIns->confirm($member, $occurrence, $actor, $allowOverride);
        } catch (ValidationException $exception) {
            $reason = (string) (collect($exception->errors())->flatten()->first() ?? 'access_refused');

            return [
                'user_id' => $member->id,
                'result' => $reason === 'already_present' ? 'already_present' : 'refused',
                'reason' => $reason,
                'missing_service_groups' => $reason === 'missing_required_service'
                    ? $this->participants->missingServiceGroups($member, $occurrence)
                    : [],
            ];
        }

        if (($result['verdict'] ?? null) === 'already_present') {
            return ['user_id' => $member->id, 'result' => 'already_present', 'reason' => 'already_present'];
        }

        return array_filter([
            'user_id' => $member->id,
            'result' => 'attended',
            'reason' => $result['verdict'] === 'override_allowed' ? 'override_allowed' : null,
        ], fn ($value): bool => $value !== null);
    }

    private function markAbsent(User $member, EventOccurrence $occurrence, User $actor): array
    {
        $updated = $this->transition($occurrence, $member->id, ['registered', 'attended'], 'no_show');

        if (! $updated) {
            $status = $this->participantStatus($occurrence, $member->id);

            return $status === 'no_show'
                ? ['user_id' => $member->id, 'result' => 'no_show']
                : ['user_id' => $member->id, 'result' => 'skipped', 'reason' => $status === null ? 'not_participant' : 'participant_'.$status];
        }

        $this->log(AuditLog::CHECKIN_NO_SHOW, $member, $occurrence, $actor, 'no_show', null);

        return ['user_id' => $member->id, 'result' => 'no_show'];
    }

    /**
     * @return array{reason: string, missing_service_groups?: array<int, int>}|null
     */
    private function reactivationRefusal(User $member, EventOccurrence $occurrence): ?array
    {
        if (! $member->active) {
            return ['reason' => 'member_inactive'];
        }

        if (! $this->participants->isEligible($member, $occurrence)) {
            return ['reason' => 'missing_required_service', 'missing_service_groups' => $this->participants->missingServiceGroups($member, $occurrence)];
        }

        if (! $this->participants->hasAvailableCapacity($occurrence)) {
            return ['reason' => 'capacity_full'];
        }

        return null;
    }

    /**
     * @param  array<int, string>  $from
     */
    private function transition(EventOccurrence $occurrence, int $userId, array $from, string $to, bool $markOverride = false): bool
    {
        return DB::transaction(function () use ($occurrence, $userId, $from, $to, $markOverride): bool {
            EventOccurrence::query()->lockForUpdate()->findOrFail($occurrence->id);

            return DB::table('event_occurrence_user')
                ->where('event_occurrence_id', $occurrence->id)
                ->where('user_id', $userId)
                ->whereIn('status', $from)
                ->update(['status' => $to, 'updated_at' => now()] + ($markOverride ? ['access_override' => true] : [])) > 0;
        });
    }

    private function participantStatus(EventOccurrence $occurrence, int $userId): ?string
    {
        $status = DB::table('event_occurrence_user')
            ->where('event_occurrence_id', $occurrence->id)
            ->where('user_id', $userId)
            ->value('status');

        return $status === null ? null : (string) $status;
    }

    private function log(string $eventType, User $member, EventOccurrence $occurrence, User $actor, string $verdict, ?string $reason): void
    {
        $this->activityLogger->record($eventType, $member, $occurrence, [], [
            'occurrence_id' => $occurrence->id,
            'verdict' => $verdict,
            'reason' => $reason,
            'source' => 'attendance',
        ], $actor);
    }
}
