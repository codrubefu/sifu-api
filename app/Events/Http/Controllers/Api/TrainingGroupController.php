<?php

namespace App\Events\Http\Controllers\Api;

use App\Events\Http\Requests\StoreTrainingGroupRequest;
use App\Events\Http\Requests\SyncTrainingGroupMembersRequest;
use App\Events\Http\Requests\UpdateTrainingGroupRequest;
use App\Events\Http\Resources\TrainingGroupResource;
use App\Events\Models\TrainingGroup;
use App\Users\Http\Controllers\Controller;
use App\Users\Http\Resources\UserResource;
use App\Users\Models\User;
use App\Users\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class TrainingGroupController extends Controller
{
    #[OA\Get(
        path: '/training-groups',
        summary: 'List training groups',
        description: 'Club training groups (Începători, Adulți, Avansați...), ordered by sort_order then name. Not permission groups.',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        parameters: [
            new OA\QueryParameter(name: 'search', required: false, schema: new OA\Schema(type: 'string')),
            new OA\QueryParameter(name: 'is_active', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\QueryParameter(name: 'per_page', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'page', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Training groups list.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/TrainingGroup'))]))],
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        $groups = TrainingGroup::query()
            ->withCount(['members', 'events'])
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request): void {
                $search = $request->string('search')->toString();

                $query->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%"));
            })
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(Pagination::perPage($request, 50));

        return TrainingGroupResource::collection($groups);
    }

    #[OA\Post(
        path: '/training-groups',
        summary: 'Create training group',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/StoreTrainingGroupRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Training group created.', content: new OA\JsonContent(ref: '#/components/schemas/TrainingGroup')),
            new OA\Response(response: 422, description: 'Validation error (e.g. duplicate name in the organization).', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(StoreTrainingGroupRequest $request): JsonResponse
    {
        return (new TrainingGroupResource(TrainingGroup::query()->create($request->validated())->loadCount(['members', 'events'])))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/training-groups/{trainingGroup}',
        summary: 'Show training group',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        parameters: [new OA\PathParameter(name: 'trainingGroup', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Training group.', content: new OA\JsonContent(ref: '#/components/schemas/TrainingGroup'))],
    )]
    public function show(TrainingGroup $trainingGroup): TrainingGroupResource
    {
        return new TrainingGroupResource($trainingGroup->loadCount(['members', 'events']));
    }

    #[OA\Patch(
        path: '/training-groups/{trainingGroup}',
        summary: 'Update training group',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        parameters: [new OA\PathParameter(name: 'trainingGroup', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/StoreTrainingGroupRequest')),
        responses: [new OA\Response(response: 200, description: 'Training group updated.', content: new OA\JsonContent(ref: '#/components/schemas/TrainingGroup'))],
    )]
    public function update(UpdateTrainingGroupRequest $request, TrainingGroup $trainingGroup): TrainingGroupResource
    {
        $trainingGroup->update($request->validated());

        return new TrainingGroupResource($trainingGroup->loadCount(['members', 'events']));
    }

    #[OA\Delete(
        path: '/training-groups/{trainingGroup}',
        summary: 'Delete training group',
        description: 'Hard delete: memberships and event links are removed; events themselves are kept.',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        parameters: [new OA\PathParameter(name: 'trainingGroup', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 204, description: 'Deleted.')],
    )]
    public function destroy(TrainingGroup $trainingGroup): JsonResponse
    {
        DB::transaction(function () use ($trainingGroup): void {
            $trainingGroup->members()->detach();
            $trainingGroup->events()->detach();
            $trainingGroup->delete();
        });

        return response()->json(status: 204);
    }

    #[OA\Get(
        path: '/training-groups/{trainingGroup}/members',
        summary: 'List training group members',
        description: 'Members visible to the actor (organization and location access scopes apply).',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        parameters: [
            new OA\PathParameter(name: 'trainingGroup', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\QueryParameter(name: 'search', required: false, schema: new OA\Schema(type: 'string')),
            new OA\QueryParameter(name: 'per_page', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Members.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/User'))]))],
    )]
    public function members(Request $request, TrainingGroup $trainingGroup): AnonymousResourceCollection
    {
        $members = User::query()
            ->whereHas('trainingGroups', fn ($query) => $query->whereKey($trainingGroup->id))
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request): void {
                $search = $request->string('search')->toString();

                $query->where(fn ($query) => $query->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('user_code', 'like', "%{$search}%"));
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(Pagination::perPage($request, 50));

        return UserResource::collection($members);
    }

    #[OA\Put(
        path: '/training-groups/{trainingGroup}/members',
        summary: 'Replace training group members',
        description: 'Sync among the users the actor can see: listed users are added, visible members not listed are removed, members outside the actor\'s location access are left untouched. Users not visible to the actor → 422 on user_ids.',
        security: [['bearerAuth' => []]],
        tags: ['Training Groups'],
        parameters: [new OA\PathParameter(name: 'trainingGroup', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SyncTrainingGroupMembersRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Members updated.', content: new OA\JsonContent(ref: '#/components/schemas/TrainingGroup')),
            new OA\Response(response: 422, description: 'Validation error.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function syncMembers(SyncTrainingGroupMembersRequest $request, TrainingGroup $trainingGroup): TrainingGroupResource
    {
        $requested = collect($request->validated('user_ids'))->map(fn ($id): int => (int) $id)->unique()->values();

        // User global scopes restrict this to the users the actor may see (organization + locations).
        $visibleRequested = User::query()->whereIn('id', $requested)->pluck('id')->map(fn ($id): int => (int) $id);
        if ($visibleRequested->count() !== $requested->count()) {
            throw ValidationException::withMessages(['user_ids' => 'Some users are not available.']);
        }

        $visibleMembers = User::query()
            ->whereHas('trainingGroups', fn ($query) => $query->whereKey($trainingGroup->id))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id);

        DB::transaction(function () use ($trainingGroup, $requested, $visibleMembers): void {
            $trainingGroup->members()->detach($visibleMembers->diff($requested)->all());
            $trainingGroup->members()->syncWithoutDetaching($requested->all());
        });

        return new TrainingGroupResource($trainingGroup->loadCount(['members', 'events']));
    }
}
