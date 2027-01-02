<?php

namespace App\Services\Automations;

use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a run may hand to a person or to a new thread: `start_thread` with its checks, and the drafts that wait for a
 * person's Start. Every limit comes from {@see Guardrails}.
 */
class AutomationHandOff
{
    public const int DRAFT_DAYS = 7;

    public function __construct(
        private readonly ThreadStarter $starter,
        private readonly ClaudeAccountResolver $accounts,
        private readonly Guardrails $guardrails,
        private readonly AutomationPrBudget $budget,
        private readonly AutomationLedger $ledger,
        private readonly AutomationNotice $notice,
    ) {}

    /**
     * The tool `start_thread`. Each check that fails comes back as a sentence the agent can act on.
     *
     * @param  array<string, mixed>  $input
     */
    public function start(AutomationRun $run, Thread $runThread, array $input): YakToolResult
    {
        $automation = $run->automation;
        $title = Str::limit(trim((string) ($input['title'] ?? '')), 120, '');
        $what = trim((string) ($input['what'] ?? ''));
        $key = Str::limit(trim((string) ($input['key'] ?? '')), 100, '');
        $kind = (string) ($input['kind'] ?? '');

        if ($title === '' || $what === '' || $key === '' || ! in_array($kind, ['fix', 'research'], true)) {
            return $this->refuse('start_thread needs a title, what the thread should do, a kind of fix or research, and a key.');
        }

        if ($automation->threadStartMode() === StartMode::Never) {
            return $this->refuse('This automation may not start threads. Put what you found in your result, and you may suggest the change with suggest_change.');
        }

        $runRepository = $this->repositoryOf($run);
        $repository = trim((string) ($input['repo'] ?? '')) ?: $runRepository;

        try {
            return $this->underStartLock(function () use ($run, $runThread, $automation, $runRepository, $repository, $kind, $key, $title, $what): YakToolResult {
                $refusal = $this->refuseRepository($automation, $runThread, $runRepository, $repository)
                    ?? $this->refuseLimits($run, $automation, $kind, $repository, $key);

                if ($refusal !== null) {
                    return $this->refuse($refusal);
                }

                if ($automation->threadStartMode() === StartMode::Draft) {
                    $draft = $automation->drafts()->create([
                        'automation_run_id' => $run->id,
                        'kind' => $kind,
                        'title' => $title,
                        'key' => $key,
                        'payload' => ['what' => $what, 'repo' => $repository],
                        'state' => AutomationDraftState::Waiting,
                        'expires_at' => now()->addDays(self::DRAFT_DAYS),
                    ]);
                    $this->ledger->record($run, AutomationEffectKind::DraftCreated, 'draft', $draft->public_id, ['title' => $title, 'kind' => $kind, 'repo' => $repository]);
                    $this->notice->tellResult($run, $runThread, "A draft waits for you to start it: {$title}");

                    return new YakToolResult(false, "Saved \"{$title}\" as a draft. A person starts it or skips it, and it expires after " . self::DRAFT_DAYS . ' days. Do not start it again.');
                }

                try {
                    $thread = $this->launch($automation, $run, $kind, $title, $what, $key, $repository);
                } catch (ThreadAccountUnavailable|ValidationException $exception) {
                    return $this->refuse($this->firstMessage($exception));
                }

                return new YakToolResult(false, "Started thread {$thread->public_id}: \"{$title}\". It works on its own now; do not start it again.");
            });
        } catch (LockTimeoutException) {
            return $this->refuse('Another automation thread is starting. Try again in a moment.');
        }
    }

    /**
     * A person starts a draft: the thread it asked for begins, for the person the automation acts for.
     *
     * @throws ValidationException when the draft is not waiting any more or the thread cannot start
     */
    public function startDraft(AutomationDraft $draft, User $by): Thread
    {
        try {
            return $this->underStartLock(fn (): Thread => $this->startWaitingDraft($draft, $by));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['draft' => 'Another automation thread is starting. Try again in a moment.']);
        }
    }

    /**
     * The limits are read and the thread starts under one lock, so two starts at once cannot both pass the same limit;
     * the pull request budget counts every automation of a repository, so the lock is one for all of them.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $start
     * @return TResult
     *
     * @throws LockTimeoutException
     */
    private function underStartLock(Closure $start): mixed
    {
        return Cache::lock('automation-start-thread', 60)->block(15, $start);
    }

    /**
     * @throws ValidationException
     */
    private function startWaitingDraft(AutomationDraft $draft, User $by): Thread
    {
        $claimed = AutomationDraft::query()->whereKey($draft->id)->where('state', AutomationDraftState::Waiting)->where('expires_at', '>', now())
            ->update(['state' => AutomationDraftState::Started, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['draft' => 'This draft was started, skipped or expired already.']);
        }

        $run = $draft->run;
        $repository = (string) ($draft->payload['repo'] ?? ($run === null ? $draft->automation->repository : $this->repositoryOf($run))) ?: Repository::workspace()->slug;
        $refusal = $this->refuseDraftRepository($draft->automation, $run, $repository) ?? $this->refuseDraftStart($draft->automation, $draft->kind, $repository);

        if ($refusal !== null) {
            AutomationDraft::query()->whereKey($draft->id)->update(['state' => AutomationDraftState::Waiting, 'decided_by_user_id' => null, 'decided_at' => null]);

            throw ValidationException::withMessages(['draft' => $refusal]);
        }

        try {
            $thread = $this->launch(
                $draft->automation, $run, $draft->kind, $draft->title, (string) ($draft->payload['what'] ?? $draft->title), (string) $draft->key, $repository,
            );
        } catch (ThreadAccountUnavailable|ValidationException $exception) {
            AutomationDraft::query()->whereKey($draft->id)->update(['state' => AutomationDraftState::Waiting, 'decided_by_user_id' => null, 'decided_at' => null]);

            throw ValidationException::withMessages(['draft' => $this->firstMessage($exception)]);
        }

        $draft->forceFill(['thread_id' => $thread->id])->save();

        return $thread;
    }

    public function skipDraft(AutomationDraft $draft, User $by, ?string $reason): void
    {
        $reason = $reason === null ? null : (trim($reason) ?: null);
        $claimed = AutomationDraft::query()->whereKey($draft->id)->where('state', AutomationDraftState::Waiting)
            ->update(['state' => AutomationDraftState::Skipped, 'skip_reason' => $reason, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['draft' => 'This draft was started, skipped or expired already.']);
        }

        $this->noteInMemory($draft, 'was skipped', $by, $reason);
    }

    /**
     * Expires the drafts that waited past their time and notes each in the memory of its automation.
     *
     * @return int how many expired
     */
    public function expireDrafts(): int
    {
        $expired = 0;

        foreach (AutomationDraft::query()->where('state', AutomationDraftState::Waiting)->where('expires_at', '<=', now())->get() as $draft) {
            $claimed = AutomationDraft::query()->whereKey($draft->id)->where('state', AutomationDraftState::Waiting)
                ->update(['state' => AutomationDraftState::Expired, 'decided_at' => now()]);

            if ($claimed === 1) {
                $this->noteInMemory($draft, 'expired after ' . self::DRAFT_DAYS . ' days without an answer');
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Appends one line to the memory of the automation for the repository of the draft's run. A line that would take
     * the notes past 8,000 characters is not written: people's notes are never cut. Memory is read by the whole team, so a
     * draft from a private thread is noted without its title, key or reason.
     */
    private function noteInMemory(AutomationDraft $draft, string $what, ?User $by = null, ?string $reason = null): void
    {
        $automation = $draft->automation;
        $repository = $this->memoryRepositoryOf($draft);

        $thread = $draft->run?->thread;

        // A draft whose thread is gone may have been private, so it is noted the same way.
        if ($thread === null || $thread->isPrivate()) {
            $line = "- A person saw a draft from a private thread and it {$what}";
        } else {
            $title = Str::limit(preg_replace('/\s+/', ' ', $draft->title) ?? '', 100);
            $line = '- A person saw the draft "' . $title . '"' . ($draft->key === null ? '' : " ({$draft->key})") . " and it {$what}" . ($reason === null ? '' : '. Reason: ' . preg_replace('/\s+/', ' ', $reason));
        }

        DB::transaction(function () use ($automation, $repository, $line, $by): void {
            Automation::query()->lockForUpdate()->find($automation->id);
            $latest = AutomationMemoryVersion::query()->where('automation_id', $automation->id)->where('repository', $repository)->orderByDesc('number')->first();
            $content = trim($latest === null ? '' : $latest->content);
            $content = $content === '' ? $line : "{$content}\n{$line}";

            if (mb_strlen($content) > 8000) {
                return;
            }

            AutomationMemoryVersion::query()->create([
                'automation_id' => $automation->id,
                'repository' => $repository,
                'number' => ($latest->number ?? 0) + 1,
                'content' => $content,
                'sha256' => hash('sha256', $content),
                'created_by_user_id' => $by?->id,
                'note' => 'A draft was decided',
                'is_public' => app(AutomationMemory::class)->isPublicNote($repository, $latest),
            ]);
        });
    }

    /**
     * Starts the thread that a run asked for, as a top-level thread of the automation: its visibility, the person it
     * acts for and the account it runs on.
     *
     * @throws ThreadAccountUnavailable|ValidationException
     */
    private function launch(Automation $automation, ?AutomationRun $run, string $kind, string $title, string $what, string $key, string $repository): Thread
    {
        $person = User::query()->find(($run === null ? null : $run->acts_for_user_id) ?? $automation->created_by_user_id);

        if ($person === null) {
            throw ValidationException::withMessages(['draft' => 'Nobody is left that this automation acts for. An admin can adopt it first.']);
        }

        $resolved = $automation->resolveAccount($this->accounts, $person, $repository);

        if (! $automation->is_private && $resolved->account === null) {
            throw new ThreadAccountUnavailable('An automation for the team needs a shared Claude account, and none works now. An admin can add one.');
        }

        $isPrivate = $automation->is_private || $run?->thread?->isPrivate() === true;
        $thread = $this->starter->start(
            $person, $repository, $kind === 'fix' ? TaskMode::Fix : TaskMode::Research, $what, $resolved->account?->id, $resolved->model,
            effort: $resolved->effort, source: ThreadSource::Automation, visibility: $isPrivate ? ThreadVisibility::Private : ThreadVisibility::Team,
            // Known before the first turn starts, which gets its GitHub tokens by what set the thread off.
            claim: function (YakTask $task) use ($run): void {
                Thread::query()->withoutGlobalScopes()->whereKey($task->thread_id)->update(['started_by_run_id' => $run?->id]);

                // The request can hold what the run read from a sensitive connection.
                if ($run?->thread !== null) {
                    app(ConnectionSensitivity::class)->copyUses($run->thread, Thread::query()->withoutGlobalScopes()->findOrFail($task->thread_id));
                }
            },
        );
        $thread->forceFill(['started_by_run_id' => $run?->id, 'automation_key' => $key, 'title' => $title, 'title_source' => ThreadTitleSource::Typed])->save();

        if ($run !== null) {
            $this->ledger->record($run, AutomationEffectKind::ThreadStarted, 'thread', $thread->public_id, ['title' => $title, 'kind' => $kind, 'repo' => $repository, 'key' => $key], true);
        }

        return $thread;
    }

    private function memoryRepositoryOf(AutomationDraft $draft): string
    {
        $run = $draft->run;

        return $run instanceof AutomationRun ? $this->repositoryOf($run) : ($draft->automation->repository ?? Repository::workspace()->slug);
    }

    private function repositoryOf(AutomationRun $run): string
    {
        return $run->repository ?? $run->automation->repository ?? Repository::workspace()->slug;
    }

    private function refuseRepository(Automation $automation, Thread $runThread, string $runRepository, string $repository): ?string
    {
        if ($repository === $runRepository) {
            return null;
        }

        if ($runThread->hasPublicRepoLimits() || Repository::isPublicByName($runRepository)) {
            return "This run works in a public repository, so it may only start threads in {$runRepository}.";
        }

        if (! Repository::query()->selectable()->where('slug', $repository)->where('is_active', true)->exists()) {
            return "{$repository} is not an active repository.";
        }

        if (! app(AutomationAccess::class)->actorCanOpen($automation, $repository)) {
            return "The person this automation acts for cannot open {$repository} on GitHub.";
        }

        // What a private run knows must not end up in a public repository's thread.
        if (Repository::isPublicByName($repository)) {
            return "{$repository} is public and this run works in a private repository, so it may not start threads there.";
        }

        if ($automation->repository_mode !== RepositoryMode::All && ! in_array($repository, $automation->repositories ?? [], true)) {
            return "{$repository} is not one of the repositories of this automation. You may suggest adding it with suggest_change.";
        }

        return null;
    }

    /**
     * The card or the repository may have changed while the draft waited: it starts only where the automation still works,
     * and what a private run knew never goes to a repository that turned public since.
     */
    private function refuseDraftRepository(Automation $automation, ?AutomationRun $run, string $repository): ?string
    {
        if ($repository === Repository::WORKSPACE_SLUG) {
            return null;
        }

        if (! Repository::query()->selectable()->where('slug', $repository)->where('is_active', true)->exists()) {
            return "{$repository} is not an active repository any more.";
        }

        if (! app(AutomationEvents::class)->covers($automation, $repository)) {
            return "{$repository} is no longer one of the repositories of this automation.";
        }

        $runRepository = $run === null ? null : $this->repositoryOf($run);

        if ($runRepository !== null && $runRepository !== $repository && Repository::isPublicByName($repository) && ! Repository::isPublicByName($runRepository)) {
            return "{$repository} is public now and the run that drafted this works in a private repository, so it may not start there.";
        }

        return null;
    }

    /**
     * A repository may hold fewer open threads of this automation than the automation as a whole.
     */
    private function refuseOpenInRepository(Automation $automation, string $repository, string $then): ?string
    {
        $limit = $this->guardrails->repositoryValue($automation, $repository, 'open_at_once');

        if ($limit === null) {
            return null;
        }

        $open = Thread::query()->withoutGlobalScopes()->whereIn('started_by_run_id', $automation->runs()->select('id'))->where('repo', $repository)->where('status', ThreadStatus::Open)->count();

        return $open >= $limit ? "{$open} threads that this automation started in {$repository} are still open, and {$limit} may be open there at once.{$then}" : null;
    }

    /**
     * The limits that still hold when a person starts a draft: the card may have changed since the run drafted it, and
     * the open threads and the pull request budget may have filled up.
     */
    private function refuseDraftStart(Automation $automation, string $kind, string $repository): ?string
    {
        if ($automation->threadStartMode() === StartMode::Never) {
            return 'This automation may not start threads any more.';
        }

        $openAtOnce = (int) $this->guardrails->for($automation)['open_at_once'];
        $open = Thread::query()->withoutGlobalScopes()->whereIn('started_by_run_id', $automation->runs()->select('id'))->where('status', ThreadStatus::Open)->count();

        if ($open >= $openAtOnce) {
            return "{$open} threads that this automation started are still open, and {$openAtOnce} may be open at once. Finish or close one first.";
        }

        $inRepository = $this->refuseOpenInRepository($automation, $repository, ' Finish or close one first.');

        if ($inRepository !== null) {
            return $inRepository;
        }

        if ($kind === 'fix' && $this->budget->used($repository) >= $this->budget->budget($repository)) {
            return "Automations have used the pull request budget of {$repository}. Wait until one is merged or closed, or raise the budget in the repository settings.";
        }

        return null;
    }

    /**
     * The limits of 4.7, in the order of the spec: threads per run, its threads open at once, the pull request budget
     * of the repository, and the same work again.
     */
    private function refuseLimits(AutomationRun $run, Automation $automation, string $kind, string $repository, string $key): ?string
    {
        $limits = $this->guardrails->for($automation);
        $suggest = ' You may suggest a higher limit with suggest_change.';
        $perRun = (int) $limits['threads_per_run'];
        $thisRunStarted = Thread::query()->withoutGlobalScopes()->where('started_by_run_id', $run->id)->count()
            + $run->drafts()->whereNull('thread_id')->count();

        if ($thisRunStarted >= $perRun) {
            return "This run has started {$thisRunStarted} threads already, and a run may start {$perRun}. Put the rest in your result or in memory for the next run.{$suggest}";
        }

        $ofAutomation = Thread::query()->withoutGlobalScopes()->whereIn('started_by_run_id', $automation->runs()->select('id'));
        $openAtOnce = (int) $limits['open_at_once'];
        $open = (clone $ofAutomation)->where('status', ThreadStatus::Open)->count();

        if ($open >= $openAtOnce) {
            return "{$open} threads that this automation started are still open, and {$openAtOnce} may be open at once. Wait for people to finish some, and note the rest in memory.{$suggest}";
        }

        $inRepository = $this->refuseOpenInRepository($automation, $repository, " Wait for people to finish some, and note the rest in memory.{$suggest}");

        if ($inRepository !== null) {
            return $inRepository;
        }

        if ($kind === 'fix' && $this->budget->used($repository) >= $this->budget->budget($repository)) {
            $budget = $this->budget->budget($repository);

            return $budget === 0
                ? "Automations may not open pull requests in {$repository}. Start a research thread instead, or put the fix in your result."
                : "Automations already have {$budget} pull requests open or on the way in {$repository}, which is its budget. Wait until some are merged or closed, or start a research thread.";
        }

        $days = (int) $limits['same_work_days'];
        $sameWork = (clone $ofAutomation)->where('automation_key', $key);

        if ((clone $sameWork)->where('status', ThreadStatus::Open)->exists() || $automation->drafts()->where('key', $key)->where('state', AutomationDraftState::Waiting)->exists()) {
            return "The work \"{$key}\" has a thread or a draft that is still open. Do not start it again; leave it to the person.";
        }

        $wasClosedUnmerged = ThreadRepository::query()->whereIn('thread_id', (clone $sameWork)->select('id'))
            ->where('pull_request_state', 'closed')->where('pull_request_closed_at', '>', now()->subDays($days))->exists();

        return $wasClosedUnmerged ? "A pull request for \"{$key}\" was closed without a merge in the last {$days} days. Do not start that work again until the time has passed." : null;
    }

    private function refuse(string $sentence): YakToolResult
    {
        return new YakToolResult(true, $sentence);
    }

    private function firstMessage(ThreadAccountUnavailable|ValidationException $exception): string
    {
        return $exception instanceof ValidationException ? (string) collect($exception->errors())->flatten()->first() : $exception->getMessage();
    }
}
