<?php

namespace App\Http\Controllers;

use App\Actions\CoverSharedAccount;
use App\Http\Requests\Usage\CoverSharedAccountRequest;
use App\Models\ClaudeAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Starts and ends a person's cover of a shared Claude account that waits for its usage limit.
 */
class UsageCoverController extends Controller
{
    public function store(CoverSharedAccountRequest $request, ClaudeAccount $account, CoverSharedAccount $covers): RedirectResponse
    {
        abort_unless($covers->start($account, ClaudeAccount::query()->findOrFail($request->integer('account_id'))), 409);

        return back();
    }

    public function destroy(Request $request, ClaudeAccount $account, CoverSharedAccount $covers): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($covers->canStop($user, $account), 403);

        $covers->stop($account);

        return back();
    }
}
