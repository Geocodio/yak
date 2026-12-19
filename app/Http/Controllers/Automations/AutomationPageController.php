<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner: board
 */
class AutomationPageController extends Controller
{
    use AuthorizesAutomation;

    public function show(Request $request, Automation $automation): Response
    {
        $this->authorizeRead($request, $automation);

        return Inertia::render('Automations/Show', [
            'automation' => ['id' => $automation->public_id, 'name' => $automation->name],
        ]);
    }
}
