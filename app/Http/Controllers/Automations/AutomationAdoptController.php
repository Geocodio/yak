<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\Automation;
use App\Services\Automations\AutomationOwnership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Owner: handoff
 */
class AutomationAdoptController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(Request $request, Automation $automation, AutomationOwnership $ownership): RedirectResponse
    {
        $admin = $this->authorizeRead($request, $automation);
        abort_unless($admin->isAdmin(), 403);

        $token = $ownership->adopt($automation, $admin, mayIssueCallAddress: ! EnsureNotDesktopSession::isDesktopSession($request));

        return back()->with('success', "You adopted {$automation->name}. It runs in your name now." . ($token === null ? '' : ' It has a new call address: give it to the tool that calls it.'))
            ->with('callUrl', $token === null ? null : route('webhooks.automations', $token));
    }
}
