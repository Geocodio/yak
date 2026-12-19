<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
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

        $ownership->adopt($automation, $admin);

        return back()->with('success', "You adopted {$automation->name}. It runs in your name now.");
    }
}
