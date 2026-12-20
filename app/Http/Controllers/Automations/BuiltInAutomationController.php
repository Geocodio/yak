<?php

namespace App\Http\Controllers\Automations;

use App\Channels\Sentry\SentryPolicy;
use App\Enums\BuiltInAutomation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Automations\UpdateBuiltInAutomationRequest;
use App\Http\Requests\Automations\UpdateSentryPolicyRequest;
use App\Http\Resources\BuiltInAutomationData;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BuiltInAutomationController extends Controller
{
    public function update(UpdateBuiltInAutomationRequest $request, BuiltInAutomation $builtIn, BuiltInAutomations $builtIns): RedirectResponse
    {
        $validated = $request->validated();

        if (array_key_exists('on', $validated)) {
            $builtIns->switch($builtIn, $request->boolean('on'));
        }

        if (array_key_exists('excludedRepositories', $validated)) {
            $builtIns->exclude($builtIn, array_values($validated['excludedRepositories']));
        }

        if ($builtIn === BuiltInAutomation::SentryIssues) {
            SyncSentryAlertsJob::dispatchForAll();
        }

        return back();
    }

    public function updateSentryPolicy(UpdateSentryPolicyRequest $request): RedirectResponse
    {
        SentryPolicy::saveGlobal($request->validated());
        app(BuiltInAutomations::class)->syncSentryDailyLimit(SentryPolicy::global()->values['dailyLimit']);
        SyncSentryAlertsJob::dispatchForAll();

        return back();
    }

    public function runs(Request $request, BuiltInAutomation $builtIn): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return response()->json(['runs' => BuiltInAutomationData::runs($builtIn, $user, 100)]);
    }
}
