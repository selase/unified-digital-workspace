<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests\Schedule;

use Illuminate\Foundation\Http\FormRequest;

final class SaveTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.schedule.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'visit_type_uuid' => ['required', 'string'],
            'weekdays' => ['required', 'array', 'min:1'],
            'weekdays.*' => ['integer', 'between:0,6'],
            'starts_at' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:720'],
            'interval_weeks' => ['required', 'integer', 'min:1', 'max:8'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'default_employee_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'weekdays.required' => 'Choose at least one day of the week.',
            'ends_on.after_or_equal' => 'The end date cannot be before the start date.',
            'starts_at.date_format' => 'Enter the start time as hours and minutes.',
        ];
    }
}
