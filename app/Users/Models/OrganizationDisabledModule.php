<?php

namespace App\Users\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A platform-level switch that turns a whole module (a key of
 * config('organization-access.right_groups')) off for one organization.
 * It takes precedence over every group right. Managed only via
 * `php artisan organization:modules:set`.
 */
#[Fillable(['organization_id', 'module'])]
class OrganizationDisabledModule extends Model
{
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
