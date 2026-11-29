<?php

namespace App\Users\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('grades', 'name')->ignore($this->route('grade'))->where('organization_id', $this->user()?->organization_id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'min_months_in_previous_grade' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
            'min_attendances_since_previous_grade' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
