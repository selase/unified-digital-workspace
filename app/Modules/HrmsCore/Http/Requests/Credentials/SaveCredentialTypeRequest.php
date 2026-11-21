<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Http\Requests\Credentials;

use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveCredentialTypeRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in(array_keys(CredentialType::CATEGORIES))],
            'requires_expiry' => ['sometimes', 'boolean'],
            'is_required' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the credential type a name.',
            'category.in' => 'Choose a category from the list.',
        ];
    }
}
