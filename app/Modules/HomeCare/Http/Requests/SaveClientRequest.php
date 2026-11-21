<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests;

use App\Modules\HomeCare\Models\HcClient;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

final class SaveClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'full_name' => $this->isMethod('post') ? ['required', 'string', 'max:255'] : ['prohibited'],
            'date_of_birth' => ['nullable', 'date', 'before:tomorrow'],
            'gender' => ['nullable', 'string', 'max:16'],
            'phone' => ['nullable', 'string', 'max:64'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'directions' => ['nullable', 'string', 'max:2000'],
            'access_instructions' => ['nullable', 'string', 'max:2000'],
            'language' => ['nullable', 'string', 'max:64'],
            'care_needs' => ['nullable', 'string', 'max:4000'],
            'hazards' => ['nullable', 'array'],
            'hazards.*' => ['string', Rule::in(array_keys(HcClient::HAZARDS))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'full_name.required' => 'Enter the client\'s full name.',
            'date_of_birth.before' => 'The date of birth cannot be in the future.',
            'hazards.*.in' => 'Choose hazards from the list.',
        ];
    }
}
