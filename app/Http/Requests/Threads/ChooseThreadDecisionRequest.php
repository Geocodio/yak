<?php

namespace App\Http\Requests\Threads;

use App\Enums\DecisionChoice;
use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChooseThreadDecisionRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['choice' => ['required', Rule::enum(DecisionChoice::class)]];
    }
}
