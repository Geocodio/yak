<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationBoard\BoardValueData;
use App\Http\Resources\AutomationPageData;
use App\Models\Automation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page of one automation: the board, its memory, its runs and what they did. Built from the models, without an outside call;
 * counts, the chart and the cost load after the first paint.
 */
class AutomationPageController extends Controller
{
    use AuthorizesAutomation;

    public function show(Request $request, Automation $automation): Response
    {
        $user = $this->authorizeRead($request, $automation);

        return Inertia::render('Automations/Show', [
            ...AutomationPageData::for($automation, $user),
            'counts' => Inertia::defer(fn (): array => BoardValueData::counts($automation, $user), 'board'),
            'value' => Inertia::defer(fn (): array => BoardValueData::value($automation, $user), 'board'),
            'cost' => Inertia::defer(fn (): ?array => BoardValueData::cost($automation, $user), 'board'),
        ]);
    }
}
