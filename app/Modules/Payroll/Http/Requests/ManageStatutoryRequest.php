<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use App\Modules\Payroll\Models\PayrollContributionRule;
use App\Modules\Payroll\Models\PayrollTaxTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One request for the tax table and contribution forms; the route decides which rules apply. */
final class ManageStatutoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('payroll.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'payroll.setup.tax-tables.store' => [
                'name' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:24', 'regex:/^[A-Za-z0-9_-]+$/'],
                'period' => ['required', Rule::in(array_keys(PayrollTaxTable::PERIODS))], 'effective_from' => ['required', 'date'], 'bands' => ['required', 'string', 'max:2000'],
            ],
            'payroll.setup.contributions.store' => [
                'name' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:24', 'regex:/^[A-Za-z0-9_-]+$/'],
                'party' => ['required', Rule::in(array_keys(PayrollContributionRule::PARTIES))], 'rate' => ['required', 'numeric', 'gt:0', 'max:100'],
                'base' => ['required', Rule::in(array_keys(PayrollContributionRule::BASES))], 'ceiling' => ['nullable', 'numeric', 'gt:0', 'max:100000000'],
                'pre_tax' => ['sometimes', 'boolean'], 'effective_from' => ['required', 'date'], 'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            ],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.regex' => 'The code can only use letters, numbers, dashes and underscores.', 'rate.gt' => 'Enter a rate above zero.', 'rate.max' => 'A rate cannot be more than 100%.',
            'effective_to.after_or_equal' => 'The end date cannot be before the start date.', 'bands.required' => 'Enter the tax bands, one per line.',
        ];
    }
}
