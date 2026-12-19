<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: setup
 */
class AutomationSetupController extends Controller
{
    use AuthorizesAutomation;

    public function store(Request $request): Response
    {
        $this->automationUser($request);

        abort(501);
    }
}
