<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'payment_method' => ['required', Rule::in(['bank', 'momo', 'cash'])],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_name' => ['nullable', 'string', 'max:160'],
            'account_number' => ['nullable', 'string', 'max:64', 'regex:/^[0-9A-Za-z -]+$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'employee_id.required' => 'Choose an employee.',
            'pay_group_id.required' => 'Choose a pay group.',
            'payment_method.in' => 'Choose bank transfer, mobile money or cash.',
            'account_number.regex' => 'The account number can use letters, digits, spaces and dashes only.',
        ];
    }
}
