<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use App\Modules\PointOfSale\Support\Presets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'preset' => ['required', Rule::in(Presets::TYPES)],
            'register_name' => ['required', 'string', 'max:80'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'preset.required' => 'Choose the kind of business.',
            'register_name.required' => 'Name your first till, for example "Front counter".',
        ];
    }
}
