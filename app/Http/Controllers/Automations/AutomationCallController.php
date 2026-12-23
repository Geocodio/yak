<?php

namespace App\Http\Controllers\Automations;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\Automations\AutomationRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The secret address of an automation that another tool calls. The body, up to 16 KB, reaches the agent as data from outside.
 */
class AutomationCallController extends Controller
{
    public const BODY_LIMIT_BYTES = 16384;

    public const CALLS_PER_HOUR = 30;

    public function __invoke(Request $request, string $token, AutomationRunner $runner): JsonResponse
    {
        $automation = Automation::query()
            ->where('call_token_hash', hash('sha256', $token))
            ->where('trigger', AutomationTrigger::Call)
            ->where('is_active', true)
            ->first();

        abort_if($automation === null, 404);

        if (strlen($request->getContent()) > self::BODY_LIMIT_BYTES) {
            return response()->json(['message' => 'The body is larger than 16 KB.'], 413);
        }

        $key = "automation-call:{$automation->id}";

        if (RateLimiter::tooManyAttempts($key, self::CALLS_PER_HOUR)) {
            return response()->json(['message' => 'Too many calls this hour.'], 429);
        }

        // Right after the release that began to ask GitHub, a run would be skipped for good. The caller can send it again.
        // When GitHub did not let Yak read the repository, the skipped run says so to the owner.
        if ($runner->awaitsFirstRead($automation)) {
            return response()->json(['message' => 'Yak is still reading on GitHub who can open the repository. Try again in a minute.'], 503, ['Retry-After' => '60']);
        }

        RateLimiter::hit($key, 3600);

        $body = $request->getContent();
        $decoded = json_decode($body, true);
        $incidentKey = is_array($decoded) && is_scalar($decoded['key'] ?? null) ? mb_substr((string) $decoded['key'], 0, 64) : null;
        // A call is like its schedule: one run in each repository the automation works in.
        $runs = $runner->startFor($automation, AutomationRunReason::Call, $body === '' ? null : $body, incidentKey: $incidentKey, stepsInBackground: true);
        $started = array_values(array_filter($runs, fn (AutomationRun $run): bool => $run->state !== AutomationRunState::Skipped));

        return response()->json(['run' => ($started[0] ?? $runs[0] ?? null)?->id, 'runs' => array_map(fn (AutomationRun $run): int => $run->id, $runs), 'state' => $started === [] ? 'skipped' : 'started'], 202);
    }
}
