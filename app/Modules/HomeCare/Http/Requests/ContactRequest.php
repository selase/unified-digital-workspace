<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'relationship' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:64', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:phone'],
            'is_emergency' => ['sometimes', 'boolean'],
            'may_receive_updates' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the contact\'s name.',
            'phone.required_without' => 'Give a phone number or an email address.',
            'email.required_without' => 'Give a phone number or an email address.',
        ];
    }
}
