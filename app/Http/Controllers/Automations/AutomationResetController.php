<?php

namespace App\Http\Controllers\Automations;

use App\Enums\BuiltInAutomation;
use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\Guardrails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Brings a built-in automation back to Yak's version: its prompt, steps, guardrails and outcomes, as a new version.
 * Its switch, its repositories, the limits of each repository and its notes stay as they are.
 */
class AutomationResetController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(Request $request, Automation $automation, AutomationVersions $versions, BuiltInAutomations $builtIns): RedirectResponse
    {
        $user = $this->authorizeChange($request, $automation);
        $builtIn = BuiltInAutomation::tryFrom((string) $automation->built_in);
        abort_if($builtIn === null, 422, 'Only the automations that Yak ships have a version of Yak to go back to.');

        $version = $builtIns->yaksVersion($builtIn);
        $ofRepositories = ($automation->guardrails ?? [])[Guardrails::REPOSITORIES] ?? null;

        // Each repository's own limits are a choice about that repository, not part of Yak's version, so a reset keeps them.
        if ($ofRepositories !== null) {
            $version['guardrails'] = [...($version['guardrails'] ?? []), Guardrails::REPOSITORIES => $ofRepositories];
        }

        $versions->save($automation, $version, $user, "Reset to Yak's version");

        return back();
    }
}
