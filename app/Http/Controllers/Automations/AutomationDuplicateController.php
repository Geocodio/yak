<?php

namespace App\Http\Controllers\Automations;

use App\Enums\AutomationTrigger;
use App\Enums\StartMode;
use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\AutomationVersions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Copies an automation as a custom one of the person: a draft that is off, with the prompt, steps, guardrails,
 * outcomes and repositories of the original. A built-in job has no time of day, so its copy runs daily at 08:00 until
 * the person changes it.
 */
class AutomationDuplicateController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(Request $request, Automation $automation, AutomationVersions $versions): RedirectResponse
    {
        $user = $this->authorizeChange($request, $automation);
        $isBuiltIn = $automation->built_in !== null;
        $schedule = AutomationSchedule::normalize($isBuiltIn ? ['every' => 'day', 'at' => '08:00'] : $automation->schedule);

        $copy = Automation::query()->create([
            'name' => mb_substr("{$automation->name} (copy)", 0, 120),
            'prompt' => $automation->prompt,
            'trigger' => $isBuiltIn ? AutomationTrigger::Time : $automation->trigger,
            'schedule' => $isBuiltIn ? $schedule : $automation->schedule,
            'check' => $isBuiltIn ? null : $automation->check,
            'event_trigger' => $isBuiltIn ? null : $automation->event_trigger,
            'daily_limit' => $isBuiltIn ? AutomationSchedule::dailyLimit($schedule) : $automation->daily_limit,
            'timezone' => $automation->timezone ?? (string) config('app.timezone', 'UTC'),
            'repository' => $automation->repository,
            'repository_mode' => $automation->repository_mode,
            'repositories' => $automation->repositories,
            'repository_notes' => $automation->repository_notes,
            'steps' => $automation->steps,
            'guardrails' => $automation->guardrails,
            'outcomes' => $automation->outcomes,
            'start_mode' => StartMode::Draft,
            'claude_account_id' => $automation->claude_account_id,
            'model' => $automation->model,
            'effort' => $automation->effort,
            'is_private' => true,
            'is_draft' => true,
            'is_active' => false,
            'tell_user_ids' => [$user->id],
            'allowed_writes' => [],
            'created_by_user_id' => $user->id,
        ]);

        $versions->snapshot($copy, $user, 'Copied from ' . $automation->name);

        return redirect()->route('automations.show', $copy);
    }
}
