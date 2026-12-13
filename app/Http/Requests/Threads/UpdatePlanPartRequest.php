<?php

namespace App\Http\Requests\Threads;

use App\Enums\EffortLevel;
use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePlanPartRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'model' => ['sometimes', 'nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['sometimes', 'nullable', 'string', Rule::enum(EffortLevel::class)],
            'brief' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ];
    }
}
