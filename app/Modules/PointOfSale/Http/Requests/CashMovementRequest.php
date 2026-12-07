<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use App\Modules\PointOfSale\Models\PosCashMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CashMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) ($this->user()?->can('pos.shift.own') || $this->user()?->can('pos.approve'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(array_keys(PosCashMovement::KINDS))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'reason' => ['required', 'string', 'max:255'],
            'account_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['amount.gt' => 'The amount must be above zero.', 'reason.required' => 'Say what the cash was for.'];
    }
}
