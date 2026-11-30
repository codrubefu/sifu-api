<?php

namespace App\Users\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Minimal member card for GET /users/search/user-code (SEC-004): enough to identify the
 * member and their access status at the front desk, without contact data, push tokens,
 * groups or the service history exposed by UserResource.
 */
class UserCodeSearchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_code' => $this->user_code,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'active' => $this->active,
            'active_grade' => $this->whenLoaded('activeUserGrade', fn () => $this->activeUserGrade?->grade?->only(['id', 'name'])),
            'active_services' => $this->whenLoaded('activeServices', fn () => $this->activeServices
                ->map(fn ($service): array => ['id' => $service->id, 'name' => $service->name])
                ->values()
                ->all()),
            'has_active_service' => $this->whenLoaded('activeServices', fn () => $this->activeServices->isNotEmpty()),
        ];
    }
}
