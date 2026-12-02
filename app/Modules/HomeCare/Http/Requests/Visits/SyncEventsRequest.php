<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests\Visits;

use App\Modules\HomeCare\Models\HcVisitEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SyncEventsRequest extends FormRequest
{
    public const MAX_BATCH = 100;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.visits.own');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'events' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'events.*.id' => ['required', 'string', 'max:64'],
            'events.*.visit' => ['required', 'string', 'max:64'],
            'events.*.kind' => ['required', Rule::in(HcVisitEvent::KINDS)],
            'events.*.occurred_at' => ['required', 'date'],
            'events.*.payload' => ['nullable', 'array'],
            'events.*.offline' => ['sometimes', 'boolean'],
        ];
    }
}
