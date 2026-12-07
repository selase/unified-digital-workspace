<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Requests;

use App\Modules\PointOfSale\Services\MomoPromptService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A basket to be paid by a mobile money prompt. Same basket rules as a counter sale, without payments. */
final class StartMomoPromptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('pos.sell');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $basket = array_filter((new CompleteSaleRequest)->rules(), fn (string $key): bool => ! str_starts_with($key, 'payments'), ARRAY_FILTER_USE_KEY);

        return [
            ...$basket,
            'phone' => ['required', 'string', 'max:20'],
            'provider' => ['required', Rule::in(array_keys(MomoPromptService::PROVIDERS))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...(new CompleteSaleRequest)->messages(),
            'phone.required' => "Enter the customer's mobile money number.",
            'provider.required' => 'Choose the network.',
        ];
    }
}
