<?php

namespace App\Users\Models;

use App\Users\Models\Concerns\BelongsToAuthenticatedOrganization;
use App\Users\Models\Concerns\LogsModelChanges;
use App\Users\Models\Concerns\SetsOrganizationFromAuthenticatedUser;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['organization_id', 'name', 'description', 'is_active', 'position', 'min_months_in_previous_grade', 'min_attendances_since_previous_grade'])]
class Grade extends Model
{
    use BelongsToAuthenticatedOrganization;
    use LogsModelChanges;
    use SetsOrganizationFromAuthenticatedUser;
    use SoftDeletes;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'position' => 'integer', 'min_months_in_previous_grade' => 'integer', 'min_attendances_since_previous_grade' => 'integer'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function userGrades(): HasMany
    {
        return $this->hasMany(UserGrade::class);
    }

    public function users(): HasManyThrough
    {
        return $this->hasManyThrough(User::class, UserGrade::class, 'grade_id', 'id', 'id', 'user_id');
    }
}
