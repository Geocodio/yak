<?php

namespace App\Http\Requests\Ask;

use Illuminate\Foundation\Http\FormRequest;

class MarkAskSeenRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        // The newest question the person saw; everything before it was on the page too.
        return ['up_to' => ['required', 'integer', 'min:1']];
    }
}
