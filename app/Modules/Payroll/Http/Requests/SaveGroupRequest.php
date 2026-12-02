<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use App\Modules\Payroll\RulePacks\RulePackRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('payroll.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'currency' => ['required', 'string', 'size:3'],
            'rule_pack' => ['required', Rule::in(app(RulePackRegistry::class)->keys())],
            'basis' => ['required', Rule::in(['salaried', 'hourly', 'visit_hours'])],
            'overtime_hours' => ['nullable', 'numeric', 'min:1', 'max:168'],
            'overtime_percent' => ['nullable', 'numeric', 'min:100', 'max:500'],
            'separate_approver' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the pay group a name.',
            'currency.size' => 'Use a three-letter currency code such as GHS or USD.',
            'rule_pack.in' => 'Choose one of the available rule packs.',
            'basis.in' => 'Choose salaried or hourly.',
            'overtime_percent.min' => 'Overtime pays at least 100% of the hourly rate.',
        ];
    }
}
