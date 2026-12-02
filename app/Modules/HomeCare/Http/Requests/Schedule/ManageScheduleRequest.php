<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests\Schedule;

use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One request for the small setup forms; the form is told apart by the `form` field. */
final class ManageScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.schedule.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->input('form')) {
            'settings' => [
                'timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
                'weekly_overtime_minutes' => ['nullable', 'integer', 'min:60', 'max:6000'],
                'window_weeks' => ['required', 'integer', 'min:2', 'max:26'],
            ],
            'type' => [
                'name' => ['required', 'string', 'max:255'],
                'default_minutes' => ['required', 'integer', 'min:15', 'max:720'],
                'required_skill_id' => ['nullable', 'integer'],
                'required_credential_type_id' => ['nullable', 'integer'],
                'is_active' => ['sometimes', 'boolean'],
            ],
            'skill' => ['name' => ['required', 'string', 'max:120']],
            'caregiver' => ['employee_id' => ['required', 'integer'], 'is_active' => ['required', 'boolean']],
            'employee_skills' => ['employee_id' => ['required', 'integer'], 'skill_ids' => ['nullable', 'array'], 'skill_ids.*' => ['integer']],
            'availability' => [
                'employee_id' => ['required', 'integer'], 'weekday' => ['required', 'integer', 'between:0,6'],
                'starts_at' => ['required', 'date_format:H:i'], 'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            ],
            'exception' => [
                'employee_id' => ['required', 'integer'], 'on_date' => ['required', 'date'], 'is_available' => ['required', 'boolean'],
                'starts_at' => ['nullable', 'required_if:is_available,1', 'date_format:H:i'],
                'ends_at' => ['nullable', 'required_if:is_available,1', 'date_format:H:i', 'after:starts_at'],
                'reason' => ['nullable', 'string', 'max:255'],
            ],
            default => ['form' => ['required', 'in:settings,type,skill,caregiver,employee_skills,availability,exception']],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'timezone.in' => 'Choose a valid timezone.',
            'ends_at.after' => 'The end time must be after the start time.',
            'name.required' => 'Enter a name.',
        ];
    }
}
