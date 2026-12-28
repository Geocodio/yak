<?php

namespace App\Http\Requests\Ask;

use Illuminate\Foundation\Http\FormRequest;

class AskRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // The same key for a second try, so a lost answer never asks twice.
            'send_key' => ['nullable', 'uuid'],
            'question' => ['required', 'string', 'max:8000'],
            // The page the person has open, left out when they do not want Yak to see it.
            'page_path' => ['nullable', 'string', 'max:500', 'regex:~^/(?!/)[^\s]*$~'],
            // The question that failed or was stopped, which this one takes the place of.
            'instead_of' => ['nullable', 'integer'],
            'page_title' => ['nullable', 'string', 'max:200'],
        ];
    }
}
