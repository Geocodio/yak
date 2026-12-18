<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class ApplyReviewFixesRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repo' => ['nullable', 'string', 'max:255'],
            'findings' => ['required', 'array', 'min:1', 'max:50'],
            'findings.*' => ['integer'],
        ];
    }
}
