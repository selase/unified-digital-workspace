<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use App\Modules\Payroll\Models\PayItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('payroll.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(array_keys(PayItem::KINDS))],
            'calc' => ['required', Rule::in([PayItem::CALC_FIXED, PayItem::CALC_PERCENT])],
            'base' => ['required', Rule::in(array_keys(PayItem::BASES))],
            'amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'pay_group_id' => ['nullable', 'integer'],
            'is_taxable' => ['sometimes', 'boolean'],
            'is_pensionable' => ['sometimes', 'boolean'],
            'auto_apply' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.regex' => 'The code can use letters, numbers, dashes and underscores only.',
            'amount.required' => 'Enter an amount, or a percentage for a percent item.',
        ];
    }
}
