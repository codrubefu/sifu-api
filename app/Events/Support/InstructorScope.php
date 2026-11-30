<?php

namespace App\Events\Support;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Data scope for instructors: a user holding events.scope_own without
 * events.manage sees only events where they are the instructor, their
 * occurrences, and the members linked to them (participants of those
 * occurrences or members of those events' groups).
 */
class InstructorScope
{
    public const RIGHT = 'events.scope_own';

    /** @var array<int, bool> */
    private array $restricted = [];

    public function restricts(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->restricted[$user->id] ??= $user->hasRight(self::RIGHT) && ! $user->hasRight('events.manage');
    }

    public function events(Builder $query, ?User $user): Builder
    {
        return $query->when($this->restricts($user), fn (Builder $query) => $query->where('events.instructor_id', $user->id));
    }

    public function occurrences(Builder $query, ?User $user): Builder
    {
        return $query->when($this->restricts($user), fn (Builder $query) => $query->whereHas('event', fn (Builder $events) => $events->where('instructor_id', $user->id)));
    }

    public function members(Builder $query, ?User $user): Builder
    {
        if (! $this->restricts($user)) {
            return $query;
        }

        $ownEventIds = Event::query()->select('id')->where('instructor_id', $user->id);
        $ownOccurrenceIds = EventOccurrence::query()->select('id')->whereIn('event_id', $ownEventIds);
        $ownGroupIds = DB::table('event_training_group')->select('training_group_id')->whereIn('event_id', $ownEventIds);

        return $query->where(function (Builder $query) use ($ownOccurrenceIds, $ownGroupIds): void {
            $query->whereIn('users.id', DB::table('event_occurrence_user')->select('user_id')->whereIn('event_occurrence_id', $ownOccurrenceIds))
                ->orWhereIn('users.id', DB::table('training_group_user')->select('user_id')->whereIn('training_group_id', $ownGroupIds));
        });
    }

    public function allowsEvent(?User $user, Event $event): bool
    {
        return ! $this->restricts($user) || (int) $event->instructor_id === (int) $user->id;
    }

    public function allowsOccurrence(?User $user, EventOccurrence $occurrence): bool
    {
        if (! $this->restricts($user)) {
            return true;
        }

        $instructorId = $occurrence->relationLoaded('event')
            ? $occurrence->event?->instructor_id
            : Event::query()->whereKey($occurrence->event_id)->value('instructor_id');

        return (int) $instructorId === (int) $user->id;
    }
}
