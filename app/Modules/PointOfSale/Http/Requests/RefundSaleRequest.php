<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use App\Modules\PointOfSale\Services\ReturnService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Lines are keyed by the sale line id: `lines[12][quantity]`, `lines[12][restock]`. */
final class RefundSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'lines.*.restock' => ['sometimes', 'boolean'],
            'method' => ['required', Rule::in(ReturnService::REFUND_METHODS)],
            'reference' => ['nullable', 'string', 'max:120'],
            'approval_user_id' => ['nullable', 'string', 'max:64'],
            'approval_pin' => ['nullable', 'string', 'max:6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['lines.required' => 'Choose what is being returned.', 'method.required' => 'Choose how the money goes back.'];
    }
}
