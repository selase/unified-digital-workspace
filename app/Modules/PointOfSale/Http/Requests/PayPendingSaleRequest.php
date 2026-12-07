<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PayPendingSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_filter((new CompleteSaleRequest)->rules(), fn (string $key): bool => str_starts_with($key, 'payments'), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['payments.required' => 'Take a payment for this sale.'];
    }
}
