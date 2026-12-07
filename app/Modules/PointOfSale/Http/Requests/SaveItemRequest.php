<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SaveItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.items.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:64'],
            'price' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'tax_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'track_stock' => ['sometimes', 'boolean'],
            'opening_quantity' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'barcode' => ['nullable', 'string', 'max:64'],
            'quick_key_position' => ['nullable', 'integer', 'min:1', 'max:200'],
            'is_visible' => ['sometimes', 'boolean'],
            'sold_by_weight' => ['sometimes', 'boolean'],
            'prescription_only' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the item a name.',
            'price.required' => 'Enter the price the till charges.',
            'price.min' => 'The price cannot be negative.',
        ];
    }
}
