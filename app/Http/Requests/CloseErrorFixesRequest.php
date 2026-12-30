<?php

namespace App\Http\Requests;

use App\Services\Threads\ErrorFixes;
use Illuminate\Foundation\Http\FormRequest;

class CloseErrorFixesRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'threads' => ['required', 'array', 'max:' . ErrorFixes::QUIET_LIMIT],
            'threads.*' => ['string', 'max:64'],
        ];
    }
}
