<?php

namespace App\Http\Requests\Settings;

use App\Services\Push\PushEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = [];

        foreach (PushEvent::cases() as $event) {
            $rules[$event->value] = [Rule::requiredIf(! $this->has('dust_after_days')), 'boolean'];
        }

        $rules['dust_after_days'] = ['sometimes', 'integer', Rule::in([0, 3, 7, 14, 30])];

        return $rules;
    }
}
