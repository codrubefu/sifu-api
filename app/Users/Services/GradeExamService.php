<?php

namespace App\Users\Services;

use App\Events\Support\InstructorScope;
use App\Users\Models\Grade;
use App\Users\Models\User;
use App\Users\Models\UserGrade;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Grade exams: who can sit the exam for a grade (members whose current grade
 * is the previous one by position) and the atomic bulk award.
 */
class GradeExamService
{
    public function __construct(private readonly InstructorScope $instructorScope) {}

    public function nextPosition(): int
    {
        return ((int) Grade::query()->withTrashed()->max('position')) + 1;
    }

    public function previousGrade(Grade $grade): ?Grade
    {
        if ($grade->position === null) {
            return null;
        }

        return Grade::query()
            ->where('position', '<', $grade->position)
            ->orderByDesc('position')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * user_grades rows that are each member's current grade (latest obtained_at, then id).
     */
    public function currentGradeRows(): Builder
    {
        return UserGrade::query()
            ->whereNull('user_grades.deleted_at')
            ->whereNotExists(function (QueryBuilder $query): void {
                $query->select(DB::raw(1))
                    ->from('user_grades as newer_user_grades')
                    ->whereColumn('newer_user_grades.user_id', 'user_grades.user_id')
                    ->whereNull('newer_user_grades.deleted_at')
                    ->where(function (QueryBuilder $query): void {
                        $query->whereColumn('newer_user_grades.obtained_at', '>', 'user_grades.obtained_at')
                            ->orWhere(function (QueryBuilder $query): void {
                                $query->whereColumn('newer_user_grades.obtained_at', 'user_grades.obtained_at')
                                    ->whereColumn('newer_user_grades.id', '>', 'user_grades.id');
                            });
                    });
            });
    }

    public function candidates(Grade $grade, User $actor, ?string $search, int $perPage): LengthAwarePaginator
    {
        $previous = $this->previousGrade($grade);

        $query = $this->instructorScope->members(User::query(), $actor)
            ->where('users.active', true)
            ->when(
                $previous,
                fn (Builder $query) => $query->whereIn('users.id', $this->currentGradeRows()->select('user_grades.user_id')->where('user_grades.grade_id', $previous->id)),
                // First grade in the order: club members (no staff rights) who hold no grade yet.
                fn (Builder $query) => $query
                    ->whereNotIn('users.id', UserGrade::query()->select('user_id')->whereNull('deleted_at'))
                    ->whereDoesntHave('groups.rights', fn (Builder $rights) => $rights->where('name', '!=', 'profile.view')),
            )
            ->when($search !== null && $search !== '', function (Builder $query) use ($search): void {
                $query->where(fn (Builder $query) => $query
                    ->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('user_code', 'like', "%{$search}%"));
            })
            ->orderBy('last_name')
            ->orderBy('first_name');

        $page = $query->paginate(max(1, min($perPage, 200)), ['users.id', 'users.first_name', 'users.last_name', 'users.user_code', 'users.email']);

        $this->attachEligibility($page->getCollection(), $grade, $previous);

        return $page;
    }

    /**
     * @param  array<int, int>  $userIds
     * @return Collection<int, UserGrade>
     */
    public function assign(Grade $grade, array $userIds, string $obtainedAt, ?string $description, User $actor): Collection
    {
        return DB::transaction(function () use ($grade, $userIds, $obtainedAt, $description, $actor): Collection {
            $created = new Collection;

            foreach (array_values(array_unique($userIds)) as $userId) {
                $created->push(UserGrade::query()->create([
                    'organization_id' => $actor->organization_id,
                    'user_id' => $userId,
                    'grade_id' => $grade->id,
                    'obtained_at' => $obtainedAt,
                    'description' => $description,
                    'created_by' => $actor->id,
                ]));
            }

            return $created->load('grade');
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    private function attachEligibility($members, Grade $grade, ?Grade $previous): void
    {
        $ids = $members->pluck('id')->all();
        if ($ids === []) {
            return;
        }

        $current = $previous
            ? $this->currentGradeRows()->whereIn('user_grades.user_id', $ids)->where('user_grades.grade_id', $previous->id)->get(['user_grades.id', 'user_grades.user_id', 'user_grades.obtained_at'])->keyBy('user_id')
            : collect();

        $attendances = DB::table('event_occurrence_user as participation')
            ->join('event_occurrences as occurrence', 'occurrence.id', '=', 'participation.event_occurrence_id')
            ->when($previous, fn (QueryBuilder $query) => $query
                ->join('user_grades as since', fn ($join) => $join->on('since.user_id', '=', 'participation.user_id')
                    ->whereIn('since.id', $current->pluck('id')->all()))
                ->whereColumn('occurrence.occurrence_date', '>=', 'since.obtained_at'))
            ->whereIn('participation.user_id', $ids)
            ->where('participation.status', 'attended')
            ->where('occurrence.organization_id', $grade->organization_id)
            ->groupBy('participation.user_id')
            ->selectRaw('participation.user_id, count(*) as total')
            ->pluck('total', 'participation.user_id');

        $members->each(function (User $member) use ($grade, $previous, $current, $attendances): void {
            $since = $current->get($member->id)?->obtained_at;
            $sinceDate = $since ? Carbon::parse($since) : null;
            $count = (int) ($attendances[$member->id] ?? 0);
            $missing = [];

            if ($grade->min_months_in_previous_grade && $sinceDate && $sinceDate->copy()->addMonthsNoOverflow($grade->min_months_in_previous_grade)->isFuture()) {
                $missing['months'] = (int) ceil(now()->floatDiffInMonths($sinceDate->copy()->addMonthsNoOverflow($grade->min_months_in_previous_grade)));
            }

            if ($grade->min_attendances_since_previous_grade && $count < $grade->min_attendances_since_previous_grade) {
                $missing['attendances'] = $grade->min_attendances_since_previous_grade - $count;
            }

            $member->setAttribute('exam', [
                'current_grade' => $previous ? ['id' => $previous->id, 'name' => $previous->name] : null,
                'current_grade_obtained_at' => $sinceDate?->toDateString(),
                'attendances_since' => $count,
                'eligible' => $missing === [],
                'missing' => array_keys($missing),
                'missing_amounts' => (object) $missing,
            ]);
        });
    }
}
