<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use App\Modules\PointOfSale\Models\PosPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A sale sent by the till. Amounts are whole minor units; quantities are thousandths. */
final class CompleteSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'register_id' => ['required', 'integer'],
            'client_reference' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.pos_item_id' => ['required', 'integer'],
            'lines.*.quantity_thousandths' => ['required', 'integer', 'min:1', 'max:100000000'],
            'lines.*.discount' => ['nullable', 'array'],
            'lines.*.discount.type' => ['required_with:lines.*.discount', Rule::in(['amount', 'percent'])],
            'lines.*.discount.value' => ['required_with:lines.*.discount', 'integer', 'min:0'],
            'basket_discount' => ['nullable', 'array'],
            'basket_discount.type' => ['required_with:basket_discount', Rule::in(['amount', 'percent'])],
            'basket_discount.value' => ['required_with:basket_discount', 'integer', 'min:0'],
            'contact_id' => ['nullable', 'integer'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required', Rule::in(array_keys(PosPayment::METHODS))],
            'payments.*.amount' => ['required', 'integer', 'min:0'],
            'payments.*.tendered' => ['nullable', 'integer', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'approval' => ['nullable', 'array'],
            'approval.user_id' => ['required_with:approval', 'string'],
            'approval.pin' => ['required_with:approval', 'string', 'max:6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.required' => 'The basket is empty.',
            'payments.required' => 'Take a payment for this sale.',
            'client_reference.uuid' => 'The till sent a sale without a valid reference. Refresh the page and try again.',
        ];
    }
}
