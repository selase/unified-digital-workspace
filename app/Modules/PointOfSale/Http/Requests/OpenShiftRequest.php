<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class OpenShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.shift.own');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'register_id' => ['required', 'integer'],
            'opening_float' => ['required', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['register_id.required' => 'Choose a till.', 'opening_float.required' => 'Enter the cash in the drawer at the start, or 0.'];
    }
}
