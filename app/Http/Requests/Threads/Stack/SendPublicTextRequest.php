<?php

namespace App\Http\Requests\Threads\Stack;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Services\Stacks\PublicTextChecks;
use Illuminate\Foundation\Http\FormRequest;

class SendPublicTextRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'max:' . PublicTextChecks::MAX_LENGTH], 'revision' => ['required', 'integer']];
    }
}
