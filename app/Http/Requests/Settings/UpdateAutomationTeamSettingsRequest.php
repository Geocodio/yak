<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use App\Services\Automations\Guardrails;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The team defaults and ceilings of automations. Only an admin may change them.
 */
class UpdateAutomationTeamSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user?->isAdmin() === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = ['defaults' => ['required', 'array'], 'ceilings' => ['required', 'array'], 'defaults.event_batch' => ['sometimes', 'string', 'in:' . implode(',', Guardrails::EVENT_BATCHES)]];

        foreach (array_keys(Guardrails::DEFAULTS) as $key) {
            if ($key !== 'event_batch') {
                $rules["defaults.{$key}"] = ['sometimes', 'integer', 'min:1', 'max:1000'];
            }
        }

        foreach (array_keys(Guardrails::CEILINGS) as $key) {
            $rules["ceilings.{$key}"] = ['sometimes', 'integer', 'min:1', 'max:' . Guardrails::CEILINGS[$key]];
        }

        return $rules;
    }
}
