<?php

namespace App\Users\Http\Requests;

use App\Users\Models\User;
use App\Users\Support\OrganizationScopedExistsRule;
use App\Users\Support\PasswordPolicy;
use App\Users\Support\PrivilegeGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $user = $this->route('user');

        return [
            'user_code' => [
                'nullable',
                'string',
                'max:32',
                Rule::unique('users', 'user_code')
                    ->where('organization_id', $user?->organization_id)
                    ->ignore($user?->id),
            ],
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('users', 'phone')
                    ->where('organization_id', $user?->organization_id)
                    ->ignore($user?->id),
            ],
            'active' => ['sometimes', 'boolean'],
            'email' => [
                'sometimes',
                // Optional for users/clients (no email = no login); required for administrators.
                $this->is('api/administrators*') ? 'required' : 'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')
                    ->where('organization_id', $user?->organization_id)
                    ->ignore($user?->id),
            ],
            'parent_user_id' => [
                'nullable',
                'integer',
                OrganizationScopedExistsRule::make('users', 'id', $user?->organization_id),
                function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                    if ($user && (int) $value === (int) $user->id) {
                        $fail('A user cannot be their own parent.');
                    }
                },
            ],
            'password' => ['sometimes', 'nullable', 'string', PasswordPolicy::for($this->passwordPolicyType($user))],
            // Required when an account changes its own e-mail or password (SEC-006).
            'current_password' => ['sometimes', 'nullable', 'string'],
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

            $target = $this->route('user');

            if ($target instanceof User) {
                if (PrivilegeGuard::targetExceedsActor($actor, $target)) {
                    $validator->errors()->add('user', 'You cannot modify a user with higher privileges than yours.');

                    return;
                }

                if ($target->is($actor) && $this->changesOwnCredentials($target)
                    && ! Hash::check((string) $this->input('current_password'), (string) $target->password)) {
                    $validator->errors()->add('current_password', 'The current password is required to change your own e-mail address or password.');

                    return;
                }

                if ($target->is($actor) && $this->has('group_ids')) {
                    $requested = collect((array) $this->input('group_ids', []))->map(fn ($id): int => (int) $id)->unique()->sort()->values();
                    $current = $target->groups()->pluck('groups.id')->map(fn ($id): int => (int) $id)->sort()->values();

                    if ($requested->all() !== $current->all()) {
                        $validator->errors()->add('group_ids', 'You cannot change your own groups.');

                        return;
                    }
                }
            }

            if ($this->has('group_ids') && ! PrivilegeGuard::canGrantGroups($actor, (array) $this->input('group_ids', []))) {
                $validator->errors()->add('group_ids', 'You cannot grant rights you do not hold.');
            }
        });
    }

    /**
     * A stolen bearer token alone must not be enough to redirect password resets to
     * another inbox or to replace the password (persistent account takeover).
     */
    private function changesOwnCredentials(User $target): bool
    {
        $emailChanges = $this->has('email')
            && mb_strtolower(trim((string) $this->input('email'))) !== mb_strtolower(trim((string) $target->email));

        return $emailChanges || $this->filled('password');
    }

    private function passwordPolicyType(mixed $target): string
    {
        if ($this->is('api/administrators*')) {
            return 'administrator';
        }

        return $target instanceof User && $target->hasAnyRight(['users.manage', 'groups.manage'])
            ? 'administrator'
            : 'operator';
    }
}
