<?php

namespace App\Http\Requests\Automations;

use App\Services\Automations\AutomationMemoryFile;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A person's edit of the memory of an automation: the text, and the version they started from.
 */
class UpdateAutomationMemoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'base_number' => ['present', 'nullable', 'integer', 'min:0'],
            'content' => ['present', 'nullable', 'string', 'max:' . AutomationMemoryFile::MAX_CHARACTERS],
        ];
    }
}
