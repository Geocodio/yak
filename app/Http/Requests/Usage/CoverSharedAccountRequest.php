<?php

namespace App\Http\Requests\Usage;

use App\Actions\CoverSharedAccount;
use App\Models\ClaudeAccount;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class CoverSharedAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User $user */
        $user = $this->user();
        /** @var ClaudeAccount $shared */
        $shared = $this->route('account');
        $cover = ClaudeAccount::query()->find($this->integer('account_id'));

        return $cover !== null && app(CoverSharedAccount::class)->canCover($user, $shared, $cover);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'integer'],
        ];
    }
}
