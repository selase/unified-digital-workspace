<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Requests;

use App\Modules\HomeCare\Models\HcCarePlanTask;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

final class TaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('homecare.clinical');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category' => ['required', Rule::in(array_keys(HcCarePlanTask::CATEGORIES))],
            'title' => ['required', 'string', 'max:255'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'frequency' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => 'Say what the task is.',
            'category.in' => 'Choose a task category from the list.',
        ];
    }
}
