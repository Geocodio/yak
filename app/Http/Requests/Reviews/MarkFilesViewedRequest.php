<?php

namespace App\Http\Requests\Reviews;

use Illuminate\Foundation\Http\FormRequest;

class MarkFilesViewedRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // GitHub shows at most 3000 files of a pull request.
            'paths' => ['required', 'array', 'max:3000'],
            'paths.*' => ['required', 'string', 'max:4096'],
            'is_viewed' => ['required', 'boolean'],
        ];
    }
}
