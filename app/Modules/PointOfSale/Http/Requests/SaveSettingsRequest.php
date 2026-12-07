<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use App\Modules\PointOfSale\Support\Presets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'preset' => ['required', Rule::in(Presets::TYPES)],
            'features' => ['sometimes', 'array'],
            'features.*' => ['boolean'],
            'prices_include_tax' => ['sometimes', 'boolean'],
            'cash_rounding' => ['sometimes', Rule::in(['none', 'ten_pesewas'])],
            'discount_limit_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'refunds_need_approval' => ['sometimes', 'boolean'],
            'receipt_header' => ['nullable', 'string', 'max:500'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
            'receipt_width' => ['sometimes', Rule::in(['58', '80', 58, 80])],
            'auto_print' => ['sometimes', 'boolean'],
            'difference_alert' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'accounts' => ['sometimes', 'array'],
            'accounts.*' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'preset.required' => 'Choose the kind of business.',
            'preset.in' => 'Choose one of the listed kinds of business.',
            'discount_limit_percent.max' => 'The discount limit cannot be above 100%.',
        ];
    }
}
