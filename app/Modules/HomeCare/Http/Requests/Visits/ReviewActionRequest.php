<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests\Visits;

use Illuminate\Foundation\Http\FormRequest;

/** One request for the coordinator's review actions; the route decides which rules apply. */
final class ReviewActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.visits.review');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'home-care.review.approve' => ['note' => ['nullable', 'string', 'max:1000']],
            'home-care.review.adjust' => ['minutes' => ['required', 'integer', 'min:0', 'max:1440'], 'note' => ['required', 'string', 'max:1000']],
            'home-care.review.reject', 'home-care.incidents.close' => ['note' => ['required', 'string', 'max:1000']],
            'home-care.review.manual' => [
                'date' => ['required', 'date'], 'in_time' => ['required', 'date_format:H:i'], 'out_time' => ['required', 'date_format:H:i'], 'reason' => ['required', 'string', 'max:1000'],
            ],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'note.required' => 'Write a short note saying why.', 'reason.required' => 'Say why you are recording this by hand.',
            'minutes.required' => 'Enter the minutes to pay and bill.',
        ];
    }
}
