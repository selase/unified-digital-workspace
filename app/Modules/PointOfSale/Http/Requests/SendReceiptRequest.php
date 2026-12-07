<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SendReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ]{9,20}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['email.email' => 'Enter a valid email address.', 'phone.regex' => 'Enter a phone number using digits only.'];
    }
}
