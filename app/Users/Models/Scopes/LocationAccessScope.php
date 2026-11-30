<?php

namespace App\Users\Models\Scopes;

use App\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * A user assigned to locations only sees users that share one of them, plus
 * users without any location. A user without locations sees everyone.
 *
 * Everything is expressed in SQL (no separate lookup of the authenticated
 * user's locations), so applying the scope costs no extra round trip, and
 * scoped queries always see the current assignments.
 */
class LocationAccessScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $authenticatedUser = Auth::user();

        if (! $authenticatedUser instanceof User) {
            return;
        }

        $authenticatedUserId = $authenticatedUser->getKey();
        $userIdColumn = $model->qualifyColumn('id');

        $builder->where(function (Builder $query) use ($authenticatedUserId, $userIdColumn): void {
            // The authenticated user has no locations: no restriction.
            $query->whereNotExists(function ($query) use ($authenticatedUserId): void {
                $query->selectRaw('1')
                    ->from('location_user')
                    ->where('location_user.user_id', $authenticatedUserId);
            })->orWhereNotExists(function ($query) use ($userIdColumn): void {
                $query->selectRaw('1')
                    ->from('location_user')
                    ->whereColumn('location_user.user_id', $userIdColumn);
            })->orWhereExists(function ($query) use ($authenticatedUserId, $userIdColumn): void {
                $query->selectRaw('1')
                    ->from('location_user')
                    ->whereColumn('location_user.user_id', $userIdColumn)
                    ->whereIn('location_user.location_id', function ($query) use ($authenticatedUserId): void {
                        $query->select('location_id')
                            ->from('location_user as authenticated_locations')
                            ->where('authenticated_locations.user_id', $authenticatedUserId);
                    });
            });
        });
    }
}
