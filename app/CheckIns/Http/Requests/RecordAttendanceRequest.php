<?php

namespace App\CheckIns\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RecordAttendanceRequest extends FormRequest
{
    public const MAX_MEMBERS = 300;

    public function authorize(): bool
    {
        // Overriding a refused verdict needs its own right; a request without overrides is covered by the route middleware.
        return $this->input('allow_override', []) === [] || (bool) $this->user()?->hasRight('checkins.override');
    }

    public function rules(): array
    {
        return [
            'attended' => ['present', 'array', 'max:'.self::MAX_MEMBERS],
            'attended.*' => ['integer', 'distinct'],
            'absent' => ['sometimes', 'array', 'max:'.self::MAX_MEMBERS],
            'absent.*' => ['integer', 'distinct'],
            'allow_override' => ['sometimes', 'array'],
            'allow_override.*' => ['integer', 'distinct', 'in_array:attended.*'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (array_intersect($this->ids('attended'), $this->ids('absent')) !== []) {
                $validator->errors()->add('absent', 'A member cannot be both attended and absent.');
            }

            if ($this->ids('attended') === [] && $this->ids('absent') === []) {
                $validator->errors()->add('attended', 'Provide at least one attended or absent member.');
            }
        });
    }

    /**
     * @return array<int, int>
     */
    public function ids(string $key): array
    {
        return array_values(array_map('intval', (array) $this->input($key, [])));
    }
}
