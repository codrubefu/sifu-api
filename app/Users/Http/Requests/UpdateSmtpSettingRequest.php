<?php

namespace App\Users\Http\Requests;

use App\Users\Support\SmtpHostGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSmtpSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'host' => ['sometimes', 'required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! SmtpHostGuard::isAllowed((string) $value)) {
                    $fail('The SMTP host is not allowed (private, loopback or reserved address).');
                }
            }],
            'port' => ['sometimes', 'required', 'integer', Rule::in(SmtpHostGuard::ALLOWED_PORTS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'encryption' => ['nullable', Rule::in(['tls', 'ssl'])],
            'from_address' => ['sometimes', 'required', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
