<?php

namespace App\Http\Controllers\Automations;

use App\Enums\BuiltInAutomation;
use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Brings a built-in automation back to Yak's version: its prompt, steps, guardrails and outcomes, as a new version.
 * Its switch, its repositories and its notes stay as they are.
 */
class AutomationResetController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(Request $request, Automation $automation, AutomationVersions $versions, BuiltInAutomations $builtIns): RedirectResponse
    {
        $user = $this->authorizeChange($request, $automation);
        $builtIn = BuiltInAutomation::tryFrom((string) $automation->built_in);
        abort_if($builtIn === null, 422, 'Only the automations that Yak ships have a version of Yak to go back to.');

        $versions->save($automation, $builtIns->yaksVersion($builtIn), $user, "Reset to Yak's version");

        return back();
    }
}
