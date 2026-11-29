<?php

namespace App\Users\Http\Requests;

use App\Users\Models\Group;
use App\Users\Models\User;
use App\Users\Services\OrganizationAccessService;
use App\Users\Support\PrivilegeGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $group = $this->route('group');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                'alpha_dash:ascii',
                Rule::unique('groups', 'name')->ignore($group?->id),
            ],
            'label' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'right_ids' => ['sometimes', 'array'],
            'right_ids.*' => ['integer', 'exists:rights,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $actor = $this->user();
            $group = $this->route('group');

            if ($actor instanceof User && $group instanceof Group && PrivilegeGuard::groupExceedsActor($actor, $group)) {
                $validator->errors()->add('group', 'You cannot modify a group that carries rights you do not hold.');

                return;
            }

            if (! $this->has('right_ids')) {
                return;
            }

            $rightIds = collect($this->input('right_ids', []))
                ->filter(fn ($rightId): bool => $rightId !== null && $rightId !== '')
                ->map(fn ($rightId): int => (int) $rightId)
                ->unique()
                ->values();

            $this->rejectDisabledRights($validator, $rightIds);
            $this->rejectUngrantableRights($validator, $rightIds);
        });
    }

    private function rejectDisabledRights(Validator $validator, Collection $rightIds): void
    {
        $disabledRightIds = app(OrganizationAccessService::class)
            ->disabledRightIds($rightIds, $this->user()?->organization_id);

        if ($disabledRightIds->isNotEmpty()) {
            $validator->errors()->add(
                'right_ids',
                'The selected rights include rights disabled for this organization.'
            );
        }
    }

    private function rejectUngrantableRights(Validator $validator, Collection $rightIds): void
    {
        $actor = $this->user();

        if ($actor instanceof User && ! PrivilegeGuard::canGrantRights($actor, $rightIds)) {
            $validator->errors()->add('right_ids', 'You cannot grant rights you do not hold.');
        }
    }
}
