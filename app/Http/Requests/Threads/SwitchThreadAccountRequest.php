<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class SwitchThreadAccountRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['claude_account_id' => ['required', 'integer']];
    }
}
