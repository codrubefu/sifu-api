<?php

namespace App\Events\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CancelEventOccurrenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = trim((string) $this->validated('reason', ''));

        return $reason === '' ? null : $reason;
    }
}
