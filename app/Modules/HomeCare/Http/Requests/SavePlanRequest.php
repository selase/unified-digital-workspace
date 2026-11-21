<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SavePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.clinical');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'goals' => ['nullable', 'string', 'max:4000'],
            'start_on' => ['nullable', 'date'],
            'review_on' => ['nullable', 'date', 'after_or_equal:start_on'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'review_on.after_or_equal' => 'The review date cannot be before the plan starts.',
        ];
    }
}
