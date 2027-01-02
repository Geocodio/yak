<?php

namespace App\Http\Controllers\Automations;

use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationInventory;
use App\Services\Automations\AutomationMemory;
use App\Services\Automations\AutomationProposal;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\AutomationSwitch;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Turn on for a draft that a setup run proposed: checks the proposal again against what the person may use now, copies
 * it to the card, saves the starting memory, makes version 1 with the reasons as its note, and turns the automation on.
 * Dismiss deletes a draft that nobody wants.
 * Owner: setup
 */
class AutomationProposalController extends Controller
{
    use AuthorizesAutomation;

    public function __invoke(
        Request $request,
        Automation $automation,
        AutomationProposal $proposals,
        AutomationInventory $inventory,
        AutomationVersions $versions,
        AutomationSwitch $switch,
        Guardrails $guardrails,
        AutomationAccess $access,
    ): RedirectResponse {
        $user = $this->automationUser($request);

        // A draft that a thread proposed belongs to nobody yet, so it is not in the list: the thread decides who may turn it on.
        abort_unless($access->canChange($automation, $user), 403);

        $validated = $request->validate([
            'revision' => ['required', 'string', 'max:40'],
            'allowedWrites' => ['sometimes', 'array', 'max:50'],
            'allowedWrites.*' => ['string', 'max:300'],
            'isPrivate' => ['sometimes', 'boolean'],
            'timezone' => ['nullable', Rule::in(AutomationSchedule::timezones())],
        ]);
        $allowedWrites = array_values(array_unique($validated['allowedWrites'] ?? []));
        $token = DB::transaction(function () use ($automation, $user, $validated, $allowedWrites, $request, $proposals, $inventory, $versions, $switch, $guardrails): ?string {
            $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);

            if (! $locked->is_draft) {
                throw ValidationException::withMessages(['proposal' => 'This automation is on already. Change it on its page.']);
            }

            if ($validated['revision'] !== $locked->revision()) {
                throw ValidationException::withMessages(['revision' => 'This draft changed. Look at it again.']);
            }

            // What the setup run saw may have changed since: a repository switched off, a tool taken away, a lower ceiling.
            $fresh = $inventory->for($user, fresh: true);
            $unknownWrites = array_diff($allowedWrites, $inventory->writeToolNames($fresh));

            if ($unknownWrites !== []) {
                throw ValidationException::withMessages(['allowedWrites' => implode(', ', $unknownWrites) . ' is not a write tool that you may use.']);
            }

            $checked = $proposals->validate($user, $proposals->inputFrom($locked->proposal ?? [], $locked->repository), fresh: true);

            if (is_string($checked)) {
                throw ValidationException::withMessages(['proposal' => $checked]);
            }

            $this->copyToCard($locked, $checked['proposal'], $guardrails);
            $locked->forceFill(['allowed_writes' => $allowedWrites])->save();
            $this->saveMemory($locked, $checked['proposal'], $user);

            $versions->snapshot($locked, $user, $proposals->note($checked['proposal']));

            return $switch->turnOn(
                $locked,
                $user,
                $locked->revision(),
                $allowedWrites,
                mayIssueCallAddress: ! EnsureNotDesktopSession::isDesktopSession($request),
                isPrivate: isset($validated['isPrivate']) ? (bool) $validated['isPrivate'] : null,
                timezone: $validated['timezone'] ?? null,
            );
        });

        return back()->with('callUrl', $token === null ? null : route('webhooks.automations', $token));
    }

    public function dismiss(Request $request, Automation $automation, AutomationAccess $access): RedirectResponse
    {
        abort_unless($access->canChange($automation, $this->automationUser($request)), 403);
        abort_if($automation->thread_id === null, 404);
        $validated = $request->validate(['revision' => ['required', 'string', 'max:40']]);

        DB::transaction(function () use ($automation, $validated): void {
            $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);

            if (! $locked->is_draft) {
                throw ValidationException::withMessages(['proposal' => 'This automation is on already. Change it on its page.']);
            }

            if ($validated['revision'] !== $locked->revision()) {
                throw ValidationException::withMessages(['revision' => 'This draft changed. Look at it again.']);
            }

            // The thread shows only its newest draft, so an older one would come up in the place of this one.
            Automation::query()->where('thread_id', $locked->thread_id)->where('is_draft', true)->where('id', '<=', $locked->id)->delete();
        });

        ThreadPageRevision::bump($automation->thread_id);

        return back()->with('success', 'The proposed automation was dismissed.');
    }

    /**
     * @param  array<string, array{value: mixed, reason: string|null}>  $proposal
     */
    private function copyToCard(Automation $automation, array $proposal, Guardrails $guardrails): void
    {
        if (isset($proposal['repos'])) {
            $repos = $proposal['repos']['value'];
            $automation->forceFill(['repository_mode' => RepositoryMode::from($repos['mode']), 'repositories' => $repos['slugs'], 'repository' => $repos['slugs'][0] ?? null]);
        }

        if (isset($proposal['steps'])) {
            $automation->steps = array_values(array_map(fn (array $step): array => ['step' => $step['step'], 'settings' => $step['settings']], $proposal['steps']['value']));
        }

        if (isset($proposal['outcomes'])) {
            $automation->outcomes = array_column($proposal['outcomes']['value'], 'mode', 'kind');
        }

        if (isset($proposal['guardrails'])) {
            $values = $proposal['guardrails']['value'];
            $mode = isset($values['start_mode']) ? StartMode::tryFrom((string) $values['start_mode']) : null;
            $automation->guardrails = $guardrails->clamp($values);

            if ($mode !== null) {
                $automation->start_mode = $mode;
            }
        }

        $automation->save();
    }

    /**
     * The starting memory is version 1 of the memory of each repository the automation works in.
     *
     * @param  array<string, array{value: mixed, reason: string|null}>  $proposal
     */
    private function saveMemory(Automation $automation, array $proposal, User $user): void
    {
        if (! isset($proposal['memory'])) {
            return;
        }

        $content = (string) $proposal['memory']['value'];
        $slugs = $automation->repository_mode === RepositoryMode::All
            ? Repository::query()->selectable()->where('is_active', true)->orderBy('slug')->pluck('slug')->all()
            : ($automation->repositories ?: array_filter([$automation->repository]));

        $memory = app(AutomationMemory::class);

        // The person who saves the setup has read the starting memory, so it is marked public like any reviewed version.
        foreach ($slugs as $slug) {
            AutomationMemoryVersion::query()->firstOrCreate(
                ['automation_id' => $automation->id, 'repository' => $slug, 'number' => 1],
                ['content' => $content, 'sha256' => hash('sha256', $content), 'created_by_user_id' => $user->id, 'note' => 'Starting memory from the setup run.', 'is_public' => $memory->isPublicNote($slug, null)],
            );
        }
    }
}
