<?php

namespace App\Users\Models\Concerns;

use App\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

trait BelongsToAuthenticatedOrganization
{
    protected static function bootBelongsToAuthenticatedOrganization(): void
    {
        // Shared/global rows (NULL organization_id) are visible to every tenant,
        // so a tenant user must never be able to change or delete them.
        static::updating(fn (Model $model) => static::guardSharedRow($model));
        static::deleting(fn (Model $model) => static::guardSharedRow($model));

        static::addGlobalScope('authenticated_organization', function (Builder $builder): void {
            $authenticatedUser = Auth::user();

            if (! $authenticatedUser instanceof User || $authenticatedUser->organization_id === null) {
                return;
            }

            $model = $builder->getModel();

            if (! $model instanceof Model) {
                return;
            }

            $builder->where(function (Builder $query) use ($model, $authenticatedUser): void {
                $query->where($model->qualifyColumn('organization_id'), $authenticatedUser->organization_id)
                    ->orWhereNull($model->qualifyColumn('organization_id'));
            });
        });
    }

    protected static function guardSharedRow(Model $model): void
    {
        $authenticatedUser = Auth::user();

        if (! $authenticatedUser instanceof User || $authenticatedUser->organization_id === null) {
            return;
        }

        if ($model->exists && $model->getOriginal('organization_id') === null) {
            abort(403, 'Shared resource is read-only.');
        }
    }
}
