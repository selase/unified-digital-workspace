<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SaveProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('payroll.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer'],
            'pay_group_id' => ['required', 'integer'],
            'basic_override' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'is_payable' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'employee_id.required' => 'Choose an employee.',
            'pay_group_id.required' => 'Choose a pay group.',
        ];
    }
}
