<?php

namespace App\Events\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkAddEventParticipantsRequest extends FormRequest
{
    public const MAX_USERS = 200;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Bounded input; existence is checked once for the whole array (one COUNT query)
            // instead of one query per element (PERF-001).
            'user_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_USERS, 'exists:users,id'],
            'user_ids.*' => ['integer', 'distinct'],
            'status' => ['sometimes', Rule::in(['registered', 'attended', 'cancelled', 'no_show'])],
            'registered_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'force' => ['sometimes', 'boolean'],
            'apply_to_future_occurrences' => ['sometimes', 'boolean'],
        ];
    }
}
