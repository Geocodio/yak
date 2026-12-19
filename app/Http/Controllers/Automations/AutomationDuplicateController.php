<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: builtins
 */
class AutomationDuplicateController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(Request $request, Automation $automation): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }
}
