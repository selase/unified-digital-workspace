<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class HoldBasketRequest extends FormRequest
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
            'label' => ['nullable', 'string', 'max:80'],
            'payload' => ['required', 'array'],
            'payload.lines' => ['required', 'array', 'min:1', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['payload.lines.required' => 'There is nothing in the basket to hold.'];
    }
}
