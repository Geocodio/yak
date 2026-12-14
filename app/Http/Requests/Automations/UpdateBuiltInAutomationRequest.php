<?php

namespace App\Http\Requests\Automations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A built-in job works for the whole team, so only an admin changes it.
 */
class UpdateBuiltInAutomationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'on' => ['sometimes', 'boolean'],
            'excludedRepositories' => ['sometimes', 'array', 'max:1000'],
            'excludedRepositories.*' => ['string', Rule::exists('repositories', 'slug')],
        ];
    }
}
