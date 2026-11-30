<?php

namespace App\Events\Http\Requests;

use App\Users\Support\OrganizationScopedExistsRule;
use Illuminate\Foundation\Http\FormRequest;

class SyncTrainingGroupMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_ids' => ['present', 'array'],
            'user_ids.*' => ['integer', 'distinct', OrganizationScopedExistsRule::makeOwnedOnly('users', 'id', $this->user()?->organization_id)],
        ];
    }
}
