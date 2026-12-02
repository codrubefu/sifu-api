<?php

namespace App\Users\Http\Controllers\Api;

use App\CustomFields\Http\Resources\CustomFieldValueResource;
use App\CustomFields\Services\CustomFieldDefinitionService;
use App\CustomFields\Services\CustomFieldValueService;
use App\Events\Http\Resources\EventOccurrenceResource;
use App\Events\Http\Resources\TrainingGroupResource;
use App\Events\Models\Event;
use App\Events\Services\MemberActivityService;
use App\Service\Http\Resources\ServiceResource;
use App\Users\Http\Controllers\Controller;
use App\Users\Http\Requests\UpdateMePasswordRequest;
use App\Users\Http\Resources\UserDocumentResource;
use App\Users\Http\Resources\UserGradeResource;
use App\Users\Http\Resources\UserResource;
use App\Users\Models\Scopes\LocationAccessScope;
use App\Users\Models\User;
use App\Users\Models\UserDocument;
use App\Users\Services\OrganizationAccessService;
use App\Users\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MeController extends Controller
{
    private const CUSTOM_FIELD_ENTITY_TYPE = 'users';

    public function __construct(
        private readonly CustomFieldDefinitionService $customFieldDefinitions,
        private readonly CustomFieldValueService $customFieldValues,
        private readonly OrganizationAccessService $organizationAccess,
        private readonly MemberActivityService $memberActivity,
    ) {}

    private function resolveSubject(Request $request): User
    {
        $childId = $request->query('child_id');

        if (blank($childId)) {
            return $request->user();
        }

        return User::query()
            ->withoutGlobalScope(LocationAccessScope::class)
            ->where('id', (int) $childId)
            ->where('parent_user_id', $request->user()->id)
            ->where('organization_id', $request->user()->organization_id)
            ->firstOrFail();
    }

    public function show(Request $request): UserResource
    {
        $subject = $this->resolveSubject($request);

        return (new UserResource($this->organizationAccess->loadUserAccessRelations($subject)))
            ->withDisabledModules($this->organizationAccess->disabledModulesForOrganization($subject->organization_id));
    }

    public function children(Request $request): AnonymousResourceCollection
    {
        return UserResource::collection(
            User::query()
                ->withoutGlobalScope(LocationAccessScope::class)
                ->where('parent_user_id', $request->user()->id)
                ->where('organization_id', $request->user()->organization_id)
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get()
        );
    }

    public function updatePassword(UpdateMePasswordRequest $request): JsonResponse
    {
        $request->user()->update([
            'password' => $request->validated('password'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.',
            'data' => null,
        ]);
    }

    public function customFields(Request $request): AnonymousResourceCollection
    {
        $user = $this->resolveSubject($request);
        $organizationId = (int) $user->organization_id;
        $fields = $this->customFieldDefinitions->forEntityType($organizationId, self::CUSTOM_FIELD_ENTITY_TYPE);
        $values = $this->customFieldValues
            ->valuesForEntity($organizationId, self::CUSTOM_FIELD_ENTITY_TYPE, (int) $user->id)
            ->keyBy('custom_field_id');

        return CustomFieldValueResource::collection(
            $fields->map(fn ($field) => [
                'field' => $field,
                'value' => $values->get($field->id),
            ])->values()
        );
    }

    /**
     * `period=upcoming` (not yet ended, soonest first) or `period=past` (ended, newest first);
     * without `period` all sessions are listed newest first.
     */
    public function events(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'period' => ['sometimes', 'nullable', Rule::in(MemberActivityService::PERIODS)],
        ]);

        $occurrences = $this->memberActivity->occurrences(
            $this->resolveSubject($request),
            $validated['period'] ?? null,
            Event::trainingGroupFilterFrom($request),
            Pagination::perPage($request, 15),
        );

        return EventOccurrenceResource::collection($occurrences);
    }

    /**
     * Attendance counters and the next expected session; `child_id` works like on the other /me endpoints.
     */
    public function attendanceSummary(Request $request): JsonResponse
    {
        $summary = $this->memberActivity->attendanceSummary($this->resolveSubject($request));
        $summary['next_occurrence'] = $summary['next_occurrence']
            ? new EventOccurrenceResource($summary['next_occurrence'])
            : null;

        return response()->json(['data' => $summary]);
    }

    /**
     * Training groups ("grupe") the subject belongs to; `child_id` works like on the other /me endpoints.
     */
    public function trainingGroups(Request $request): AnonymousResourceCollection
    {
        $groups = $this->resolveSubject($request)
            ->trainingGroups()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return TrainingGroupResource::collection($groups);
    }

    public function services(Request $request): AnonymousResourceCollection
    {
        $services = $this->resolveSubject($request)
            ->services()
            ->orderByDesc('service_user.created_at')
            ->paginate(Pagination::perPage($request, 15));

        return ServiceResource::collection($services);
    }

    public function grades(Request $request): AnonymousResourceCollection
    {
        $subject = $this->resolveSubject($request);

        return UserGradeResource::collection(
            $subject->userGrades()->with('grade')->latest('obtained_at')->latest('id')->paginate(Pagination::perPage($request, 15))
        );
    }

    public function documents(Request $request): AnonymousResourceCollection
    {
        $subject = $this->resolveSubject($request);

        $documents = UserDocument::query()
            ->with(['uploader', 'location', 'versions'])
            ->where('user_id', $subject->id)
            ->where('organization_id', $subject->organization_id)
            ->where('status', '!=', UserDocument::STATUS_DELETED)
            ->latest()
            ->paginate(Pagination::perPage($request, 15));

        return UserDocumentResource::collection($documents);
    }

    public function downloadDocument(Request $request, UserDocument $document): StreamedResponse
    {
        $actor = $request->user();
        $owner = $document->user;

        abort_unless(
            (int) $document->organization_id === (int) $actor->organization_id
                && $document->status !== UserDocument::STATUS_DELETED
                && ((int) $document->user_id === (int) $actor->id || (int) $owner?->parent_user_id === (int) $actor->id),
            403
        );

        return Storage::disk($document->disk)->download($document->path, $document->original_name);
    }
}
