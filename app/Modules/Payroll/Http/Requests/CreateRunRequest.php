<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CreateRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('payroll.run');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'pay_group_id' => ['required', 'integer'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'pay_date' => ['required', 'date', 'after_or_equal:period_start'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'pay_group_id.required' => 'Choose a pay group.',
            'period_end.after_or_equal' => 'The period must end on or after it starts.',
            'pay_date.after_or_equal' => 'The pay date cannot be before the period starts.',
        ];
    }
}
