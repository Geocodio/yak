<?php

namespace App\Http\Controllers\Automations;

use App\Enums\TaskMode;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationDraft;
use App\Services\Automations\AutomationInventory;
use App\Services\Automations\Guardrails;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Starts a setup run for "What do you want to keep an eye on?": a read-only Research thread that reads the repositories
 * and proposes a whole automation card. Owner: setup
 */
class AutomationSetupController extends Controller
{
    use AuthorizesAutomation;

    /**
     * The request only creates the thread; its first turn is queued like any other thread start. When no setup run can
     * start, today's one-shot draft is made instead.
     */
    public function store(Request $request, ThreadStarter $starter, AutomationInventory $inventory, Guardrails $guardrails, AutomationDraft $draft): RedirectResponse
    {
        $user = $this->automationUser($request);

        // The describe box of the list calls it `description`; the older box of the page called it `text`.
        $request->merge(['description' => $request->input('description', $request->input('text'))]);
        $validated = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'repository' => ['nullable', 'string', Rule::exists('repositories', 'slug')->where('is_active', true)->where('is_workspace', false)],
        ]);
        $hint = $validated['repository'] ?? null;

        try {
            $thread = $this->startSetupRun($user, $starter, $inventory, $guardrails, trim($validated['description']), $hint);
        } catch (Throwable $exception) {
            report($exception);

            $automation = $draft->fromText($user, $validated['description'], ['repository' => $hint, 'timezone' => $request->input('timezone')]);

            return redirect()->route('automations.index')->with('draftId', $automation->public_id);
        }

        return redirect()->route('threads.show', $thread);
    }

    private function startSetupRun(User $user, ThreadStarter $starter, AutomationInventory $inventory, Guardrails $guardrails, string $problem, ?string $hint): Thread
    {
        $facts = $inventory->for($user);
        $hinted = $hint === null ? null : Repository::query()->selectable()->where('slug', $hint)->first();

        // A thread in a public repository has limits that hide the tools of a setup run, so the hint stays in the words.
        $repository = $hinted !== null && ! $hinted->isPublicOnGitHub() ? $hinted->slug : Repository::workspace()->slug;

        $prompt = view('prompts.automations.setup', [
            'person' => $user->name,
            'problem' => $problem,
            'repositoryHint' => $hint,
            'repositories' => $facts['repositories'] === [] ? 'none yet' : implode(', ', array_column($facts['repositories'], 'slug')),
            'connections' => $facts['connections'] === [] ? 'none' : implode(', ', array_column($facts['connections'], 'slug')),
            'ceilings' => collect($guardrails->ceilings())->map(fn (int $value, string $key): string => "{$key} {$value}")->implode(', '),
        ])->render();

        $thread = $starter->start(
            $user,
            $repository,
            TaskMode::Research,
            $prompt,
            null,
            null,
            visibility: ThreadVisibility::Private,
            isPublishConfirmed: true,
        );

        $thread->forceFill(['is_automation_setup' => true, 'title' => Str::limit('Set up: ' . $problem, 120, '...'), 'title_source' => ThreadTitleSource::Typed])->save();

        return $thread;
    }
}
