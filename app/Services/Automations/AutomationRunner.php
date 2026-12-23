<?php

namespace App\Services\Automations;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryMode;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use App\Support\UntrustedFence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Starts one run of an automation for one repository: a thread for the person who turned it on, or a message in the
 * open thread of the same problem. It never starts while the last run of that repository works or waits for an answer,
 * or its day limit is used.
 */
class AutomationRunner
{
    /** A run that has not ended after this many hours no longer blocks the next one. */
    private const STUCK_AFTER_HOURS = 6;

    /** A run that asked a question blocks the next one this many days, the time the sweep waits for the answer. */
    public const ASKED_BLOCKS_DAYS = 7;

    public function __construct(
        private readonly ThreadStarter $starter,
        private readonly ThreadTurns $turns,
        private readonly QueuedMessageRunner $queue,
        private readonly ThreadAccess $access,
        private readonly ClaudeAccountResolver $resolver,
        private readonly AutomationOutcomes $outcomes,
        private readonly ConnectionSensitivity $sensitivity,
        private readonly AutomationSwitch $switch,
        private readonly AutomationAccess $automationAccess,
    ) {}

    /**
     * @param  string|null  $payload  text that came from outside; it reaches the agent fenced as data
     * @param  string|null  $incidentKey  what makes two runs the same problem: the `key` of a call, or the incident of a check
     * @param  list<int>  $originChain  every automation the chain of work came through
     * @param  User|null  $pressedBy  the person who started the run by hand; a draft that nobody turned on yet runs in their name
     * @param  bool  $stepsInBackground  true from a web request: an automation with code steps goes on in a queued job
     *
     * @throws AuthorizationException|ValidationException when that person may not run it, or not any more
     */
    public function start(Automation $automation, AutomationRunReason $reason, ?string $payload = null, ?string $incidentKey = null, ?float $reading = null, ?string $checkText = null, ?User $pressedBy = null, ?string $repository = null, int $triggerDepth = 0, ?int $originAutomationId = null, array $originChain = [], bool $stepsInBackground = false): AutomationRun
    {
        [$automation, $run, $continued] = DB::transaction(function () use ($automation, $reason, $payload, $incidentKey, $reading, $pressedBy, $repository, $triggerDepth, $originAutomationId, $originChain): array {
            $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);

            if ($pressedBy !== null) {
                $this->switch->readyForTry($locked, $pressedBy, $locked->revision());
            }

            // A person pressed the button for what they saw, and a number was read for the check as it was then.
            $isOutdated = in_array($reason, [AutomationRunReason::Manual, AutomationRunReason::Check], true) && $locked->revision() !== $automation->revision();
            $reading = $isOutdated ? null : $reading;
            $skipped = $isOutdated ? 'It changed a moment ago.' : $this->skipReason($locked, $reason, $repository);
            $isClosed = ! $this->automationAccess->actorCanOpen($locked, $repository, $pressedBy);
            // Everybody who sees the automation reads this, so it names no repository.
            $skipped ??= match (true) {
                ! $isClosed => null,
                $this->automationAccess->isNotReadForActor($locked, $repository) => 'Yak could not read on GitHub yet which repositories the person it acts for can open.',
                $locked->repository_mode === RepositoryMode::All && ! $this->opensAny($locked, $pressedBy) => 'The person it acts for can open no repository on GitHub.',
                default => 'The person it acts for cannot open the repository of this run on GitHub.',
            };
            $run = $locked->runs()->create([
                'reason' => $reason,
                'state' => $skipped === null ? AutomationRunState::Waiting : AutomationRunState::Skipped,
                'headline' => $skipped,
                ...$locked->readingColumns($reading),
                'payload' => $payload === null ? null : mb_substr($payload, 0, 16384),
                'incident_key' => $incidentKey,
                // The run of a repository is hidden from who cannot open it, and this one has something to tell them.
                'repository' => $isClosed ? null : $repository,
                'automation_version_id' => $locked->current_version_id,
                'trigger_depth' => $triggerDepth,
                'origin_automation_id' => $originAutomationId,
                'origin_chain' => $originChain === [] ? null : $originChain,
                'acts_for_user_id' => $locked->created_by_user_id ?? ($locked->is_draft ? $pressedBy?->id : null),
                'allowed_writes' => $locked->allowed_writes,
                'started_at' => now(),
                'finished_at' => $skipped === null ? null : now(),
            ]);

            return [$locked, $run, $skipped === null ? $this->openThreadOfSameProblem($locked, $run) : null];
        });

        if ($run->state === AutomationRunState::Skipped) {
            return $run;
        }

        // Code steps read GitHub and CI, which a web request never waits on. A script makes a sandbox and runs for up to
        // two minutes, which no caller waits on: a check job, the scheduler and an event drain all have their own work.
        $hasScript = in_array('script', array_column($automation->steps ?? [], 'step'), true);

        if (($stepsInBackground || $hasScript) && ($automation->steps ?? []) !== []) {
            $job = new ProceedAutomationRunJob($run->id, $continued?->id, $automation->is_active, $checkText);

            if ($hasScript) {
                $job->timeout = ProceedAutomationRunJob::SCRIPT_TIMEOUT_SECONDS;
            }

            dispatch($job->onQueue($hasScript ? ProceedAutomationRunJob::SCRIPT_QUEUE : 'default'));

            return $run;
        }

        return $this->proceed($automation, $run, $payload, $reading, $checkText, $continued);
    }

    /**
     * Everything after the run is recorded: the code steps, the prompt, and the thread that does the work.
     */
    public function proceed(Automation $automation, AutomationRun $run, ?string $payload, ?float $reading, ?string $checkText, ?Thread $continued): AutomationRun
    {
        $creator = User::query()->find($run->acts_for_user_id);

        if ($creator === null) {
            return $this->outcomes->pauseWithoutRun($automation, $run, 'The person who turned it on is no longer here.');
        }

        $repository = $run->repository ?? $automation->repository;

        try {
            $gate = app(AutomationStepGate::class)->run($automation, $repository ?? Repository::workspace()->slug, false);
        } catch (Throwable $exception) {
            report($exception);

            return $this->outcomes->failed($run, 'A step before the agent failed.');
        }

        // The steps can take minutes. A run that settled meanwhile (the sweep of lost steps, a person removed it) stays as it is.
        if ($run->refresh()->state !== AutomationRunState::Waiting) {
            return $run;
        }

        if ($gate->script !== null) {
            $run->forceFill(['script_exit_code' => $gate->script->exitCode, 'script_output' => $gate->script->output])->save();
        }

        // A broken step is a failure, so the failure pause can stop an automation whose step keeps breaking.
        if ($gate->hasFailed) {
            return $this->outcomes->failed($run, $gate->say);
        }

        if (! $gate->shouldRun) {
            $run->forceFill(['state' => AutomationRunState::Skipped, 'headline' => $gate->say, 'finished_at' => now()])->save();
            $this->endIncidentOfSkippedCheck($automation, $run);

            return $run;
        }

        if ($gate->payload !== null && $gate->payload !== '') {
            $payload = ($payload === null ? '' : "{$payload}\n\n") . $gate->payload;
            $run->forceFill(['payload' => mb_substr($payload, 0, 16384)])->save();
        }

        $text = view('prompts.automations.run', [
            'name' => $automation->name,
            'prompt' => $automation->prompt,
            'repositoryNote' => $repository === null ? null : ($automation->repository_notes[$repository] ?? null),
            'isContinuation' => $continued !== null,
            'payload' => $payload === null ? null : UntrustedFence::wrap($payload),
            'reading' => $reading,
            'checkText' => $checkText,
            'allowedWrites' => $run->allowed_writes ?? $automation->allowed_writes,
            'run' => $run,
        ])->render();

        $refusal = app(RepositoryMix::class)->automationCheckRefusal($repository ?? $automation->repository, $this->readsConnection($automation));

        if ($refusal !== null) {
            return $this->outcomes->failed($run, $refusal);
        }

        $sensitive = $this->sensitiveConnectionsRead($automation);
        $turnsBefore = $continued === null ? 0 : (int) TaskRun::query()->where('thread_id', $continued->id)->max('id');

        try {
            // Known before the turn starts, which gets its GitHub tokens by what the run read.
            $run->forceFill(['thread_id' => $continued?->id])->save();
            $isContinued = $continued !== null && $this->continueIn($continued, $creator, $run, $text, $sensitive);

            if (! $isContinued) {
                $run->forceFill(['thread_id' => null])->save();
            }

            $thread = $continued !== null && $isContinued ? $continued : $this->startThread($automation, $creator, $run, $text, $sensitive, $repository);
        } catch (ThreadAccountUnavailable $exception) {
            return $this->outcomes->failed($run, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->outcomes->failed($run, 'Yak could not start the run.');
        }

        $run->forceFill(['thread_id' => $thread->id, 'state' => AutomationRunState::Running, 'after_turn_id' => $thread === $continued ? $turnsBefore : 0])->save();
        $thread->forceFill(['automation_run_id' => $run->id])->save();

        return $run;
    }

    /**
     * A check run whose steps skipped it told nobody, so the next reading over the rule is still the news. The check
     * does this itself for steps that ran in its own call; steps that ran in a queued job, or a queued run refused before them, end here. With several
     * repositories, the last run to settle decides, and only when none of the others went on.
     */
    public function endIncidentOfSkippedCheck(Automation $automation, AutomationRun $run): void
    {
        if ($run->reason !== AutomationRunReason::Check) {
            return;
        }

        $others = $automation->runs()->whereKeyNot($run->id)->where('reason', AutomationRunReason::Check)->whereIn('state', [AutomationRunState::Waiting, AutomationRunState::Running])->exists();

        if (! $others) {
            $fresh = $automation->fresh() ?? $automation;
            $fresh->forceFill(['check_state' => [...$fresh->check_state ?? [], 'inIncident' => false]])->save();
        }
    }

    /**
     * Starts one run for each repository the automation works in: the one, the listed ones, or every active one. Each
     * run has its own thread, memory and limits; a repository that fails to start leaves the others alone.
     *
     * @param  string|null  $repository  only this repository, when an event or a person names one
     * @param  int  $triggerDepth  how many automations in a chain caused this run
     * @param  int|null  $originAutomationId  the automation whose work caused this run
     * @param  list<int>  $originChain  every automation the chain of work came through
     * @param  string|null  $incidentKey  what a check calls the incident; with `$reading` and `$checkText` see {@see start()}
     * @param  bool  $stepsInBackground  queue the code steps, so a caller that starts many runs never waits on GitHub
     * @return list<AutomationRun>
     */
    public function startFor(Automation $automation, AutomationRunReason $reason, ?string $payload = null, ?string $repository = null, ?User $pressedBy = null, int $triggerDepth = 0, ?int $originAutomationId = null, array $originChain = [], ?string $incidentKey = null, ?float $reading = null, ?string $checkText = null, bool $stepsInBackground = false): array
    {
        $runs = [];

        // "All" means what the person it acts for can open. A repository that the card names gets a run that says why it was skipped.
        $isEach = $automation->repository_mode === RepositoryMode::All && $repository === null;
        $all = $this->repositoriesOf($automation, $repository);
        $slugs = array_filter($all, fn (?string $slug): bool => ! $isEach || $this->automationAccess->actorCanOpen($automation, $slug, $pressedBy)) ?: array_slice($all, 0, 1);

        foreach ($slugs as $slug) {
            try {
                $runs[] = $this->start($automation, $reason, $payload, $incidentKey, $reading, $checkText, $pressedBy, repository: $slug, triggerDepth: $triggerDepth, originAutomationId: $originAutomationId, originChain: $originChain, stepsInBackground: $stepsInBackground);
            } catch (AuthorizationException|ValidationException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                // One repository that cannot start never stops the others.
                report($exception);
            }
        }

        return $runs;
    }

    /**
     * Where a run that a person starts to try it works: the first repository the automation runs in that the person it acts
     * for can open. One run is a try; the schedule and its events start one in each repository.
     */
    public function tryRepository(Automation $automation, ?User $pressedBy = null): ?string
    {
        $slugs = $this->repositoriesOf($automation, null);

        return array_find($slugs, fn (?string $slug): bool => $this->automationAccess->actorCanOpen($automation, $slug, $pressedBy)) ?? $slugs[0] ?? null;
    }

    /**
     * Whether a run has to wait, because Yak does not know yet who can open its repository. A repository whose first read is
     * still to come holds the others back for these minutes, because its own run would be lost. One that GitHub did not let
     * Yak read holds back nobody who can work in another one.
     */
    public function waitsForGitHub(Automation $automation, ?string $repository = null): bool
    {
        return $this->awaitsFirstRead($automation, $repository)
            || (! $this->opensAny($automation, null, $repository)
                && array_any($this->repositoriesOf($automation, $repository), fn (?string $slug): bool => $this->automationAccess->isNotReadForActor($automation, $slug)));
    }

    public function awaitsFirstRead(Automation $automation, ?string $repository = null): bool
    {
        return array_any($this->repositoriesOf($automation, $repository), fn (?string $slug): bool => $this->automationAccess->awaitsFirstRead($automation, $slug));
    }

    private function opensAny(Automation $automation, ?User $pressedBy, ?string $repository = null): bool
    {
        return array_any($this->repositoriesOf($automation, $repository), fn (?string $slug): bool => $this->automationAccess->actorCanOpen($automation, $slug, $pressedBy));
    }

    /**
     * @return list<string|null> a single null for an automation that works in the workspace
     */
    private function repositoriesOf(Automation $automation, ?string $only): array
    {
        if ($only !== null) {
            return [$only];
        }

        $slugs = match ($automation->repository_mode) {
            RepositoryMode::All => Repository::selectable()->withoutVisibilityScope()->where('is_active', true)->orderBy('slug')->pluck('slug')->all(),
            RepositoryMode::List => $automation->repositories ?? [],
            RepositoryMode::One => array_slice($automation->repositories ?? [], 0, 1),
        };

        return $slugs === [] ? [$automation->repository] : array_values($slugs);
    }

    /**
     * @param  string|null  $repository  only the runs in this repository count; none given counts them all
     */
    public function skipReason(Automation $automation, AutomationRunReason $reason, ?string $repository = null): ?string
    {
        // A built-in acts for nobody; Yak's own triggers start its work, never this runner.
        if ($automation->built_in !== null) {
            return 'A built-in runs on its own triggers.';
        }

        if (! $automation->is_active && $reason !== AutomationRunReason::Manual) {
            return 'The automation is off.';
        }

        // A run from before runs had a repository counts for every repository.
        $ofRepository = fn ($runs) => $repository === null ? $runs : $runs->where(fn ($query) => $query->where('repository', $repository)->orWhereNull('repository'));
        $open = fn ($thread) => $thread->where('status', '!=', ThreadStatus::Open);

        $isAsking = $ofRepository($automation->runs())
            ->whereIn('state', [AutomationRunState::Waiting, AutomationRunState::Running])
            ->where('asked_at', '>', now()->subDays(self::ASKED_BLOCKS_DAYS))
            ->whereDoesntHave('thread', $open)
            ->exists();

        if ($isAsking) {
            return 'The last run waits for your answer.';
        }

        $isWorking = $ofRepository($automation->runs())
            ->whereIn('state', [AutomationRunState::Waiting, AutomationRunState::Running])
            ->whereNull('asked_at')
            ->where('started_at', '>', now()->subHours(self::STUCK_AFTER_HOURS))
            ->whereDoesntHave('thread', $open)
            ->exists();

        if ($isWorking) {
            return 'The last run is still working.';
        }

        $today = $ofRepository($automation->runs())->whereNotNull('thread_id')->where('state', '!=', AutomationRunState::Skipped)->where('created_at', '>', now()->subDay())->count();

        $limit = app(Guardrails::class)->dailyLimit($automation, $repository);

        return $today >= $limit ? "The limit of {$limit} runs a day is used." : null;
    }

    /**
     * The thread in which this run goes on: of the same problem, and of a run that worked for the same person.
     */
    private function openThreadOfSameProblem(Automation $automation, AutomationRun $run): ?Thread
    {
        $previous = $automation->runs()->where('state', AutomationRunState::Result)->whereNotNull('thread_id')
            // A run from before an automation had repositories has none; the thread's repository is checked below.
            ->when($run->repository !== null, fn ($runs) => $runs->where(fn ($same) => $same->where('repository', $run->repository)->orWhereNull('repository')))
            ->latest('id')->first();

        if ($previous === null || $run->acts_for_user_id === null || $previous->acts_for_user_id !== $run->acts_for_user_id
            || ($run->reason === AutomationRunReason::Call && ($run->incident_key === null || $previous->incident_key !== $run->incident_key))) {
            return null;
        }

        $thread = $previous->thread;

        // A run goes on only in a thread that works in the repository of the automation as it is now, and what a check
        // read never reaches a thread with limits or one that lost its private access.
        if ($thread !== null && ($thread->repo !== ($run->repository ?? $automation->repository ?? Repository::workspace()->slug)
            || ($this->readsConnection($automation) && ($thread->hasPublicRepoLimits() || $thread->lostPrivateAccess())))) {
            return null;
        }

        // What a private automation reads stays with its person, and the team can open what one for the team finds. Only a check
        // of sensitive data keeps the thread of a team automation private.
        if ($thread !== null && $thread->isPrivate() !== ($automation->is_private || $this->sensitiveConnectionsRead($automation) !== [])) {
            return null;
        }

        // A private thread that its person opened to the team can still run on their own account.
        if (! $automation->is_private && $thread?->claudeAccount?->isSystem() === false) {
            return null;
        }

        // After `/clear` the conversation goes on in another thread, which is the only one that runs its waiting messages.
        return $thread?->isOpen() && ! Thread::query()->withoutGlobalScopes()->where('continued_from_thread_id', $thread->id)->exists() ? $thread : null;
    }

    /**
     * The connections a check or a `connection_check` step reads that hold sensitive data: what they read must not
     * reach people who may not use them.
     *
     * @return list<Connection>
     */
    private function sensitiveConnectionsRead(Automation $automation): array
    {
        $ids = $this->connectionIdsRead($automation);

        return $ids === [] ? [] : array_values(Connection::query()->whereIn('id', $ids)->where('is_sensitive', true)->orderBy('id')->get()->all());
    }

    /**
     * Whether a run reads a connection before its thread starts, from its check or a `connection_check` step.
     */
    private function readsConnection(Automation $automation): bool
    {
        return $automation->check !== null || $this->connectionIdsRead($automation) !== [];
    }

    /**
     * @return list<int>
     */
    private function connectionIdsRead(Automation $automation): array
    {
        $ids = [$automation->check['connectionId'] ?? null];

        foreach ($automation->steps ?? [] as $step) {
            if ($step['step'] === 'connection_check') {
                $ids[] = $step['settings']['connection_id'] ?? null;
            }
        }

        return array_values(array_map(intval(...), array_filter($ids, is_numeric(...))));
    }

    /**
     * Sends a message of Yak into the thread of a run that waits for an answer, in the name of the person it acts for.
     * The run waits one more period for the turn to start, which ends the wait. Returns false when nothing could be sent.
     */
    public function nudge(AutomationRun $run, string $text): bool
    {
        $thread = $run->thread;
        $creator = User::query()->find($run->acts_for_user_id);
        $head = $thread?->headTask();

        if ($thread === null || $creator === null) {
            return false;
        }

        // A question of the question tool holds back every message, so the text goes in as its answer.
        $isSent = $head !== null && $head->hasOpenQuestion()
            ? app(ClarificationAnswerSubmitter::class)->submit($head, [], $text, 'Yak', 'automation')
            : $this->continueIn($thread, $creator, $run, $text, [], sendKey: "{$run->sendKey()}-nudge-" . now()->timestamp);

        if ($isSent) {
            $run->forceFill(['asked_at' => now()])->save();
        }

        return $isSent;
    }

    /**
     * Sends the run into the open thread as Yak's own request for the person the automation acts for. It starts at once
     * or waits for the turn that runs. Returns false when the thread can take it in neither way, so it gets its own.
     *
     * @param  list<Connection>  $sensitive  the sensitive connections the run read, each guarded in the thread
     */
    private function continueIn(Thread $thread, User $creator, AutomationRun $run, string $text, array $sensitive = [], ?string $sendKey = null): bool
    {
        if (! $this->access->canDrive($creator, $thread) || ! $thread->hasRepository()) {
            return false;
        }

        if ($sensitive !== [] && $thread->visibility !== ThreadVisibility::Private) {
            return false;
        }

        foreach ($sensitive as $connection) {
            if ($this->sensitivity->guard($thread, $connection, $creator) !== null) {
                return false;
            }
        }

        try {
            $request = $this->turns->steer($thread, $text, null, null, source: PendingSteeringMessage::AUTOMATION_SOURCE, sendKey: $sendKey ?? $run->sendKey(), isQueueOnly: true, author: TurnSpeaker::person($creator));

            if ($this->queue->startNext($thread, ignoresPause: true, requestId: $request->id) !== null || ThreadTurns::activeTurn($thread) !== null) {
                return true;
            }

            $request->withdraw();

            return false;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * @param  list<Connection>  $sensitive  the sensitive connections the run read, each guarded in the new thread
     */
    private function startThread(Automation $automation, User $creator, AutomationRun $run, string $text, array $sensitive, ?string $repository): Thread
    {
        $repository ??= Repository::workspace()->slug;
        $resolved = $automation->resolveAccount($this->resolver, $creator, $repository);

        // Without an account the thread would take the one of the person.
        if (! $automation->is_private && $resolved->account === null) {
            throw new ThreadAccountUnavailable('An automation for the team needs a shared Claude account, and none works now. An admin can add one.');
        }

        $thread = $this->starter->start(
            $creator,
            $repository,
            TaskMode::Research,
            $text,
            $resolved->account?->id,
            $resolved->model,
            sendKey: $run->sendKey(),
            effort: $resolved->effort,
            source: ThreadSource::Automation,
            visibility: $automation->is_private || $sensitive !== [] ? ThreadVisibility::Private : ThreadVisibility::Team,
            automationRunId: $run->id,
        );

        foreach ($sensitive as $connection) {
            $this->sensitivity->guard($thread, $connection, $creator);
        }

        $thread->forceFill(['title' => $automation->name, 'title_source' => ThreadTitleSource::Typed])->save();

        return $thread;
    }
}
