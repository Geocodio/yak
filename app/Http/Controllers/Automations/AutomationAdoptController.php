<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: handoff
 */
class AutomationAdoptController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(Request $request, Automation $automation): Response
    {
        $this->authorizeRead($request, $automation);
        abort_unless($this->automationUser($request)->isAdmin(), 403);

        abort(501);
    }
}
