<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use App\Modules\Payroll\Models\PayrollSettings;
use Illuminate\Foundation\Http\FormRequest;

final class SaveLedgerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('payroll.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_fill_keys(array_keys(PayrollSettings::FIELDS), ['required', 'integer']);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return array_map(fn (string $label): string => 'Choose the account for: '.mb_strtolower($label).'.', array_combine(
            array_map(fn (string $field): string => $field.'.required', array_keys(PayrollSettings::FIELDS)),
            PayrollSettings::FIELDS,
        ));
    }
}
