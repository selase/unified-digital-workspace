<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class VoidSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'approval_user_id' => ['nullable', 'string', 'max:64'],
            'approval_pin' => ['nullable', 'string', 'max:6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => 'Say why the sale is being voided.'];
    }
}
