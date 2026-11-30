<?php

namespace App\Events\Models;

use App\Service\Models\Service;
use App\Users\Models\Concerns\BelongsToAuthenticatedOrganization;
use App\Users\Models\Concerns\LogsModelChanges;
use App\Users\Models\Concerns\SetsOrganizationFromAuthenticatedUser;
use App\Users\Models\Location;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

#[Fillable([
    'category_id', 'location_id', 'instructor_id', 'title', 'description', 'location', 'start_time', 'end_time', 'recurrence_type', 'recurrence_days', 'monthly_day', 'start_date', 'end_date', 'occurrences_generated_until', 'requires_active_service', 'requires_payment', 'payment_amount', 'payment_type', 'max_participants', 'status', 'organization_id',
])]
class Event extends Model
{
    use BelongsToAuthenticatedOrganization;
    use HasFactory, SoftDeletes;
    use LogsModelChanges;
    use SetsOrganizationFromAuthenticatedUser;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(EventOccurrence::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(EventCategory::class, 'category_id');
    }

    public function serviceRequirements(): HasMany
    {
        return $this->hasMany(EventServiceRequirement::class)->orderBy('group_index')->orderBy('id');
    }

    /**
     * Required service groups ordered by `group_index` (re-indexed from 0).
     * Inside a group any service is enough (OR); every group must be satisfied (AND).
     * Services that are no longer visible (soft deleted / other tenant) are skipped, and a
     * group left without any visible service disappears (it could never be satisfied).
     *
     * @return Collection<int, Collection<int, Service>>
     */
    public function serviceGroups(): Collection
    {
        return $this->serviceRequirements
            ->filter(fn (EventServiceRequirement $requirement): bool => $requirement->service !== null)
            ->groupBy('group_index')
            ->sortKeys()
            ->map(fn (Collection $requirements): Collection => $requirements->map(fn (EventServiceRequirement $requirement): Service => $requirement->service)->values())
            ->values();
    }

    /**
     * Same shape as serviceGroups(), as plain service IDs. The group indices match the
     * `service_groups` API field and the `missing_service_groups` refusal detail.
     *
     * @return array<int, array<int, int>>
     */
    public function serviceGroupIds(): array
    {
        return $this->serviceGroups()
            ->map(fn (Collection $services): array => $services->map(fn (Service $service): int => (int) $service->id)->all())
            ->all();
    }

    /**
     * Replaces the event's service groups. Expects already-validated, non-empty groups.
     *
     * @param  array<int, array<int, int>>  $groups
     */
    public function syncServiceGroups(array $groups): void
    {
        EventServiceRequirement::query()->where('event_id', $this->id)->delete();

        $now = now();
        $rows = [];
        foreach (array_values($groups) as $index => $serviceIds) {
            foreach (array_values(array_unique(array_map('intval', $serviceIds))) as $serviceId) {
                $rows[] = ['event_id' => $this->id, 'group_index' => $index, 'service_id' => $serviceId, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        if ($rows !== []) {
            EventServiceRequirement::query()->insert($rows);
        }

        $this->unsetRelation('serviceRequirements');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function trainingGroups(): BelongsToMany
    {
        return $this->belongsToMany(TrainingGroup::class, 'event_training_group')->withTimestamps();
    }

    /**
     * Filter by addressed training groups: `training_group_id` = one ID or a comma-separated list
     * (an event matches when it addresses any of them).
     */
    public static function trainingGroupFilterFrom(Request $request): array
    {
        $raw = $request->input('training_group_id');
        $values = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(array_map('intval', $values), fn (int $id): bool => $id > 0)));
    }

    public function scopeForTrainingGroups(Builder $query, array $trainingGroupIds): Builder
    {
        return $query->when($trainingGroupIds !== [], fn (Builder $query) => $query->whereHas(
            'trainingGroups',
            fn (Builder $groups) => $groups->whereIn('training_groups.id', $trainingGroupIds),
        ));
    }

    /**
     * Instructor filter shared by event/occurrence listings: `mine=1` wins over `instructor_id`.
     */
    public static function instructorFilterFrom(Request $request): ?int
    {
        if ($request->boolean('mine') && $request->user()) {
            return (int) $request->user()->id;
        }

        return $request->filled('instructor_id') ? $request->integer('instructor_id') : null;
    }

    public function scopeForInstructor(Builder $query, ?int $instructorId): Builder
    {
        return $query->when($instructorId !== null, fn (Builder $query) => $query->where('instructor_id', $instructorId));
    }

    protected function casts(): array
    {
        return ['recurrence_days' => 'array', 'monthly_day' => 'integer', 'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'occurrences_generated_until' => 'date:Y-m-d', 'requires_active_service' => 'boolean', 'requires_payment' => 'boolean', 'payment_amount' => 'decimal:2', 'max_participants' => 'integer'];
    }
}
