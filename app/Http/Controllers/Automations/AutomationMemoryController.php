<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: lifecycle
 */
class AutomationMemoryController extends Controller
{
    use AuthorizesAutomation;

    public function show(Request $request, Automation $automation, string $repository): Response
    {
        $this->authorizeRead($request, $automation);

        abort(501);
    }

    public function update(Request $request, Automation $automation, string $repository): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }

    public function restore(Request $request, Automation $automation, string $repository, AutomationMemoryVersion $memoryVersion): Response
    {
        $this->authorizeChange($request, $automation);

        abort(501);
    }
}
