<?php

namespace App\Http\Requests\Threads;

use App\Enums\DecisionPick;
use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PickThreadVariantRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * `text` says how to mix the two variants and is only read for a mix.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'pick' => ['required', Rule::enum(DecisionPick::class)],
            'text' => ['required_if:pick,mix', 'nullable', 'string', 'min:1', 'max:2000'],
        ];
    }
}
