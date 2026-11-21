<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests;

use App\Modules\HomeCare\Models\HcAssessment;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

final class SaveAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.clinical');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'answers' => ['nullable', 'array'],
            'answers.*.level' => ['nullable', Rule::in(array_keys(HcAssessment::LEVELS))],
            'answers.*.notes' => ['nullable', 'string', 'max:1000'],
            'summary' => ['nullable', 'string', 'max:4000'],
            'next_review_on' => ['nullable', 'date', 'after:today'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'answers.*.level.in' => 'Choose a level from the list.',
            'next_review_on.after' => 'The next review must be in the future.',
        ];
    }
}
