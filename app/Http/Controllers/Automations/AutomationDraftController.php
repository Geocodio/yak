<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationDraft;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: handoff
 */
class AutomationDraftController extends Controller
{
    use AuthorizesAutomation;

    public function start(Request $request, Automation $automation, AutomationDraft $draft): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }

    public function skip(Request $request, Automation $automation, AutomationDraft $draft): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }
}
