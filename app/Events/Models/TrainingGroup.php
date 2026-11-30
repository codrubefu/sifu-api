<?php

namespace App\Events\Models;

use App\Users\Models\Concerns\BelongsToAuthenticatedOrganization;
use App\Users\Models\Concerns\LogsModelChanges;
use App\Users\Models\Concerns\SetsOrganizationFromAuthenticatedUser;
use App\Users\Models\Organization;
use App\Users\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A club training group ("grupă": Începători, Adulți, Avansați...). Not a permission group:
 * membership grants no rights. Events address one or more training groups (audience).
 */
#[Fillable(['organization_id', 'name', 'description', 'color', 'is_active', 'sort_order'])]
class TrainingGroup extends Model
{
    use BelongsToAuthenticatedOrganization;
    use HasFactory;
    use LogsModelChanges;
    use SetsOrganizationFromAuthenticatedUser;

    protected $attributes = ['is_active' => true, 'sort_order' => 0];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'training_group_user')->withTimestamps();
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_training_group')->withTimestamps();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }
}
