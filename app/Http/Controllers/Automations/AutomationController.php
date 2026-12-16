<?php

namespace App\Http\Controllers\Automations;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Http\Requests\Automations\UpdateAutomationRequest;
use App\Http\Resources\AccountPickerData;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\BuiltInAutomationData;
use App\Http\Resources\Redesign\ConnectionsPageData;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationDraft;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\AutomationSwitch;
use App\Services\Automations\ConnectionToolKind;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionAccess;
use App\Services\Threads\ThreadAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AutomationController extends Controller
{
    public function __construct(private readonly AutomationAccess $access) {}

    public function index(Request $request, ConnectionAccess $connectionAccess, ConnectionToolKind $toolKind): Response
    {
        $user = $this->user($request);
        $automations = $this->access->visibleTo(Automation::query(), $user)->with('createdBy:id,name')->orderByDesc('is_draft')->orderBy('name')->get();

        $repositories = Repository::query()->where('is_active', true)->selectable()->orderBy('slug')->get();

        return Inertia::render('Automations/Index', [
            'automations' => AutomationRowData::many($automations, $user),
            'builtIns' => BuiltInAutomationData::all($user),
            'picker' => AccountPickerData::forUser($user),
            'repositories' => $repositories->pluck('slug')->all(),
            'publicRepositories' => $repositories->filter(fn (Repository $repository): bool => $repository->isPublicOnGitHub() && ! $repository->isVisibilityUnknown())->pluck('slug')->values()->all(),
            'connections' => Connection::query()->where('is_active', true)->orderBy('name')->get()
                ->filter(fn (Connection $connection): bool => $connectionAccess->mayUse($user, $connection))
                ->map(fn (Connection $connection): array => [
                    'id' => $connection->id,
                    'name' => $connection->name,
                    'slug' => $connection->slug,
                    'tools' => collect($connection->tools)->map(fn (array $tool): array => ['name' => $tool['name'], 'description' => data_get($tool, 'description', ''), 'isRead' => $toolKind->isRead($connection, $tool['name'])])->values()->all(),
                ])->values()->all(),
            'teamAccountIds' => $this->teamAccountIds(),
            'people' => ConnectionsPageData::people(),
            'callUrl' => $request->session()->get('callUrl'),
        ]);
    }

    public function store(Request $request, AutomationDraft $draft): RedirectResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
            'repository' => ['nullable', 'string', Rule::exists('repositories', 'slug')->where('is_active', true)->where('is_workspace', false)],
            'claude_account_id' => ['nullable', 'integer', Rule::exists('claude_accounts', 'id')->where(fn (Builder $accounts): Builder => $accounts->whereNull('owner_user_id')->when($request->boolean('is_private', true), fn (Builder $query): Builder => $query->orWhere('owner_user_id', $user->id)))],
            'is_private' => ['sometimes', 'boolean'],
            'timezone' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'effort' => ['nullable', 'string', 'max:20'],
        ]);
        $automation = $draft->fromText($user, $validated['text'], Arr::except($validated, 'text'));

        return redirect()->route('automations.index')->with('draftId', $automation->public_id);
    }

    public function update(UpdateAutomationRequest $request, Automation $automation, AutomationSwitch $switch, AutomationSchedule $schedule): RedirectResponse
    {
        // Under the lock, so a change never lands on an automation that another person turned on a moment ago.
        DB::transaction(function () use ($request, $automation, $switch, $schedule): void {
            $automation = Automation::query()->lockForUpdate()->findOrFail($automation->id);
            abort_unless($this->access->canChange($automation, $this->user($request)), 403);
            $automation->fill($request->columns());
            $switch->settleWhoItIsFor($automation, $this->user($request));

            // An address that was made for the Call trigger stops working when the trigger goes, and does not come back with it.
            if ($automation->trigger !== AutomationTrigger::Call) {
                $automation->call_token_hash = null;
            }

            // Somebody else changing what it does withdraws the consent of the person it acts for: it stays off until a person turns it on again.
            if ($automation->is_active && $automation->created_by_user_id !== $this->user($request)->id && $automation->isDirty(Automation::CONSENT_COLUMNS)) {
                $automation->forceFill(['is_active' => false, 'next_run_at' => null]);
            }

            if ($automation->is_active) {
                $creator = $automation->createdBy ?? $this->user($request);
                $switch->assertReady($automation, $creator);

                if ($automation->trigger === AutomationTrigger::Time) {
                    $automation->next_run_at = $schedule->next($automation, CarbonImmutable::now());
                }
            }

            $automation->save();
        });

        return redirect()->route('automations.index');
    }

    public function destroy(Request $request, Automation $automation): RedirectResponse
    {
        $this->authorizeStop($request, $automation);
        $automation->delete();

        return redirect()->route('automations.index');
    }

    public function toggle(Request $request, Automation $automation, AutomationSwitch $switch): RedirectResponse
    {
        $this->authorizeStop($request, $automation);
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
        $run = $runner->start($switch->readyForTry($automation, $user, $validated['revision'] ?? null), AutomationRunReason::Manual, pressedBy: $user);

        if ($run->state === AutomationRunState::Running && $run->thread !== null) {
            $started = back()->with('success', 'It started a run.');

            return $threadAccess->canSee($user, $run->thread)
                ? $started->with('flashLink', ['label' => 'Open the thread', 'href' => route('threads.show', $run->thread)])
                : $started;
        }

        return back()->with('error', $run->headline ?? 'The run did not start. Try again.');
    }

    public function runs(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($this->access->visibleTo(Automation::query()->whereKey($automation->id), $this->user($request))->exists(), 404);
        abort_unless($this->access->mayReadDetails($automation, $this->user($request)), 403);

        return response()->json([
            'runs' => $automation->runs()->with('thread')->latest('id')->limit(100)->get()->map(fn ($run): array => AutomationRowData::mark($run, $this->user($request)))->all(),
        ]);
    }

    /**
     * The shared account that an automation for the team gets without a choice, for each repository and, under an empty
     * key, without one. Null where there is none.
     *
     * @return array<string, int|null>
     */
    private function teamAccountIds(): array
    {
        $repositories = Repository::query()->where('is_active', true)->selectable()->pluck('slug');
        $accounts = app(ClaudeAccountResolver::class)->preloaded(collect(), $repositories->concat([Repository::WORKSPACE_SLUG]));

        return $repositories->mapWithKeys(fn (string $slug): array => [$slug => $accounts->sharedAccountFor($slug)?->id])
            ->put('', $accounts->sharedAccountFor(Repository::WORKSPACE_SLUG)?->id)->all();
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
