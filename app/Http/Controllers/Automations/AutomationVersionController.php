<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationVersion;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: versions
 */
class AutomationVersionController extends Controller
{
    use AuthorizesAutomation;

    public function index(Request $request, Automation $automation): Response
    {
        $this->authorizeRead($request, $automation);

        abort(501);
    }

    public function restore(Request $request, Automation $automation, AutomationVersion $version): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }
}
