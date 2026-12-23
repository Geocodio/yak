<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationEffect;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationLedger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes back an effect of a run. The work happens in a queued job; the page follows the action run.
 */
class AutomationEffectController extends Controller
{
    use AuthorizesAutomation;

    public function undo(Request $request, Automation $automation, AutomationEffect $effect, AutomationLedger $ledger): Response
    {
        $user = $this->authorizeChange($request, $automation);
        abort_unless($effect->automation_id === $automation->id && app(AutomationAccess::class)->openEffects($user, new Collection([$effect]))->isNotEmpty(), 404);

        $refusal = $ledger->refusalToUndo($effect);

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        $ledger->startUndo($effect, $user);

        return back();
    }
}
