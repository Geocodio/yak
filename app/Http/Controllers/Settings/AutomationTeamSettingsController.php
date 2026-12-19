<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Automations\Guardrails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner: list
 */
class AutomationTeamSettingsController extends Controller
{
    public function show(Guardrails $guardrails): Response
    {
        return Inertia::render('Settings/Automations', [
            'guardrails' => ['defaults' => $guardrails->defaults(), 'ceilings' => $guardrails->ceilings()],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort(501);
    }
}
