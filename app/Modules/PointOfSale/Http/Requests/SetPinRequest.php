<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SetPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.approve');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['pin' => ['required', 'digits_between:4,6', 'confirmed']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['pin.digits_between' => 'Use a PIN of 4 to 6 digits.', 'pin.confirmed' => 'The two PINs do not match.'];
    }
}
