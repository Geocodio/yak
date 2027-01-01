<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewItemActionRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repo' => ['required', 'string', 'max:191'],
            'number' => ['required', 'integer', 'min:1'],
            'key' => ['required', 'string', 'max:64', 'regex:/^(finding|thread|review|comment):[0-9]+$/'],
            'action' => ['required', Rule::in(['fix', 'dismiss', 'retry', 'option', 'revert', 'undo'])],
            'hash' => ['nullable', 'string', 'max:64'],
            'option' => ['required_if:action,option', 'nullable', 'string', 'max:80'],
        ];
    }
}
