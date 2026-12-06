<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class RaiseThreadDecisionRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'request_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ];
    }
}
