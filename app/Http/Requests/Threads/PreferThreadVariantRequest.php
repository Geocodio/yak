<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreferThreadVariantRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * `variant` is null to take a preference back.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['variant' => ['present', 'nullable', Rule::in(['a', 'b'])]];
    }
}
