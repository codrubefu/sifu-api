<?php

namespace App\Events\Services;

use App\Users\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Read-only view of a member's own training activity (`/me/events`, `/me/attendance-summary`).
 * Every query is constrained to the subject's organization explicitly, not only via global scopes.
 */
class MemberActivityService
{
    public const PERIOD_UPCOMING = 'upcoming';

    public const PERIOD_PAST = 'past';

    public const PERIODS = [self::PERIOD_UPCOMING, self::PERIOD_PAST];

    /** Participant statuses that mean the member is (still) expected at the session. */
    private const EXPECTED_STATUSES = ['registered', 'attended'];

    /**
     * @param  list<int>  $trainingGroupIds
     */
    public function occurrences(User $subject, ?string $period, array $trainingGroupIds, int $perPage, ?CarbonInterface $now = null): LengthAwarePaginator
    {
        $now ??= Carbon::now();

        return $this->ownOccurrences($subject)
            ->with(['event.serviceRequirements.service', 'event.trainingGroups', 'event.location', 'event.instructor'])
            ->when($trainingGroupIds !== [], fn ($query) => $query->whereHas('event', fn ($events) => $events->forTrainingGroups($trainingGroupIds)))
            ->when($period === self::PERIOD_UPCOMING, fn ($query) => $query
                ->where('event_occurrences.end_datetime', '>=', $now)
                ->orderBy('event_occurrences.start_datetime'))
            ->when($period === self::PERIOD_PAST, fn ($query) => $query
                ->where('event_occurrences.end_datetime', '<', $now)
                ->orderByDesc('event_occurrences.start_datetime'))
            ->when($period === null, fn ($query) => $query->orderByDesc('event_occurrences.start_datetime'))
            ->orderBy('event_occurrences.id')
            ->paginate($perPage);
    }

    /**
     * Attendance counters for sessions that already started (cancelled sessions excluded),
     * plus the next session the member is expected at.
     *
     * @return array<string, mixed>
     */
    public function attendanceSummary(User $subject, ?CarbonInterface $now = null): array
    {
        $now ??= Carbon::now();

        $past = fn () => $this->ownOccurrences($subject)
            ->where('event_occurrences.status', '!=', 'cancelled')
            ->where('event_occurrences.start_datetime', '<', $now);

        $counts = $past()
            ->toBase()
            ->selectRaw('event_occurrence_user.status as participant_status, count(*) as aggregate')
            ->groupBy('event_occurrence_user.status')
            ->pluck('aggregate', 'participant_status')
            ->map(fn ($count) => (int) $count);

        $attended = $counts->get('attended', 0);
        $noShow = $counts->get('no_show', 0);
        $marked = $attended + $noShow;

        $lastAttended = $past()
            ->wherePivot('status', 'attended')
            ->max('event_occurrences.start_datetime');

        $next = $this->ownOccurrences($subject)
            ->with(['event.location', 'event.instructor'])
            ->where('event_occurrences.status', 'scheduled')
            ->wherePivotIn('status', self::EXPECTED_STATUSES)
            ->where('event_occurrences.start_datetime', '>=', $now)
            ->orderBy('event_occurrences.start_datetime')
            ->first();

        return [
            'attended' => $attended,
            'no_show' => $noShow,
            'cancelled' => $counts->get('cancelled', 0),
            'unmarked' => $counts->get('registered', 0),
            'attendance_rate' => $marked > 0 ? (int) round($attended * 100 / $marked) : null,
            'attended_last_30_days' => $past()
                ->wherePivot('status', 'attended')
                ->where('event_occurrences.start_datetime', '>=', $now->copy()->subDays(30))
                ->count(),
            'last_attended_at' => $lastAttended ? Carbon::parse($lastAttended)->toDateTimeString() : null,
            'next_occurrence' => $next,
        ];
    }

    private function ownOccurrences(User $subject): BelongsToMany
    {
        return $subject->eventOccurrences()
            ->where('event_occurrences.organization_id', $subject->organization_id);
    }
}
