<?php

namespace App\Users\Http\Controllers\Api;

use App\Users\Support\Pagination;
use App\Users\Http\Controllers\Controller;
use App\Users\Http\Requests\AssignGradeRequest;
use App\Users\Http\Requests\StoreGradeRequest;
use App\Users\Http\Requests\StoreUserGradeRequest;
use App\Users\Http\Requests\UpdateGradeRequest;
use App\Users\Http\Requests\UpdateUserGradeRequest;
use App\Users\Http\Resources\GradeResource;
use App\Users\Http\Resources\UserGradeResource;
use App\Users\Http\Resources\UserResource;
use App\Users\Models\Grade;
use App\Users\Models\User;
use App\Users\Models\UserGrade;
use App\Users\Services\GradeExamService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class GradeController extends Controller
{
    public function __construct(private readonly GradeExamService $exams) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $grades = Grade::query()
            ->withCount('users')
            ->when($request->boolean('with_trashed'), fn (Builder $query) => $query->withTrashed())
            ->when($request->boolean('only_trashed'), fn (Builder $query) => $query->onlyTrashed())
            ->when($request->string('search')->isNotEmpty(), function (Builder $query) use ($request): void {
                $search = $request->string('search')->toString();
                $query->where(fn (Builder $query) => $query->where('name', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%"));
            })
            ->when($request->filled('is_active'), fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderByRaw('position is null')
            ->orderBy('position')
            ->orderBy('name')
            ->paginate(Pagination::perPage($request, 15));

        return GradeResource::collection($grades);
    }

    public function store(StoreGradeRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['position'] ??= $this->exams->nextPosition();
        $grade = Grade::query()->create($data);

        return (new GradeResource($grade->loadCount('users')))->response()->setStatusCode(201);
    }

    public function show(Grade $grade): GradeResource
    {
        return new GradeResource($grade->loadCount('users'));
    }

    public function update(UpdateGradeRequest $request, Grade $grade): GradeResource
    {
        $grade->update($request->validated());

        return new GradeResource($grade->loadCount('users'));
    }

    public function destroy(Grade $grade): JsonResponse
    {
        $grade->delete();

        return response()->json(status: 204);
    }

    public function users(Request $request, Grade $grade): AnonymousResourceCollection
    {
        $activeGradeIds = $this->exams->currentGradeRows()
            ->select('user_grades.user_id')
            ->where('user_grades.grade_id', $grade->id);

        $users = User::query()
            ->with(['userGrades' => function ($query) use ($grade): void {
                $query->where('grade_id', $grade->id)->latest('obtained_at')->latest('id')->limit(1);
            }])
            ->whereIn('users.id', $activeGradeIds)
            ->when($request->string('search')->isNotEmpty(), function (Builder $query) use ($request): void {
                $search = $request->string('search')->toString();
                $query->where(fn (Builder $query) => $query
                    ->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('user_code', 'like', "%{$search}%"));
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(Pagination::perPage($request, 15));

        return UserResource::collection($users);
    }

    public function candidates(Request $request, Grade $grade): JsonResponse
    {
        $page = $this->exams->candidates($grade, $request->user(), $request->string('search')->toString(), Pagination::perPage($request, 50));

        return response()->json([
            'data' => $page->getCollection()->map(fn (User $member): array => [
                'id' => $member->id,
                'first_name' => $member->first_name,
                'last_name' => $member->last_name,
                'user_code' => $member->user_code,
                'email' => $member->email,
            ] + $member->getAttribute('exam'))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function assign(AssignGradeRequest $request, Grade $grade): JsonResponse
    {
        $data = $request->validated();
        $created = $this->exams->assign($grade, array_map('intval', $data['user_ids']), $data['obtained_at'], $data['description'] ?? null, $request->user());

        return UserGradeResource::collection($created)->response()->setStatusCode(201);
    }

    public function userIndex(User $user): AnonymousResourceCollection
    {
        $this->ensureUserOrganization($user);

        return UserGradeResource::collection($user->userGrades()->with('grade')->latest('obtained_at')->latest('id')->paginate(15));
    }

    public function userStore(StoreUserGradeRequest $request, User $user): JsonResponse
    {
        $this->ensureUserOrganization($user);
        $data = $request->validated();
        $data['user_id'] = $user->id;
        $data['created_by'] = $request->user()?->id;

        $userGrade = UserGrade::query()->create($data)->load('grade');

        return (new UserGradeResource($userGrade))->response()->setStatusCode(201);
    }

    public function userShow(User $user, UserGrade $userGrade): UserGradeResource
    {
        $this->ensureUserGrade($user, $userGrade);

        return new UserGradeResource($userGrade->load('grade'));
    }

    public function userUpdate(UpdateUserGradeRequest $request, User $user, UserGrade $userGrade): UserGradeResource
    {
        $this->ensureUserGrade($user, $userGrade);
        $userGrade->update($request->validated());

        return new UserGradeResource($userGrade->load('grade'));
    }

    public function userDestroy(User $user, UserGrade $userGrade): JsonResponse
    {
        $this->ensureUserGrade($user, $userGrade);
        $userGrade->delete();

        return response()->json(status: 204);
    }

    private function ensureUserOrganization(User $user): void
    {
        abort_unless((int) $user->organization_id === (int) request()->user()?->organization_id, 404);
    }

    private function ensureUserGrade(User $user, UserGrade $userGrade): void
    {
        $this->ensureUserOrganization($user);
        abort_unless((int) $userGrade->user_id === (int) $user->id && (int) $userGrade->organization_id === (int) $user->organization_id, 404);
    }
}
