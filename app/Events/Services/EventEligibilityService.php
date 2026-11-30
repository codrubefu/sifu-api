<?php

namespace App\Events\Services;

use App\Events\Models\Event;
use App\Events\Models\EventOccurrence;
use App\Service\Models\Service;
use App\Service\Services\ServiceLifecycleService;
use App\Users\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Active-service eligibility for events with service groups:
 * every group must be satisfied (AND) and a group is satisfied by any one
 * of its services being active for the user (OR). An event that requires an
 * active service but defines no groups accepts any active service.
 */
class EventEligibilityService
{
    public function __construct(private readonly ServiceLifecycleService $lifecycle) {}

    public function canUserJoinOccurrence(User $user, EventOccurrence $occurrence): bool
    {
        return $this->canUserJoinEvent($user, $this->freshEvent($occurrence));
    }

    public function canUserJoinEvent(User $user, Event $event): bool
    {
        if (! $event->requires_active_service) {
            return true;
        }

        $event->loadMissing('serviceRequirements.service');
        $groups = $event->serviceGroupIds();

        if ($groups === []) {
            return $this->hasActiveService($user);
        }

        return $this->unmetGroups($groups, $this->activeServiceIds($user)) === [];
    }

    /**
     * Indices (matching the `service_groups` API field) of the groups the user
     * does not satisfy. Empty when the event has no service requirement or no groups.
     *
     * @return array<int, int>
     */
    public function missingServiceGroups(User $user, Event $event): array
    {
        if (! $event->requires_active_service) {
            return [];
        }

        $event->loadMissing('serviceRequirements.service');
        $groups = $event->serviceGroupIds();

        return $groups === [] ? [] : $this->unmetGroups($groups, $this->activeServiceIds($user));
    }

    /**
     * @return array<int, int>
     */
    public function missingServiceGroupsForOccurrence(User $user, EventOccurrence $occurrence): array
    {
        return $this->missingServiceGroups($user, $this->freshEvent($occurrence));
    }

    /**
     * Eligibility computed from the user's already loaded `activeServices`
     * relation (no extra query per user), for paginated lists. `missing_service_groups`
     * stays empty when the event only requires "any active service".
     *
     * @return array{eligible: bool, missing_service_groups: array<int, int>}
     */
    public function evaluateWithLoadedServices(User $user, Event $event): array
    {
        if (! $event->requires_active_service) {
            return ['eligible' => true, 'missing_service_groups' => []];
        }

        $activeServiceIds = $user->activeServices->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $groups = $event->serviceGroupIds();

        if ($groups === []) {
            return ['eligible' => $activeServiceIds !== [], 'missing_service_groups' => []];
        }

        $missing = $this->unmetGroups($groups, $activeServiceIds);

        return ['eligible' => $missing === [], 'missing_service_groups' => $missing];
    }

    /**
     * Audience check: an event that addresses training groups expects its
     * participants to be members of at least one of them. Events without
     * training groups accept everyone.
     */
    public function isInEventTrainingGroups(User $user, Event $event): bool
    {
        $groupIds = $event->trainingGroups()->pluck('training_groups.id');

        if ($groupIds->isEmpty()) {
            return true;
        }

        return $user->trainingGroups()->whereIn('training_groups.id', $groupIds)->exists();
    }

    public function isInOccurrenceTrainingGroups(User $user, EventOccurrence $occurrence): bool
    {
        return $this->isInEventTrainingGroups($user, $this->freshEvent($occurrence));
    }

    /**
     * Batch counterpart of canUserJoinEvent() + missingServiceGroups() +
     * isInEventTrainingGroups() for many users of one event, in a constant number of
     * queries (PERF-001). "Active service" is evaluated in SQL with
     * ServiceLifecycleService::constrainToEffectivelyActive(), the same definition as
     * User::activeServices() after refresh(), without writing lifecycle statuses.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, array{eligible: bool, missing_service_groups: array<int, int>, in_training_groups: bool}>
     */
    public function evaluateUsersForEvent(array $userIds, Event $event): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }

        $inTrainingGroups = $this->usersInEventTrainingGroups($userIds, $event);
        $requiresService = (bool) $event->requires_active_service;
        $groups = [];
        $activeServiceIds = [];

        if ($requiresService) {
            $event->loadMissing('serviceRequirements.service');
            $groups = $event->serviceGroupIds();
            $activeServiceIds = $this->activeServiceIdsForUsers($userIds);
        }

        $results = [];
        foreach ($userIds as $userId) {
            $active = $activeServiceIds[$userId] ?? [];
            $missing = $requiresService && $groups !== [] ? $this->unmetGroups($groups, $active) : [];

            $results[$userId] = [
                'eligible' => ! $requiresService || ($groups === [] ? $active !== [] : $missing === []),
                'missing_service_groups' => $missing,
                'in_training_groups' => isset($inTrainingGroups[$userId]),
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, true> users that belong to at least one of the event's training groups
     *                          (every user when the event addresses no training group)
     */
    private function usersInEventTrainingGroups(array $userIds, Event $event): array
    {
        $groupIds = $event->trainingGroups()->pluck('training_groups.id');

        if ($groupIds->isEmpty()) {
            return array_fill_keys($userIds, true);
        }

        return DB::table('training_group_user')
            ->whereIn('user_id', $userIds)
            ->whereIn('training_group_id', $groupIds->all())
            ->distinct()
            ->pluck('user_id')
            ->mapWithKeys(fn ($userId): array => [(int) $userId => true])
            ->all();
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, array<int, int>> user ID => effectively active service IDs
     */
    private function activeServiceIdsForUsers(array $userIds): array
    {
        // Eloquent on Service keeps its global scopes (soft deletes, organization).
        return Service::query()
            ->join('service_user', 'service_user.service_id', '=', 'services.id')
            ->whereIn('service_user.user_id', $userIds)
            ->tap(fn ($query) => $this->lifecycle->constrainToEffectivelyActive($query))
            ->get(['service_user.user_id as assignment_user_id', 'services.id as active_service_id'])
            ->groupBy('assignment_user_id')
            ->map(fn ($rows): array => $rows->pluck('active_service_id')->map(fn ($id): int => (int) $id)->unique()->values()->all())
            ->mapWithKeys(fn (array $ids, $userId): array => [(int) $userId => $ids])
            ->all();
    }

    public function hasActiveService(User $user): bool
    {
        return $user->activeServices()->exists();
    }

    private function freshEvent(EventOccurrence $occurrence): Event
    {
        return $occurrence->event()->with('serviceRequirements.service')->firstOrFail();
    }

    /**
     * @return array<int, int>
     */
    private function activeServiceIds(User $user): array
    {
        return $user->activeServices()->pluck('services.id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  array<int, array<int, int>>  $groups
     * @param  array<int, int>  $activeServiceIds
     * @return array<int, int>
     */
    private function unmetGroups(array $groups, array $activeServiceIds): array
    {
        $missing = [];
        foreach ($groups as $index => $serviceIds) {
            if (array_intersect($serviceIds, $activeServiceIds) === []) {
                $missing[] = $index;
            }
        }

        return $missing;
    }
}
