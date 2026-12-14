<?php

namespace App\Http\Requests\Threads;

use Illuminate\Foundation\Http\FormRequest;

class UpdateThreadDraftRequest extends FormRequest
{
    /** The same limit a sent message has. */
    public const MAX_LENGTH = 20000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['present', 'nullable', 'string', 'max:' . self::MAX_LENGTH],
            'append' => ['sometimes', 'boolean'],
        ];
    }
}
