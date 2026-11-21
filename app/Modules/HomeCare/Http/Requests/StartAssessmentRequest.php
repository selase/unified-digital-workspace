<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests;

use App\Modules\HomeCare\Models\HcAssessment;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

final class StartAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.clinical');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(HcAssessment::TYPES))],
            'assessed_on' => ['required', 'date'],
            'assessor_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'type.in' => 'Choose the type of assessment.',
            'assessed_on.required' => 'Enter the assessment date.',
        ];
    }
}
