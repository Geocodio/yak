<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\DeleteAccountRequest;
use App\Models\ThreadListView;
use App\Models\User;
use App\Services\Automations\AutomationOwnership;
use App\Services\Threads\Secrets\ThreadSecrets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

class AccountController extends Controller
{
    public function destroy(DeleteAccountRequest $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        Auth::guard('web')->logout();

        Session::invalidate();
        Session::regenerateToken();

        // Personal views go with the account; shared ones stay for the team.
        ThreadListView::query()->where('user_id', $user->id)->where('is_shared', false)->delete();
        app(AutomationOwnership::class)->ownerLeaves($user);
        app(ThreadSecrets::class)->personLeaves($user);
        $user->delete();

        return redirect('/');
    }
}
