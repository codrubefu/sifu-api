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

#[Fillable(['event_id', 'occurrence_date', 'start_datetime', 'end_datetime', 'status', 'cancellation_reason', 'organization_id'])]
class EventOccurrence extends Model
{
    use BelongsToAuthenticatedOrganization;
    use HasFactory;
    use LogsModelChanges;
    use SetsOrganizationFromAuthenticatedUser;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_occurrence_user')->using(EventParticipant::class)->withPivot(['id', 'status', 'registered_at', 'notes', 'access_override', 'invoice_number', 'invoiced_at'])->withTimestamps();
    }

    public function activeParticipants(): BelongsToMany
    {
        return $this->participants()->wherePivotIn('status', ['registered', 'attended']);
    }

    protected function casts(): array
    {
        return ['occurrence_date' => 'date:Y-m-d', 'start_datetime' => 'datetime', 'end_datetime' => 'datetime'];
    }
}
