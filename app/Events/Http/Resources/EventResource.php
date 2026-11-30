<?php

namespace App\Events\Http\Resources;

use App\Service\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'location_id' => $this->location_id,
            'instructor_id' => $this->instructor_id,
            'category' => new EventCategoryResource($this->whenLoaded('category')),
            'title' => $this->title,
            'description' => $this->description,
            // Free-text fallback location label (used for ad-hoc events without a structured location).
            // Not to be confused with `location` below, which is the resolved `location_id` relation.
            'location_text' => $this->location,
            'location' => $this->whenLoaded('location', fn () => $this->getRelation('location')
                ? ['id' => $this->getRelation('location')->id, 'name' => $this->getRelation('location')->name]
                : null),
            'instructor' => $this->whenLoaded('instructor', fn () => $this->getRelation('instructor')
                ? [
                    'id' => $this->getRelation('instructor')->id,
                    'name' => trim($this->getRelation('instructor')->first_name.' '.$this->getRelation('instructor')->last_name),
                ]
                : null),
            // Training groups (audience) the event addresses.
            'training_groups' => $this->whenLoaded('trainingGroups', fn () => $this->getRelation('trainingGroups')
                ->sortBy([['sort_order', 'asc'], ['name', 'asc']])
                ->map(fn ($group): array => ['id' => $group->id, 'name' => $group->name, 'color' => $group->color])
                ->values()
                ->all()),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'recurrence_type' => $this->recurrence_type,
            'recurrence_days' => $this->recurrence_days,
            'monthly_day' => $this->monthly_day,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'requires_active_service' => $this->requires_active_service,
            'requires_payment' => $this->requires_payment,
            'payment_amount' => $this->payment_amount,
            'payment_type' => $this->payment_type,
            // Array<Array<Service summary>>: OR inside a group, AND between groups; ordered by group index.
            'service_groups' => $this->whenLoaded('serviceRequirements', fn () => $this->resource->serviceGroups()
                ->map(fn ($services) => $services->map(fn (Service $service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'type' => $service->type,
                    'price' => $service->price,
                    'currency' => $service->currency,
                    'max_accesses' => $service->max_accesses,
                    'is_active' => $service->is_active,
                ])->values()->all())
                ->values()
                ->all()),
            'max_participants' => $this->max_participants,
            'status' => $this->status,
            'occurrences_count' => $this->whenCounted('occurrences'),
            'occurrences' => EventOccurrenceResource::collection($this->whenLoaded('occurrences')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->deleted_at,
        ];
    }
}
