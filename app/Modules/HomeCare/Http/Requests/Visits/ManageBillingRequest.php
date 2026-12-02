<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests\Visits;

use App\Modules\HomeCare\Models\HcServiceRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One request for the billing forms; the route decides which rules apply. */
final class ManageBillingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.billing');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'home-care.billing.drafts' => ['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']],
            'home-care.billing.rates.store' => [
                'visit_type_uuid' => ['required', 'string'], 'client_uuid' => ['nullable', 'string'], 'unit' => ['required', Rule::in(array_keys(HcServiceRate::UNITS))],
                'bill_rate' => ['required', 'numeric', 'gt:0', 'max:1000000'], 'effective_from' => ['required', 'date'],
            ],
            'home-care.billing.settings' => ['billing_increment_minutes' => ['required', 'integer', 'min:1', 'max:60']],
            'home-care.clients.billing' => ['contact_id' => ['nullable', 'integer'], 'reference' => ['nullable', 'string', 'max:255']],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'to.after_or_equal' => 'The end date cannot be before the start date.', 'bill_rate.gt' => 'Enter a rate greater than zero.',
            'visit_type_uuid.required' => 'Choose the visit type.', 'billing_increment_minutes.min' => 'The billing step must be at least one minute.',
        ];
    }
}
