<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationEffect;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: ledger
 */
class AutomationEffectController extends Controller
{
    use AuthorizesAutomation;

    public function undo(Request $request, Automation $automation, AutomationEffect $effect): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }
}
