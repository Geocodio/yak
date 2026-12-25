<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationSuggestion;
use App\Services\Automations\AutomationSuggestions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person answers a suggestion of a run: accept applies it as their own change, dismiss closes it.
 */
class AutomationSuggestionController extends Controller
{
    use AuthorizesAutomation;

    public function accept(Request $request, Automation $automation, AutomationSuggestion $suggestion, AutomationSuggestions $suggestions): Response
    {
        $user = $this->authorizeChange($request, $automation);
        abort_unless($suggestion->automation_id === $automation->id, 404);
        $this->authorizeRun($user, $suggestion->run);

        $refusal = $suggestions->refusalToAccept($suggestion, $user);

        if ($refusal !== null) {
            abort($refusal[0], $refusal[1]);
        }

        if (! $suggestions->accept($suggestion, $user)) {
            return back()->with('error', 'Somebody answered this suggestion already.');
        }

        return back();
    }

    public function dismiss(Request $request, Automation $automation, AutomationSuggestion $suggestion, AutomationSuggestions $suggestions): Response
    {
        $user = $this->authorizeChange($request, $automation);
        abort_unless($suggestion->automation_id === $automation->id, 404);
        $this->authorizeRun($user, $suggestion->run);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        if (! $suggestions->dismiss($suggestion, $user, $data['reason'] ?? null)) {
            return back()->with('error', 'Somebody answered this suggestion already.');
        }

        return back();
    }
}
