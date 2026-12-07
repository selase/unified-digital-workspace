<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The current basket, priced by the server so the screen never shows its own sums. */
final class QuoteBasketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_filter((new CompleteSaleRequest)->rules(), fn (string $key): bool => str_starts_with($key, 'lines') || str_starts_with($key, 'basket_discount'), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['lines.required' => 'The basket is empty.'];
    }
}
