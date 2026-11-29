<?php

namespace App\Users\Http\Controllers\Api;

use App\Users\Http\Controllers\Controller;
use App\Users\Http\Resources\PublicOrganizationResource;
use App\Users\Models\Organization;
use Illuminate\Http\Request;

class OrganizationController extends Controller
{
    public function showBySlug(string $slug): PublicOrganizationResource
    {
        $organization = Organization::query()
            ->where('slug', $slug)
            ->firstOrFail();

        return PublicOrganizationResource::make($organization);
    }

    public function showByUrl(Request $request): PublicOrganizationResource
    {
        $request->validate([
            'url' => ['required', 'string'],
        ]);

        $normalized = rtrim(mb_strtolower(trim($request->query('url', ''))), '/');

        $organization = Organization::query()
            ->whereRaw('LOWER(url) = ?', [$normalized])
            ->orWhereRaw('LOWER(url) = ?', [$normalized.'/'])
            ->firstOrFail();

        return PublicOrganizationResource::make($organization);
    }
}
