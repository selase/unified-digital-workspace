<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests\Schedule;

use Illuminate\Foundation\Http\FormRequest;

/** One request for the visit actions; the route decides which rules apply. */
final class ManageVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.schedule.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'home-care.visits.store' => [
                'visit_type_uuid' => ['required', 'string'], 'date' => ['required', 'date'], 'time' => ['required', 'date_format:H:i'],
                'minutes' => ['required', 'integer', 'min:15', 'max:720'], 'notes' => ['nullable', 'string', 'max:1000'],
            ],
            'home-care.visits.reschedule' => [
                'date' => ['required', 'date'], 'time' => ['required', 'date_format:H:i'], 'minutes' => ['required', 'integer', 'min:15', 'max:720'],
                'override' => ['sometimes', 'boolean'], 'override_reason' => ['nullable', 'string', 'max:500'],
            ],
            'home-care.visits.cancel' => ['reason' => ['required', 'string']],
            'home-care.visits.assign' => [
                'employee_id' => ['required', 'integer'], 'override' => ['sometimes', 'boolean'], 'override_reason' => ['nullable', 'string', 'max:500'],
            ],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => 'Choose why the visit is cancelled.', 'time.date_format' => 'Enter the time as hours and minutes.'];
    }
}
