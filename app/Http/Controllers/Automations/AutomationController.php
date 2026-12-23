<?php

namespace App\Http\Controllers\Automations;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Http\Requests\Automations\StoreAutomationRequest;
use App\Http\Requests\Automations\UpdateAutomationRequest;
use App\Http\Resources\AutomationRowData;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Automation;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationDraft;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\AutomationSwitch;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class AutomationController extends Controller
{
    public function __construct(private readonly AutomationAccess $access) {}

    public function store(StoreAutomationRequest $request, AutomationDraft $draft, AutomationVersions $versions): RedirectResponse
    {
        $user = $this->user($request);
        $columns = $request->columns();

        if (isset($columns['text'])) {
            $automation = $draft->fromText($user, $columns['text'], Arr::except($columns, 'text'));

            return redirect()->route('automations.index')->with('draftId', $automation->public_id);
        }

        $automation = Automation::query()->create([
            'trigger' => AutomationTrigger::Time,
            'timezone' => config('app.timezone'),
            'is_private' => true,
            'tell_user_ids' => [$user->id],
            'allowed_writes' => [],
            'created_by_user_id' => $user->id,
            'name' => '',
            'prompt' => '',
        ]);
        $versions->save($automation, $columns, $user, 'Created');

        return redirect()->route('automations.show', $automation);
    }

    public function update(UpdateAutomationRequest $request, Automation $automation, AutomationVersions $versions): RedirectResponse
    {
        abort_unless($this->access->canChange($automation, $this->user($request)), 403);
        $versions->save($automation, $request->columns(), $this->user($request));

        return redirect()->route('automations.show', $automation);
    }

    public function destroy(Request $request, Automation $automation): RedirectResponse
    {
        $this->authorizeStop($request, $automation);
        // A built-in comes back from its own settings when its row is gone, so it is switched off, never deleted.
        abort_if($automation->built_in !== null, 422, 'A built-in automation cannot be deleted. Turn it off instead.');
        $automation->delete();

        return redirect()->route('automations.index');
    }

    public function toggle(Request $request, Automation $automation, AutomationSwitch $switch, BuiltInAutomations $builtIns): RedirectResponse
    {
        $this->authorizeStop($request, $automation);
        $builtIn = BuiltInAutomation::tryFrom((string) $automation->built_in);

        // A built-in runs for the team on the triggers Yak keeps for it, so its switch is the one of the list, not a hand-over to the person who flips it.
        if ($builtIn !== null) {
            abort_unless($this->access->canChange($automation, $this->user($request)), 403);
            $builtIns->switch($builtIn, $request->validate(['on' => ['required', 'boolean']])['on']);

            if ($builtIn === BuiltInAutomation::SentryIssues) {
                SyncSentryAlertsJob::dispatchForAll();
            }

            return back();
        }

        $validated = $request->validate(['on' => ['required', 'boolean'], 'revision' => ['nullable', 'string', 'max:40'], 'allowedWrites' => ['sometimes', 'array', 'max:50'], 'allowedWrites.*' => ['string', 'max:300'], 'isPrivate' => ['sometimes', 'boolean'], 'timezone' => ['nullable', Rule::in(AutomationSchedule::timezones())]]);

        if (! $validated['on']) {
            $switch->turnOff($automation);

            return back();
        }

        $token = $switch->turnOn(
            $automation,
            $this->user($request),
            $validated['revision'] ?? null,
            $validated['allowedWrites'] ?? [],
            mayIssueCallAddress: ! EnsureNotDesktopSession::isDesktopSession($request),
            isPrivate: isset($validated['isPrivate']) ? (bool) $validated['isPrivate'] : null,
            timezone: $validated['timezone'] ?? null,
        );

        return back()->with('callUrl', $token === null ? null : route('webhooks.automations', $token));
    }

    public function runNow(Request $request, Automation $automation, AutomationRunner $runner, AutomationSwitch $switch, ThreadAccess $threadAccess): RedirectResponse
    {
        $validated = $request->validate(['revision' => ['nullable', 'string', 'max:40']]);
        $user = $this->user($request);
        $ready = $switch->readyForTry($automation, $user, $validated['revision'] ?? null);
        $run = $runner->start($ready, AutomationRunReason::Manual, pressedBy: $user, repository: $runner->tryRepository($ready, $user), stepsInBackground: true);

        if ($run->state === AutomationRunState::Running && $run->thread !== null) {
            $started = back()->with('success', 'It started a run.');

            return $threadAccess->canSee($user, $run->thread)
                ? $started->with('flashLink', ['label' => 'Open the thread', 'href' => route('threads.show', $run->thread)])
                : $started;
        }

        if ($run->state === AutomationRunState::Waiting) {
            return back()->with('success', 'It started a run. Its steps run first, then the thread opens.');
        }

        return back()->with('error', $run->headline ?? 'The run did not start. Try again.');
    }

    public function runs(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($this->access->visibleTo(Automation::query()->whereKey($automation->id), $this->user($request))->exists(), 404);
        abort_unless($this->access->mayReadDetails($automation, $this->user($request)), 403);

        $runs = $this->access->openRuns($automation, $this->user($request))->with('thread')->latest('id')->limit(100)->get();
        app(RepositoryPeople::class)->readFamilies($runs->pluck('thread'));

        return response()->json([
            'runs' => $runs->map(fn ($run): array => AutomationRowData::mark($run, $this->user($request)))->all(),
        ]);
    }

    private function authorizeStop(Request $request, Automation $automation): void
    {
        abort_unless($this->access->canStop($automation, $this->user($request)), 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
