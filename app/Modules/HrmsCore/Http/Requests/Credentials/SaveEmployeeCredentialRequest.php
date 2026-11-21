<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Http\Requests\Credentials;

use Illuminate\Foundation\Http\FormRequest;

final class SaveEmployeeCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('hrms.credentials.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer'],
            'credential_type_id' => ['required', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:issued_on'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'document' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_id.required' => 'Choose an employee.',
            'credential_type_id.required' => 'Choose the credential type.',
            'expires_on.after_or_equal' => 'The expiry date cannot be before the issue date.',
            'document.max' => 'The document must be 5 MB or smaller.',
            'document.mimes' => 'Upload a PDF, JPG or PNG file.',
        ];
    }
}
