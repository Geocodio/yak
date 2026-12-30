<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SaveAskAccountRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

class AskAccountController extends Controller
{
    /** The next question runs on the new account. A question that runs now ends on the old one. */
    public function update(SaveAskAccountRequest $request, #[CurrentUser] User $person): RedirectResponse
    {
        $person->forceFill(['ask_claude_account_id' => $request->validated('account_id')])->save();

        return back();
    }
}
