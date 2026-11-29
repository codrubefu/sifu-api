<?php

namespace App\Users\Http\Requests;

use App\Events\Support\InstructorScope;
use App\Users\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AssignGradeRequest extends FormRequest
{
    public const MAX_USERS = 300;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_USERS],
            'user_ids.*' => ['integer', 'distinct'],
            'obtained_at' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $ids = array_map('intval', $this->input('user_ids', []));
            // Organization/location scopes on User, plus the instructor scope: every id must be visible to the actor.
            $visible = app(InstructorScope::class)->members(User::query(), $this->user())
                ->whereIn('users.id', $ids)
                ->pluck('users.id')
                ->map(fn ($id): int => (int) $id)
                ->flip();

            foreach ($ids as $index => $id) {
                if (! $visible->has($id)) {
                    $validator->errors()->add("user_ids.{$index}", 'The selected member is invalid.');
                }
            }
        });
    }
}
