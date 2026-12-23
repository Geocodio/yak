<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationAttention;
use App\Services\Automations\AutomationHandOff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Owner: handoff
 */
class AutomationDraftController extends Controller
{
    use AuthorizesAutomation;

    public function start(Request $request, Automation $automation, AutomationDraft $draft, AutomationHandOff $handOff, AutomationAttention $attention): RedirectResponse
    {
        $person = $this->authorizeChange($request, $automation);
        abort_unless($draft->automation_id === $automation->id && app(AutomationAccess::class)->mayOpenDraft($person, $draft), 404);

        $handOff->startDraft($draft, $person);
        $attention->attended($automation);

        return back()->with('success', 'Thread started.');
    }

    public function skip(Request $request, Automation $automation, AutomationDraft $draft, AutomationHandOff $handOff, AutomationAttention $attention): RedirectResponse
    {
        $person = $this->authorizeChange($request, $automation);
        abort_unless($draft->automation_id === $automation->id && app(AutomationAccess::class)->mayOpenDraft($person, $draft), 404);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $handOff->skipDraft($draft, $person, $validated['reason'] ?? null);
        $attention->attended($automation);

        return back()->with('success', 'Draft skipped.');
    }
}
