<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationSuggestion;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: ledger
 */
class AutomationSuggestionController extends Controller
{
    use AuthorizesAutomation;

    public function accept(Request $request, Automation $automation, AutomationSuggestion $suggestion): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }

    public function dismiss(Request $request, Automation $automation, AutomationSuggestion $suggestion): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }
}
