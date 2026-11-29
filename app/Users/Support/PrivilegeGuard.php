<?php

namespace App\Users\Support;

use App\Users\Models\Group;
use App\Users\Models\Right;
use App\Users\Models\User;
use App\Users\Services\OrganizationAccessService;
use Illuminate\Support\Collection;

/**
 * Prevents privilege escalation: an actor can never grant rights they do not
 * hold themselves, nor modify accounts/groups that hold rights they lack.
 */
class PrivilegeGuard
{
    /**
     * Rights every authenticated user implicitly holds, so they never count
     * as "missing" for an actor.
     */
    private const BASELINE_RIGHTS = ['profile.view'];

    /**
     * @param  iterable<int, string>  $rightNames
     * @return Collection<int, string> rights from $rightNames the actor does not hold
     */
    public static function missingRights(User $actor, iterable $rightNames): Collection
    {
        $held = $actor->rightNames()->merge(self::BASELINE_RIGHTS);

        return collect($rightNames)->diff($held)->unique()->values();
    }

    /**
     * @param  iterable<int, int|string>  $groupIds
     * @return Collection<int, string> effective rights carried by the given groups
     */
    public static function rightsOfGroups(iterable $groupIds, ?int $organizationId): Collection
    {
        $ids = collect($groupIds)->filter(fn ($id): bool => is_numeric($id))->map(fn ($id): int => (int) $id)->unique();

        if ($ids->isEmpty()) {
            return collect();
        }

        $names = Right::query()
            ->whereHas('groups', fn ($query) => $query->whereIn('groups.id', $ids->all()))
            ->pluck('name')
            ->all();

        return collect(app(OrganizationAccessService::class)->availableRightNames($names, $organizationId))->values();
    }

    /**
     * @param  iterable<int, int|string>  $rightIds
     * @return Collection<int, string>
     */
    public static function rightNamesForIds(iterable $rightIds, ?int $organizationId): Collection
    {
        $ids = collect($rightIds)->filter(fn ($id): bool => is_numeric($id))->map(fn ($id): int => (int) $id)->unique();

        if ($ids->isEmpty()) {
            return collect();
        }

        $names = Right::query()->whereIn('id', $ids->all())->pluck('name')->all();

        return collect(app(OrganizationAccessService::class)->availableRightNames($names, $organizationId))->values();
    }

    public static function canGrantGroups(User $actor, iterable $groupIds): bool
    {
        return self::missingRights($actor, self::rightsOfGroups($groupIds, $actor->organization_id))->isEmpty();
    }

    public static function canGrantRights(User $actor, iterable $rightIds): bool
    {
        return self::missingRights($actor, self::rightNamesForIds($rightIds, $actor->organization_id))->isEmpty();
    }

    /**
     * True when $target (another user) holds rights the actor does not hold.
     */
    public static function targetExceedsActor(User $actor, User $target): bool
    {
        if ($target->is($actor)) {
            return false;
        }

        return self::missingRights($actor, $target->rightNames())->isNotEmpty();
    }

    /**
     * True when the group currently carries rights the actor does not hold.
     */
    public static function groupExceedsActor(User $actor, Group $group): bool
    {
        $names = $group->rights()->pluck('name')->all();
        $names = app(OrganizationAccessService::class)->availableRightNames($names, $actor->organization_id);

        return self::missingRights($actor, $names)->isNotEmpty();
    }
}
