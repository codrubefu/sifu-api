<?php

namespace App\Users\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Minimal organization data for unauthenticated lookups (login screen).
 * Never exposes banking/fiscal data or document counters.
 */
class PublicOrganizationResource extends JsonResource
{
    /** Keeps numeric shade keys (\"50\"…\"950\") inside style_settings as an object. */
    public bool $preserveKeys = true;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'url' => $this->url,
            'name' => $this->name,
            // Optional UI theme; null means the SPA uses its default style.
            'style_settings' => $this->style_settings,
        ];
    }
}
