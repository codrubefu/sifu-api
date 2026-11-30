<?php

namespace App\Users\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Users\Models\User;
use App\Users\Support\PrivilegeGuard;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Users\Support\OrganizationScopedExistsRule;
use App\Users\Support\PasswordPolicy;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_code' => [
                'nullable',
                'string',
                'max:32',
                Rule::unique('users', 'user_code')->where('organization_id', $this->user()?->organization_id),
            ],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'phone' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('users', 'phone')->where('organization_id', $this->user()?->organization_id),
            ],
            'active' => ['sometimes', 'boolean'],
            // Email is optional for users/clients: without email (and no phone) the
            // user simply cannot authenticate, since login is by email only.
            // Administrators still need an email to be able to sign in.
            'email' => [
                $this->is('api/administrators*') ? 'required' : 'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')->where('organization_id', $this->user()?->organization_id),
            ],
            'parent_user_id' => [
                'nullable',
                'integer',
                OrganizationScopedExistsRule::make('users', 'id', $this->user()?->organization_id),
            ],
            'password' => ['sometimes', 'nullable', 'string', PasswordPolicy::for($this->is('api/administrators*') ? 'administrator' : 'operator')],
            'notification_consents' => ['sometimes', 'array:sms,mail,push'],
            'notification_consents.*' => ['boolean'],
            'push_token' => ['nullable', 'string', 'max:2048'],
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['integer', OrganizationScopedExistsRule::makeOwnedOnly('groups', 'id', $this->user()?->organization_id)],
            // Club training groups (audience for events); grant no rights, so no PrivilegeGuard check.
            'training_group_ids' => ['sometimes', 'array'],
            'training_group_ids.*' => ['integer', 'distinct', OrganizationScopedExistsRule::makeOwnedOnly('training_groups', 'id', $this->user()?->organization_id)],
            'location_ids' => ['sometimes', 'array'],
            'location_ids.*' => ['integer', OrganizationScopedExistsRule::make('locations', 'id', $this->user()?->organization_id)],
            'service_ids' => ['sometimes', 'array'],
            'service_ids.*' => ['integer', OrganizationScopedExistsRule::make('services', 'id', $this->user()?->organization_id)],
            'services' => ['sometimes', 'array'],
            'services.*.id' => ['required_with:services', 'integer', OrganizationScopedExistsRule::make('services', 'id', $this->user()?->organization_id)],
            'services.*.start_date' => ['sometimes', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $actor = $this->user();

            if (! $actor instanceof User) {
                return;
            }

            if ($this->has('group_ids') && ! PrivilegeGuard::canGrantGroups($actor, (array) $this->input('group_ids', []))) {
                $validator->errors()->add('group_ids', 'You cannot grant rights you do not hold.');
            }
        });
    }
}
