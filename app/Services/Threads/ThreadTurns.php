<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\SandboxWake;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\SettingsBaselineUnavailable;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\AfterTurn\FinishStoppedRecordingJob;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadComment;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\ProjectRules;
use App\Services\Automations\AutomationOutcomes;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Connections\ThreadConnections;
use App\Services\Devices\ShortLockWait;
use App\Services\Projects\ProjectSandbox;
use App\Services\Remote\ActionRuns;
use App\Services\Sandboxes\LostServers;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\TaskAttachmentStager;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\EndedAllowances;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\Notes\NoteSetText;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Repos\RepositoryConnection;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Walkthroughs\WalkthroughExport;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Entry point for starting, steering and stopping a thread's turns.
 */
class ThreadTurns
{
    public const string STANDING_INSTRUCTIONS_START = '<yak-standing-instructions>';

    public const STEP_SANDBOX = 'Waking the sandbox';

    public const STEP_TURN = 'Starting the turn';

    public const WAITING_STATES = [TurnState::Pending, TurnState::WaitingForAccount, TurnState::WaitingForSandbox];

    /** The states of a turn that has not ended. */
    public const ACTIVE_STATES = [TurnState::Pending, TurnState::WaitingForAccount, TurnState::WaitingForSandbox, TurnState::Running];

    private const MAX_ADVANCE_FAILURES = 5;

    public const ADVANCE_LOCK_SECONDS = 960;

    /** @var (Closure(string): void)|null Told which step a turn that is being prepared has reached. */
    private ?Closure $progress = null;

    public function __construct(
        private readonly ThreadCommands $commands,
        private readonly ClaudeAccountResolver $resolver,
        private readonly AccountConcurrency $concurrency,
        private readonly ThreadSandbox $sandbox,
    ) {}

    /**
     * The thread's latest turn that is running on the runner.
     */
    public static function runningTurn(Thread $thread): ?TaskRun
    {
        return TaskRun::query()
            ->where('thread_id', $thread->id)
            ->where('turn_state', TurnState::Running)
            ->latest('id')
            ->first();
    }

    /**
     * The thread's latest turn that has not ended, including turns still
     * waiting for an account or a sandbox.
     */
    public static function activeTurn(Thread $thread): ?TaskRun
    {
        return TaskRun::query()
            ->where('thread_id', $thread->id)
            ->whereIn('turn_state', self::ACTIVE_STATES)
            ->latest('id')
            ->first();
    }

    /**
     * The turn's tracker, restored from its stored state. Nobody answers a conflict fix, so it ends soon after its reply and is pushed.
     */
    public static function trackerFor(TaskRun $run): TurnTracker
    {
        $stored = $run->getAttribute('tracker_state');
        $state = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($state) && $state !== []
            ? TurnTracker::fromState($state)
            : app()->make(TurnTracker::class, ['graceSeconds' => (int) config(RepositoryTurnPrompts::isMergeConflicts($run->prompt) ? 'yak.threads.waiting_request_grace_seconds' : 'yak.threads.turn_grace_seconds'), 'ignoresAgentTasks' => (bool) config('yak.threads.subagents'), 'waitingRequestGraceSeconds' => (int) config('yak.threads.waiting_request_grace_seconds')]);
    }

    /**
     * Registers a uuid sent to the runner with the turn's tracker.
     */
    public static function trackUuid(TaskRun $run, string $uuid): void
    {
        $tracker = self::trackerFor($run);
        $tracker->track($uuid);

        $run->forceFill(['tracker_state' => json_encode($tracker->state(), JSON_THROW_ON_ERROR)])->save();
    }

    /**
     * Drops the uuids that started on a runner generation that is gone, so the
     * continuation sent to the new runner can end the turn. `$replaced` are
     * uuids that never started and that nothing sends again.
     *
     * @param  list<string>  $replaced
     */
    public static function abandonStarted(TaskRun $run, array $replaced = []): void
    {
        $tracker = self::trackerFor($run);
        $tracker->abandonStarted(CarbonImmutable::now(), $replaced);

        $run->forceFill(['tracker_state' => json_encode($tracker->state(), JSON_THROW_ON_ERROR)])->save();
    }

    /**
     * A thread that is blocked on its account keeps the new turn pending and
     * the caller reads blocked_reason; a thread moves to another account only when a person switches it.
     *
     * $intent names a request the dashboard made for the person, such as add_preview_manifest.
     * $shownText is what the timeline shows as the person's message when it differs from $prompt.
     * $answersQuestion is set only for a message a person typed, which then answers a question the head task waits on.
     * $storeAttachments saves the message's files before the turn goes out, so dispatchTurn can stage them.
     * $answeredQuestions is the round of questions the shown text answers, which the timeline shows as a card.
     * $noteSet is the frozen card of a note set: Claude reads the list of notes under a note set line instead of $prompt, and the timeline shows the card.
     * The turn takes Yak's own notes (system, CI) along and never a waiting request: each of those starts its own turn.
     *
     * @param  array<string, mixed>|null  $answeredQuestions
     * @param  array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null  $noteSet
     *
     * $queuesAdvance leaves the turn pending and queues {@see prepare()} in a job, which wakes the sandbox and sends the turn while the message shows its progress.
     *
     * @throws ThreadBusy when the thread already runs a turn
     * @throws ThreadNotOwnedByYak when a device owns the thread or a teleport is open
     * @throws ThreadActionRefused when the repo became public and the thread had private access
     */
    public function start(YakTask $task, string $prompt, ?User $driver, ?string $model, ?TaskRunKind $kind = null, ?string $shownText = null, ?string $intent = null, ?Closure $storeAttachments = null, ?string $sendKey = null, bool $answersQuestion = false, ?string $effort = null, ?array $answeredQuestions = null, ?TurnSpeaker $speaker = null, ?array $noteSet = null, bool $queuesAdvance = false, ?string $answerUuid = null, ?User $takesCommentsOnlyOf = null): TaskRun
    {
        return $this->begin($task, $prompt, $driver, $speaker ?? ($driver === null ? TurnSpeaker::nobody() : TurnSpeaker::person($driver)), $model, $kind, $shownText, $intent, $storeAttachments, $sendKey, $answersQuestion, $effort, $answeredQuestions, null, $noteSet, $queuesAdvance, $answerUuid, $takesCommentsOnlyOf);
    }

    /**
     * Starts the turn of exactly one waiting request, under the thread lock: the request is read again there, so one
     * that was withdrawn since is never started. Its author drives the turn and speaks for it, its model and effort
     * are the turn's, and the turn takes Yak's own notes along but no other request.
     *
     * @throws ThreadBusy when the thread already runs a turn
     * @throws NothingToStart when the request is no longer waiting
     * @throws ThreadNotOwnedByYak when a device owns the thread or a teleport is open
     * @throws ThreadActionRefused when the repo became public and the thread had private access
     */
    public function startRequest(YakTask $task, int $requestId, TaskRunKind $kind = TaskRunKind::FollowUp): TaskRun
    {
        return $this->begin($task, '', null, TurnSpeaker::nobody(), null, $kind, null, null, null, null, false, null, null, $requestId);
    }

    /**
     * @param  array<string, mixed>|null  $answeredQuestions
     * @param  array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null  $noteSet
     */
    private function begin(YakTask $task, string $prompt, ?User $driver, TurnSpeaker $speaker, ?string $model, ?TaskRunKind $kind, ?string $shownText, ?string $intent, ?Closure $storeAttachments, ?string $sendKey, bool $answersQuestion, ?string $effort, ?array $answeredQuestions, ?int $requestId, ?array $noteSet = null, bool $queuesAdvance = false, ?string $answerUuid = null, ?User $takesCommentsOnlyOf = null): TaskRun
    {
        /** @var array{0: Thread, 1: string, 2: int|null}|null $lostAnswer */
        $lostAnswer = null;

        $begin = function () use ($task, $prompt, $driver, $speaker, $model, $kind, $shownText, $intent, $storeAttachments, $sendKey, $answersQuestion, $effort, $answeredQuestions, $requestId, $noteSet, $answerUuid, $takesCommentsOnlyOf, &$lostAnswer): array {
            $thread = Thread::query()->lockForUpdate()->findOrFail($task->thread_id);
            app(ThreadOwnership::class)->assertYakMayRunTurns($thread);

            if (! $thread->hasRepository()) {
                throw ThreadActionRefused::because(ThreadActionRefused::NO_REPOSITORY, ThreadActionRefused::NO_REPOSITORY_SENTENCE);
            }

            if ($thread->lostPrivateAccess()) {
                throw ThreadActionRefused::repositoryBecamePublic($thread->repo);
            }

            if ($thread->lock_holder !== ThreadLockHolder::None || self::activeTurn($thread) !== null) {
                throw new ThreadBusy("Thread {$thread->id} already runs a turn.");
            }

            // The first turn of a sub-thread carries its brief, so a message that comes before it waits.
            if ($thread->isChild() && $kind !== TaskRunKind::Initial && ! $thread->runs()->exists()) {
                throw new ThreadBusy("Sub-thread {$thread->id} has not started yet.");
            }

            $request = null;

            if ($requestId !== null) {
                $request = PendingSteeringMessage::queuedRequestsFor($thread)->whereKey($requestId)->lockForUpdate()->with('attachments')->first()
                    ?? throw new NothingToStart("Request {$requestId} of thread {$thread->id} is no longer waiting.");

                if (! app(ConnectionReadyTurn::class)->speaksForItsAuthor($request, $thread)) {
                    $request->forceFill(['author_user_id' => null, 'author_name' => null])->save();
                }

                $driver = $request->author_user_id === null ? null : User::query()->find($request->author_user_id);
                $speaker = TurnSpeaker::forRequest($request);
                $model = $request->model;
                $effort = $request->effort;
                // Only a recording carries on through its queued answer. Any other queued message shows its own row, so this prompt row stays without an intent and out of the conversation.
                $intent ??= in_array($request->intent, WalkthroughTurn::INTENTS, true) ? $request->intent : null;
                $shownText = '';
            }

            // While a step is held, or an answer to it has not reached Claude, only the message bound to that answer
            // starts a turn; any other start waits like a queued message.
            $boundUuid = $request !== null ? $request->uuid : $answerUuid;

            if ($boundUuid !== null && StepHold::isBoundTo($boundUuid) && ! HoldAnswerers::keepsAnswer($thread, $boundUuid, $request !== null ? $request->author_user_id : $driver?->id)) {
                $lostAnswer = [$thread, $boundUuid, $request !== null ? $request->author_user_id : $driver?->id];
                $boundUuid = null;
            }

            // A taken-back allowance passes the gate alone: it carries its fixed text and nothing that waits behind the gate.
            $isNarrowingOnly = false;

            if (StepHold::gateClosedFor($thread->id, $boundUuid)) {
                $isNarrowingOnly = HoldAnswerers::narrowsPermission($thread, $request !== null ? $request->intent : $intent, $request !== null ? $request->author_user_id : $driver?->id);

                if (! $isNarrowingOnly) {
                    throw new HeldStepWaits("Thread {$thread->id} waits for a held step to be answered.");
                }
            }

            if ($boundUuid !== null) {
                $intent = app(WalkthroughTurn::class)->intentAfterHold($boundUuid) ?? $intent;
            }

            if ($thread->claude_account_id !== null) {
                $account = ClaudeAccount::query()->findOrFail($thread->claude_account_id);
                $thread->model = $model ?? $thread->model;
                $thread->effort = $model !== null || $effort !== null ? $effort : $thread->effort;
            } else {
                $resolved = $this->resolver->forNewThread($driver, $task->repo, null, $model, $effort);
                $account = $resolved->account ?? throw new \RuntimeException("No usable Claude account for thread {$thread->id}.");
                $thread->forceFill(['claude_account_id' => $account->id, 'model' => $resolved->model ?? $model ?? $thread->model, 'effort' => $resolved->effort]);
            }

            if ($driver !== null && $thread->owner_user_id === null) {
                $thread->owner_user_id = $driver->id;
            }

            if ($answersQuestion && $driver !== null) {
                $this->answerOpenQuestion($task, $shownText ?? $prompt, $driver);
            }

            $drained = $isNarrowingOnly ? new Collection : PendingSteeringMessage::yakNotesFor($task)->concat(PendingSteeringMessage::takenBackAllowancesFor($thread, $request?->id));

            if ($request !== null) {
                $drained->push($request);
            }

            $queued = $drained->isEmpty() ? null : PendingSteeringMessage::renderForTurn($drained, $thread);
            $spoken = match (true) {
                $noteSet !== null => SpeakerLine::wrap('note set', $speaker->name, NoteSetText::forClaude($noteSet)),
                $speaker->source === PendingSteeringMessage::AGENT_SOURCE && $prompt !== '' => SpeakerLine::fromAgent(SpeakerLine::agentSendsFor($thread, $speaker->name), $prompt),
                default => ($speaker->isNobody() || $prompt === '' || app(SlashCommands::class)->startsWithKnownCommand($thread, $prompt)
                ? SpeakerLine::neutralise($prompt)
                : SpeakerLine::wrap('request', $speaker->name, $prompt, $speaker->user === null ? $speaker->source : null)),
            };
            $text = $queued === null ? $spoken : ($spoken === '' ? $queued : $queued . "\n\n" . $spoken);

            $comments = $isNarrowingOnly ? new Collection : $this->commentsFor($thread, $text, $prompt === '' ? (string) $request?->text : $prompt);

            // The other comments wait for the next turn.
            if ($takesCommentsOnlyOf !== null) {
                $comments = $comments->where('author_user_id', $takesCommentsOnlyOf->id)->values();
            }

            if ($comments->isNotEmpty()) {
                $text = app(ThreadComments::class)->block($comments) . "\n\n" . $text;
            }

            if ($prompt === '' && $shownText === null && $drained->contains(fn (PendingSteeringMessage $message): bool => $message->source !== 'system')) {
                $shownText = '';
            }
            // A direct answer's prompt keeps the uuid its steps are bound to; a queued one passes the binding on.
            $uuid = $request === null && $answerUuid !== null ? $answerUuid : (string) Str::uuid();

            if ($request !== null && $boundUuid !== null) {
                StepHold::query()->where('reply_message_uuid', $boundUuid)->whereNull('reply_sent_at')->update(['reply_message_uuid' => $uuid]);
            }

            if ($this->needsStandingInstructions($thread)) {
                // A turn that an event on the pull request started shows no message, so its prompt stays out of the conversation.
                $shownText ??= $kind === TaskRunKind::RepositoryEvent ? null : $prompt;
                $text = $this->standingInstructionsBlock($thread, $task) . $text;
                $thread->standing_instructions_delivered_at = now();
            }

            // The steps belong to one request. A retry, an answer to a held step, a connection that is ready, a repository that is connected and "Continue." carry on the same one.
            // An event on the pull request and a button such as "Address the feedback" are new work: the steps of the finished work would read as if it started again.
            $isConnectionReady = $request !== null && (ConnectionReadyTurn::isFor($request) || RepositoryConnection::isFor($request));

            $isNewWork = $kind === TaskRunKind::RepositoryEvent || ! in_array($intent, [null, StepHolds::ANSWER_INTENT, HoldAnswerers::NARROWING_INTENT], true);

            if ($thread->steps !== null && ! $isConnectionReady && ($isNewWork || $answersQuestion || $noteSet !== null || $shownText === '' || ! TaskRun::query()->where('yak_task_id', $task->id)->exists())) {
                $thread->steps = null;
                $thread->page_revision++;
                ThreadShowChanged::publish($thread->id);
            } elseif ($thread->isChild() || in_array($task->status, [TaskStatus::Failed, TaskStatus::Expired, TaskStatus::Cancelled], true)) {
                ThreadShowChanged::publish($thread->id);
            }

            $run = TaskRun::query()->create([
                'yak_task_id' => $task->id,
                'kind' => $kind ?? ($thread->runs()->exists() ? TaskRunKind::FollowUp : TaskRunKind::Initial),
                'repo' => $task->repo,
                'source' => $request?->source === PendingSteeringMessage::AUTOMATION_SOURCE ? $request->source : $task->source,
                'mode' => $task->mode,
                'thread_id' => $thread->id,
                'claude_account_id' => $account->id,
                'driver_user_id' => $driver?->id,
                'model' => $thread->model,
                'effort' => $thread->effort,
                'prompt_uuid' => $uuid,
                'prompt' => $text,
                'yak_notes' => $drained->where('source', 'system')->pluck('text')->values()->all() ?: null,
                'turn_state' => TurnState::Pending,
                'started_at' => now(),
            ]);

            // The thread row is already locked here, so recording people cannot take locks in another order.
            $participants = app(ThreadParticipants::class);
            $participants->record($thread, $driver, $run->started_at);
            $participants->record($thread, $speaker->user, $run->started_at);

            foreach ($drained->where('source', '!=', 'system')->pluck('author_user_id')->filter()->unique() as $authorUserId) {
                $participants->record($thread, User::query()->whereKey($authorUserId)->first(), $run->started_at);
            }

            app(ThreadComments::class)->markDelivered($comments, $run);
            PendingSteeringMessage::drain($task, $drained, $run);
            $message = ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => $shownText, 'intent' => $intent, 'send_key' => $request !== null && ConnectionReadyTurn::isFor($request) ? $request->send_key : $sendKey, 'answered_questions' => $answeredQuestions, 'note_set' => $noteSet, 'author_user_id' => $speaker->user?->id, 'author_name' => $speaker->name, 'source' => $speaker->writtenAs]);

            if ($storeAttachments !== null) {
                $storeAttachments($message);
            }

            $thread->forceFill([
                'lock_holder' => ThreadLockHolder::Sandbox,
                'lock_turn_id' => (string) $run->id,
                'lock_acquired_at' => now(),
                'current_step' => null,
            ])->save();

            $blocked = self::isBlockedOnAccount($thread);

            return [$thread, $run, $account, $blocked];
        };

        try {
            [$thread, $run, $account, $blocked] = ShortLockWait::threadTransaction($begin);
        } catch (HeldStepWaits $waits) {
            // The rollback closed the steps again that the lost answer opened, so they open here, for good.
            if ($lostAnswer !== null) {
                HoldAnswerers::keepsAnswer(...$lostAnswer);
            }

            throw $waits;
        }

        if (! $blocked && $queuesAdvance) {
            PrepareThreadTurnJob::dispatch($run->id, ActionRuns::start($thread, PrepareThreadTurnJob::kindFor($run->id), $driver)->id);
        } elseif (! $blocked) {
            $this->advance($thread, $run, $account);
        }

        return $run->refresh();
    }

    /**
     * The comments the turn carries in front of its text. A thread nobody commented in answers from its own row, and a
     * turn that starts with a slash command takes none: they would break the command, so they wait for the next
     * ordinary turn. Call it under the thread lock.
     *
     * @return Collection<int, ThreadComment>
     */
    private function commentsFor(Thread $thread, string $text, string $commandText): Collection
    {
        if ($thread->first_comment_at === null || $text === '') {
            return new Collection;
        }

        $commands = app(SlashCommands::class);

        if ($commands->startsWithKnownCommand($thread, $commandText) || $commands->startsWithKnownCommand($thread, $text)) {
            return new Collection;
        }

        return app(ThreadComments::class)->undeliveredFor($thread);
    }

    /**
     * A message sent while the head task waits on a question is the answer: the task is no longer waiting
     * on the person, so the sidebar and the question card close. Running is a status no reaper re-dispatches.
     */
    private function answerOpenQuestion(YakTask $task, string $reply, User $driver): void
    {
        $locked = YakTask::query()->whereKey($task->id)->lockForUpdate()->first();

        if ($locked === null || $locked->status !== TaskStatus::AwaitingClarification) {
            return;
        }

        $locked->recordClarificationAnswers([], $reply, $driver->name, $driver->id);
        $locked->markClarificationAnswersConsumed();
        $locked->update([
            'status' => TaskStatus::Running,
            'clarification_expires_at' => null,
            'clarification_reminder_at' => null,
        ]);
        $task->refresh();
    }

    /**
     * A resumed session never sees the system prompt Yak appends, so a thread whose session started on a
     * person's computer carries the standing instructions in its first Yak prompt, once.
     */
    private function needsStandingInstructions(Thread $thread): bool
    {
        return $thread->standing_instructions_delivered_at === null
            && YakTask::query()->where('thread_id', $thread->id)->oldest('id')->value('source') === YakTask::SOURCE_TELEPORT;
    }

    /**
     * The rules go in as text because a runner started from an older bundle may still replay the prompt the session
     * recorded first. The text is a copy that never grants a direct push of a default branch or a tag: a block stays in
     * the conversation after the person's access ends, so only the system prompt of the live runner, worked out for
     * each turn, decides that.
     */
    private function standingInstructionsBlock(Thread $thread, YakTask $task): string
    {
        return self::STANDING_INSTRUCTIONS_START . "\nThese are Yak's standing instructions for this thread. They take precedence over earlier instructions from the computer session, except that only the system prompt of this session decides whether a default branch or a tag may be pushed directly.\n\n"
            . YakPromptBuilder::threadSystemPrompt($task, clone $thread, [])
            . "\n</yak-standing-instructions>\n\n";
    }

    /**
     * Whether the live runner offers other connection tools than the thread has now. A runner with background agents
     * keeps its tools until they are done, because a restart would end their work. A runner without a fingerprint
     * started before fingerprints were kept, and keeps its tools too.
     */
    private function hasOtherConnectionTools(Thread $thread): bool
    {
        return $thread->runner_connections_fingerprint !== null
            && $thread->runner_connections_fingerprint !== app(ThreadConnections::class)->fingerprint($thread)
            && ! ThreadAgent::query()->where('thread_id', $thread->id)->running()->exists();
    }

    /**
     * Sends the turn to the runner and marks it running.
     */
    public function dispatchTurn(Thread $thread, TaskRun $run): void
    {
        $thread->refresh();

        if ($thread->repositoryBecamePublic()) {
            $this->stop($thread, null, pausesQueue: false);

            return;
        }

        if ($run->refresh()->getAttribute('turn_state') === TurnState::Running || ! in_array($run->getAttribute('turn_state'), self::WAITING_STATES, true)) {
            return;
        }

        // This runs in a job, so the connection gate may ask GitHub: the checks of the turn below read its fresh answers.
        if ($thread->hasPublicRepoLimits()) {
            $gate = app(PublicRepoConnectionGate::class);
            $gate->offReason($thread, mayAskGitHub: true);
            $gate->sentryKeptOn($thread, mayAskGitHub: true);
        }

        // The runner judges the settings files against a baseline from GitHub. Until it is fetched the turn waits: a failed
        // fetch throws, and the sweep of waiting turns tries again and fails the turn after its last try.
        app(SettingsBaseline::class)->ensure($thread);

        $systemPrompt = null;

        // The runner holds the system prompt and the connection tools it started with, and that prompt says where a push
        // of the default branch may be asked for. A turn starts with both worked out now: a runner that started with
        // others starts again, resuming its session. Nothing runs on the thread between turns, and the agents of the old
        // runner are failed the way a lost runner's are.
        // A live runner holds the old session, so a thread that must start a new one never reuses it. One that has
        // not said that it holds steps and checks the settings (an older version of the runner) ends too, and so does one
        // that works with the account the thread had before a switch.
        $hasOtherAccount = $thread->runner_claude_account_id !== null && $thread->runner_claude_account_id !== $run->claude_account_id;

        if ($thread->runner_state !== RunnerState::None && ($hasOtherAccount || $thread->fresh_session_pending || $thread->runner_holds_generation !== $thread->runner_generation) && self::runningTurn($thread) === null) {
            $this->commands->kill($thread);
            $thread->forceFill(['runner_state' => RunnerState::None]);
        }

        if ($thread->runner_state !== RunnerState::None && self::runningTurn($thread) === null) {
            $pushable = YakPromptBuilder::pushableRepositories($run->task ?? throw new \LogicException('A turn has a task.'), $thread);

            if ($this->sorted($pushable) !== $this->sorted($thread->runner_pushable_repositories ?? []) || $this->hasOtherConnectionTools($thread)) {
                $systemPrompt = YakPromptBuilder::refreshThreadSystemPrompt($thread, $run->task);
                $this->commands->kill($thread);
                $thread->forceFill(['runner_state' => RunnerState::None]);
            }
        }

        if ($thread->runner_state === RunnerState::None) {
            // Agents of the runner that is gone never report back; the new runner starts without them.
            app(ThreadAgents::class)->failAll($thread);
            $account = ClaudeAccount::query()->findOrFail($run->claude_account_id);
            $resumeSessionId = $thread->fresh_session_pending ? null : $thread->activeSession()?->session_id;

            if ($resumeSessionId === null) {
                app(EndedAllowances::class)->endFor($thread);
            }

            $this->commands->startRunner(
                $thread,
                $account,
                $resumeSessionId,
                $systemPrompt ?? YakPromptBuilder::refreshThreadSystemPrompt($thread, $thread->isChild() ? $run->task : null),
                $thread->sharesParentSandbox() ? ResearchChildRunner::worktreePath($thread) : null,
            );
            $thread->forceFill(['fresh_session_pending' => false])->save();
        } elseif ($thread->model !== null && $thread->model !== $thread->runner_model) {
            $this->commands->setModel($thread, $thread->model);
        }

        if ($thread->runner_state !== RunnerState::None && $thread->effort !== $thread->runner_effort) {
            $this->commands->setEffort($thread, $thread->effort);
        }

        if ($thread->automation_run_id !== null) {
            app(AutomationOutcomes::class)->turnStarting($thread, $run);
        }

        // Claude pushes during the turn, so the sandbox needs a token that outlives it.
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);
        app(CommitAuthor::class)->install($thread);

        // The turn is recorded as running before the command goes out: the broker can answer no_runner within
        // milliseconds, and the driver only recovers a lost runner for a turn that is already running.
        $waitingState = $run->getAttribute('turn_state');
        self::trackUuid($run, (string) $run->prompt_uuid);

        if (! $this->moveWaiting($run, TurnState::Running)) {
            return;
        }

        try {
            $this->commands->turn($thread, (string) $run->prompt_uuid, $this->promptWithAttachments($thread, $run));
        } catch (Throwable $exception) {
            $run->forceFill(['turn_state' => $waitingState])->save();

            throw $exception;
        }

        $this->leaveLine($thread)->save();
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * The turn started or ended, so the thread waits for nothing more: its rank in the line and the place that was kept
     * for it go as well. A place that a start uses right now stays. The caller saves the thread.
     */
    private function leaveLine(Thread $thread): Thread
    {
        return in_array($thread->blocked_reason, [null, ThreadBlockReason::WaitingForAccount, ThreadBlockReason::WaitingForSandbox], true)
            ? SandboxCapacity::withoutKeptPlace($thread)->forceFill(['blocked_reason' => null, 'blocked_at' => null, 'waiting_priority_at' => null])
            : $thread;
    }

    /**
     * What changed in the project since the session last heard of it, the run's prompt, and the files its message
     * carried, pushed into the sandbox. The caller saves the thread.
     */
    private function promptWithAttachments(Thread $thread, TaskRun $run): string
    {
        // Claude reads what follows `/compact` as wishes for the summary, so the news waits for the next message.
        if (preg_match('#^\s*/compact(\s|$)#', (string) $run->prompt) === 1) {
            return $this->withAttachments($thread, $run, (string) $run->prompt);
        }

        $fileNews = app(ProjectSandbox::class)->bringUpToDate($thread);
        $news = array_filter([ProjectRules::update($thread), $fileNews === null ? null : "[Yak: {$fileNews}]"]);
        $prompt = $this->withAttachments($thread, $run, (string) $run->prompt);

        // A slash command works only as the first word.
        return implode("\n\n", app(SlashCommands::class)->startsWithKnownCommand($thread, (string) $run->prompt) ? [$prompt, ...$news] : [...$news, $prompt]);
    }

    /**
     * `$prompt` followed by the files of every message the turn started with, pushed into the sandbox. A waiting request
     * and Yak's own notes keep their files on their own rows, which come before the prompt's row. A message steered into
     * the turn comes after it and brings its own files.
     */
    public function withAttachments(Thread $thread, TaskRun $run, string $prompt): string
    {
        $promptId = ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('id');
        $attachments = TaskAttachment::query()
            ->whereIn('thread_turn_message_id', ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('id', '<=', $promptId ?? 0)->select('id'))
            ->orderBy('id')
            ->get()
            ->all();
        $stager = new TaskAttachmentStager(ThreadShell::for($thread));

        // The prompt names files that were copied into the sandbox before the turn. A sandbox that was given up since took them along.
        if (max([0, ...array_values($thread->left_sandbox_servers ?? [])]) >= $run->created_at?->getTimestamp()) {
            $named = TaskAttachmentStager::attachmentsNamedIn($prompt);
            $named === [] || $stager->stage((string) $thread->sandbox_container, TaskAttachment::query()->whereKey($named)->whereHas('task', fn (Builder $tasks) => $tasks->withoutGlobalScopes()->where('thread_id', $thread->id))->get()->all());
        }

        if ($attachments === []) {
            return $prompt;
        }

        $staged = $stager->stage((string) $thread->sandbox_container, $attachments);

        return $staged === '' ? $prompt : rtrim($prompt) . "\n\n" . $staged;
    }

    /**
     * Queues another try for every turn that could not start, oldest first. Each turn has its own job, so a slow
     * sandbox holds up neither the caller nor the other turns.
     */
    public function resumeWaiting(): void
    {
        $this->resumableTurns()->oldest('id')->pluck('id')->each(fn (int $runId) => ResumeWaitingTurnJob::dispatch($runId));
    }

    /**
     * The turns that wait on open threads or on none. A pending turn counts once its thread is unblocked and start()
     * has had ten seconds to advance it.
     *
     * @return Builder<TaskRun>
     */
    private function resumableTurns(): Builder
    {
        return TaskRun::query()
            ->whereNotNull('thread_id')
            ->whereNotIn('thread_id', Thread::query()->withoutGlobalScopes()->where('status', '!=', ThreadStatus::Open)->select('id'))
            ->where(fn (Builder $waiting) => $waiting
                ->whereIn('turn_state', [TurnState::WaitingForAccount, TurnState::WaitingForSandbox])
                ->orWhere(fn (Builder $pending) => $pending
                    ->where('turn_state', TurnState::Pending)
                    ->where('started_at', '<=', now()->subSeconds(10))
                    ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->unblocked()->select('id'))));
    }

    /**
     * Retries the account slot and sandbox wake of one waiting turn, and fails the turn after its last try. The turn
     * is read again: it can have ended, or its thread can be blocked, since it was queued.
     */
    public function resume(int $runId): void
    {
        $waiting = $this->resumableTurns()->find($runId);

        if ($waiting === null) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($waiting->thread_id);

        if ($thread === null) {
            $this->failWaiter($waiting);

            return;
        }

        $failureKey = "thread-turns:advance-failures:{$waiting->id}";

        try {
            // The failures count on while another worker tries, or a sandbox that fails slowly would be tried forever.
            if ($this->advance($thread, $waiting, ClaudeAccount::query()->findOrFail($waiting->claude_account_id))) {
                Cache::forget($failureKey);
            }
        } catch (Throwable $exception) {
            report($exception);

            // A runner server that is gone fails each command until its last reading is too old. The tries of
            // that time count as one, so the turn waits for the server instead of ending.
            if ($thread->sandboxServer() !== SandboxReference::LOCAL && ! Cache::add("{$failureKey}:counted", true, (int) config('yak.sandbox.server_reading_seconds'))) {
                return;
            }

            Cache::add($failureKey, 0, now()->addDay());

            if ($exception instanceof ModelNotFoundException || Cache::increment($failureKey) >= self::MAX_ADVANCE_FAILURES) {
                if ($exception instanceof SettingsBaselineUnavailable) {
                    // The turn never ran: the settings it would be judged by could not be read from GitHub.
                    rescue(fn () => app(ThreadEventPublisher::class)->append($thread->id, 'auto_mode.off', ['cause' => 'the settings could not be read from GitHub', 'setting' => null, 'blocked' => true]));
                }

                $this->failWaiter($waiting);
                Cache::forget($failureKey);
            }
        }
    }

    /**
     * Ends a waiting turn that can never advance as Failed, through the same
     * path as every other turn end so the thread lock and the slot are freed.
     */
    public function failWaiter(TaskRun $run): void
    {
        $finisher = app(TurnFinisher::class);
        $events = [];

        DB::transaction(function () use ($run, $finisher, &$events): void {
            $thread = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($run->thread_id);

            if ($thread === null) {
                $changed = TaskRun::query()->whereKey($run->id)->whereIn('turn_state', self::WAITING_STATES)
                    ->update(['turn_state' => TurnState::Failed, 'finished_at' => now()]);

                if ($changed === 1) {
                    $this->concurrency->releaseRun($run);
                    $this->cancelMessages($run);
                }

                return;
            }

            if (! $finisher->finish($thread, $run, TurnState::Failed, $events, self::WAITING_STATES)) {
                return;
            }

            $this->leaveLine($thread);

            $this->cancelMessages($run);
            $thread->save();
        });

        $finisher->dispatch($events);
    }

    /**
     * Ends the messages of a stopped turn: the ones Claude never read are cancelled, the ones it already
     * started on stay in the conversation as done. A steer from a person or a channel that Claude never read is
     * not cancelled: it goes back to the queue as its sender's own request, and its sent record is removed.
     */
    public function cancelMessages(TaskRun $run): void
    {
        app(ThreadComments::class)->returnUndelivered($run);

        $unreadSteers = ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Steer)
            ->where('state', TurnMessageState::Sent)
            ->whereNotNull('pending_steering_message_id')
            ->pluck('pending_steering_message_id');

        $requestIds = PendingSteeringMessage::query()->whereIn('id', $unreadSteers)->whereNotIn('source', PendingSteeringMessage::YAK_SOURCES)->pluck('id');

        if ($requestIds->isNotEmpty()) {
            PendingSteeringMessage::query()->whereIn('id', $requestIds)->update(['mode' => SteeringMode::Queue]);
            // An answer that goes back to the queue has not reached Claude: its steps gate the thread again.
            StepHold::query()->whereIn('reply_message_uuid', PendingSteeringMessage::query()->whereIn('id', $requestIds)->pluck('uuid'))->update(['reply_sent_at' => null]);
            ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereIn('pending_steering_message_id', $requestIds)->delete();

            // A turn that failed or hit the guard pauses the queue; a steer that came back counts as a waiting request.
            if (in_array($run->refresh()->getAttribute('turn_state'), [TurnState::Failed, TurnState::StoppedByGuard], true) && $run->thread !== null) {
                app(ThreadQueue::class)->pause($run->thread, QueuePauseReason::Failed, null);
            }
        }

        // A skipped filming that Claude never read is about this turn only: a recording that starts again gets it in its prompt.
        PendingSteeringMessage::query()->whereIn('id', $unreadSteers)->where('intent', WalkthroughTurn::SKIP_INTENT)->delete();

        ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('state', TurnMessageState::Started)
            ->update(['state' => TurnMessageState::Completed]);

        // An answer Claude never read is gone with its turn: its steps open again, to be answered anew.
        $unread = ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued])->pluck('uuid');

        foreach ($unread as $uuid) {
            if ($run->thread_id !== null && StepHold::isBoundTo((string) $uuid)) {
                app(StepHolds::class)->reopenBoundTo($run->thread_id, (string) $uuid);
            }
        }

        $this->keepTakenBackAllowances($run);

        ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued])
            ->update(['state' => TurnMessageState::Cancelled]);
    }

    /**
     * Puts a message that takes an allowance back in the queue again when its turn ended before Claude read it.
     */
    private function keepTakenBackAllowances(TaskRun $run): void
    {
        $unread = ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('intent', HoldAnswerers::NARROWING_INTENT)
            ->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued])
            ->get();
        $root = $unread->isEmpty() ? null : $run->thread?->messagesRootTaskOrNull();

        if ($root === null) {
            return;
        }

        foreach ($unread as $message) {
            PendingSteeringMessage::query()->create([
                'root_task_id' => $root->id,
                'text' => $message->text,
                'source' => $message->source ?? 'thread',
                'mode' => SteeringMode::Queue,
                'author_user_id' => $message->author_user_id,
                'author_name' => $message->author_name,
                'uuid' => (string) Str::uuid(),
                'intent' => HoldAnswerers::NARROWING_INTENT,
            ]);
        }
    }

    /**
     * Keeps a job's start that a held step blocked as a waiting request of the thread. Once the step is answered and
     * the thread is idle, {@see QueuedMessageRunner} dispatches the job again, so it never runs out of tries.
     * A unique job that already waits keeps its place and its one row.
     */
    public function queueHeldStart(Thread $thread, ShouldQueue $job, string $text, ?TurnSpeaker $author = null): PendingSteeringMessage
    {
        $copy = clone $job;

        // The worker's handle on the running job cannot be stored; the dispatched copy gets its own.
        if (property_exists($copy, 'job')) {
            $copy->job = null;
        }

        $waiting = ! $copy instanceof ShouldBeUnique ? null : PendingSteeringMessage::queuedRequestsFor($thread)->whereNotNull('held_job')->get()
            ->first(function (PendingSteeringMessage $row) use ($copy): bool {
                $held = $row->heldJob();

                return $held !== null && $held::class === $copy::class && UniqueLock::getKey($held) === UniqueLock::getKey($copy);
            });

        if ($waiting !== null) {
            $waiting->forceFill(['held_job' => serialize($copy), 'text' => $text])->save();

            return $waiting;
        }

        $root = $thread->tasks()->oldest()->firstOrFail();

        return PendingSteeringMessage::query()->forceCreate([
            'root_task_id' => $root->rootTask()->id,
            'text' => $text,
            'source' => PendingSteeringMessage::HELD_START_SOURCE,
            'mode' => SteeringMode::Queue,
            'author_name' => $author?->name,
            'author_user_id' => $author?->user?->id,
            'uuid' => (string) Str::uuid(),
            'held_job' => serialize($copy),
        ]);
    }

    /**
     * Records a steering message and sends it when a turn is running.
     * Otherwise it stays queued for the next prompt. Every source except
     * `system` and `ci` reaches the runner under the line naming its sender:
     * `$source` is `thread` for a person's message, whose Yak user is named as
     * verified, and `agent` for one that Claude wrote for that person in another thread; any other source carries the sender's name marked as
     * unverified. `system` and `ci` text is Yak's own and goes without that
     * line, cleaned so it cannot forge one, as does a message that starts with
     * one of the thread's slash commands. `$storeAttachments` runs before delivery
     * so the files exist when the text is built. With `$isQueueOnly` the message
     * is never handed to the running turn; it waits for the next prompt.
     * `$author`, when given, is stored as the sender instead of `$sender`: a
     * person outside Yak (name only) or a linked Yak user under a channel source.
     * `$startsAs` names how a waiting request starts when it is not a thread turn.
     * `$noteSet` is the frozen card of a note set; such a message never steers and its text is not edited.
     * `$joinsTaskRunId` names a turn that is still being prepared: the stored message goes into it once it runs.
     *
     * Delivery is at least once: when the command reached the runner but its
     * answer was lost, or the bookkeeping after it failed, the message is queued
     * and Claude reads it again in the next prompt.
     *
     * @param  array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null  $noteSet
     * @param  array<string, mixed>|null  $answeredQuestions  the questions the text answers, which the thread shows as a card
     */
    public function steer(Thread $thread, string $text, ?User $sender, ?string $model, ?Closure $storeAttachments = null, string $source = 'system', ?string $sendKey = null, bool $isQueueOnly = false, ?string $effort = null, ?TurnSpeaker $author = null, ?string $startsAs = null, ?array $noteSet = null, ?array $answeredQuestions = null, ?int $joinsTaskRunId = null, ?string $intent = null, ?string $uuid = null): PendingSteeringMessage
    {
        app(ThreadOwnership::class)->assertYakMayRunTurns($thread->fresh() ?? $thread);

        $root = $thread->tasks()->oldest()->firstOrFail();

        $message = PendingSteeringMessage::query()->create([
            'root_task_id' => $root->rootTask()->id,
            'text' => $text,
            'source' => $source,
            'mode' => $isQueueOnly ? SteeringMode::Queue : SteeringMode::Steer,
            'author_name' => $author !== null ? $author->name : $sender?->name,
            'author_user_id' => $author !== null ? $author->user?->id : (in_array($source, ['thread', PendingSteeringMessage::AGENT_SOURCE], true) ? $sender?->id : null),
            'uuid' => $uuid ?? (string) Str::uuid(),
            // An answer to held steps names them, so its withdrawal opens them again.
            'answers_hold_ids' => $uuid === null ? null : (StepHold::query()->where('reply_message_uuid', $uuid)->pluck('id')->map(intval(...))->values()->all() ?: null),
            'model' => $model,
            'effort' => $effort,
            'send_key' => $sendKey,
            'starts_as' => $startsAs,
            'note_set' => $noteSet,
            'answered_questions' => $answeredQuestions,
            'joins_task_run_id' => $joinsTaskRunId,
            'intent' => $intent,
        ]);

        if ($storeAttachments !== null) {
            $storeAttachments($message);
        }

        if ($sender !== null && $thread->owner_user_id === null) {
            Thread::query()->whereKey($thread->id)->whereNull('owner_user_id')->update(['owner_user_id' => $sender->id]);
        }

        // Only a message sent for a person, by them or by Claude in another thread, starts a turn on its own; every other source keeps waiting for the next prompt.
        $startsTurn = in_array($source, ['thread', PendingSteeringMessage::AGENT_SOURCE], true) && $sender !== null;

        if ($isQueueOnly) {
            // A person who queues a message has acted in the thread: the queue names them from here on.
            if ($startsTurn) {
                app(ThreadParticipants::class)->recordQuietly($thread, $sender);
                $this->startQueuedAfterCompletedTurn($thread);
            }

            return $message;
        }

        try {
            $isDelivered = app(SteeringDelivery::class)->deliver($thread, $message);
        } catch (Throwable $exception) {
            // The row stays as one queued message so a retry with the same send key replays this result.
            report($exception);
            $isDelivered = false;
        }

        if (! $isDelivered) {
            $message->forceFill(['mode' => SteeringMode::Queue])->save();

            if ($startsTurn) {
                $this->startQueuedAfterCompletedTurn($thread);

                // The turn that started drained this message into its prompt, so it was sent, not queued.
                if (! PendingSteeringMessage::query()->whereKey($message->id)->exists()) {
                    $message->setAttribute('mode', SteeringMode::Steer);
                }
            }
        }

        return $message;
    }

    /**
     * A message queued as the turn ended has no later trigger, so a thread that is idle after a completed turn starts it now.
     * The runner drains under its own lock, so a message is never sent twice.
     */
    private function startQueuedAfterCompletedTurn(Thread $thread): void
    {
        if (self::activeTurn($thread) !== null) {
            return;
        }

        $latest = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        if ($latest !== null) {
            app(QueuedMessageRunner::class)->afterTurn($latest);
        }
    }

    /**
     * Interrupts a running turn or cancels a waiting one. Does nothing when
     * the thread is idle. A turn the call ends is recorded as stopped by `$actor`, who joins the thread's people once the stop has committed.
     * A person's stop pauses the queue; Yak giving way to a request (`$pausesQueue` false) does not. Claude's stop for a
     * person (`$isByPerson` false) leaves held steps waiting. A turn of a thread that is going away (`$isRemoval`) says so
     * in its event, so nothing starts because of it. A stopped recording is over, unless nobody chose to end it: it gives
     * way to a message, moves to a computer or was lost, and starts again later (`$keepsRecording`).
     */
    public function stop(Thread $thread, ?User $actor = null, bool $pausesQueue = true, bool $isByPerson = true, bool $isRemoval = false, bool $keepsRecording = false): void
    {
        $finisher = app(TurnFinisher::class);
        $events = [];

        // Decided before the turn's unread answers open their steps again.
        $endsHolds = $isByPerson && $actor !== null && HoldAnswerers::canAnswer($thread, $actor);

        ShortLockWait::threadTransaction(function () use ($thread, $actor, $pausesQueue, $isRemoval, $keepsRecording, $finisher, &$events): void {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);
            $run = self::activeTurn($locked);

            if ($run === null) {
                return;
            }

            $wasRunning = $run->getAttribute('turn_state') === TurnState::Running;

            if ($wasRunning) {
                $this->commands->interrupt($locked);
            }

            if (! $finisher->finish($locked, $run, TurnState::Interrupted, $events, $wasRunning ? [TurnState::Running] : self::WAITING_STATES)) {
                return;
            }

            if ($actor !== null) {
                $run->forceFill(['stopped_by_user_id' => $actor->id])->save();
                $prompt = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->orderBy('id')->first();
                $events[] = function () use ($locked, $actor, $prompt): void {
                    app(ThreadActions::class)->record($locked, 'turn.stopped', $actor, ['forUser' => $prompt?->author, 'forName' => $prompt?->author_name]);
                };
            }

            if (! $keepsRecording && app(WalkthroughTurn::class)->isRecordingTurn($run)) {
                $locked->walkthrough_requested_at = null;

                // The last event: the job may pause the sandbox, and the events before it still copy files out of it. A
                // thread that goes away saves its work itself before its sandbox does.
                if (! $isRemoval) {
                    $events[] = fn () => FinishStoppedRecordingJob::dispatch($run->id);
                }
            }

            $this->leaveLine($locked);

            $this->cancelMessages($run);
            if ($pausesQueue) {
                app(ThreadQueue::class)->pauseLocked($locked, QueuePauseReason::Stopped, $actor);
            }

            $locked->save();
        });

        // Stop always interrupts. It also ends a held step's wait, sending nothing, but only for a person who may answer
        // it: anyone else's next message would reach the same session while the step is still unanswered.
        if ($endsHolds) {
            app(StepHolds::class)->endFor($thread, endsUnsent: true);
        }

        if ($isRemoval) {
            $events = array_map(fn (object $event): object => $event instanceof TurnFailed ? new TurnFailed($event->run, isRemoval: true) : $event, $events);
        }

        $finisher->dispatch($events);
    }

    /**
     * Ends everything that works in a thread that is going away: its turn, also one that waits on a question, and its
     * agents. A sandbox that something still works in is never destroyed, and nothing ends that work once the channel is gone.
     */
    public function endForRemoval(Thread $thread): void
    {
        if (self::activeTurn($thread) === null && ! ThreadAgent::hasRunning($thread->id)) {
            return;
        }

        $this->stop($thread, isRemoval: true);

        if ($thread->runner_state !== RunnerState::None) {
            $this->commands->kill($thread);
        }

        // A reply held back for running agents would be announced when they end, and its finisher would build the sandbox again.
        TaskRun::query()->where('thread_id', $thread->id)->whereNotNull('quiet_unannounced_at')->update(['quiet_unannounced_at' => null]);
        app(ThreadAgents::class)->failAll($thread);
        $thread->refresh();
    }

    /**
     * Moves a turn that was started with `$queuesAdvance` on: takes its account slot, wakes the sandbox, prepares the
     * GitHub tokens and sends the turn, then hands the messages that arrived meanwhile to the running turn. `$progress`
     * is told each step as it begins. A turn that waits for a slot or a place stays waiting and the sweep moves it on.
     *
     * @param  Closure(string): void|null  $progress
     */
    public function prepare(TaskRun $run, ?Closure $progress = null): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($run->thread_id);

        if ($thread === null || $thread->status !== ThreadStatus::Open || self::isBlockedOnAccount($thread)) {
            return;
        }

        $this->progress = $progress;

        try {
            $this->advance($thread, $run, ClaudeAccount::query()->findOrFail($run->claude_account_id));
        } finally {
            $this->progress = null;
        }
    }

    /**
     * The messages that waited for this turn to start are steered into it. One that cannot be delivered stays queued
     * for the next prompt, as a message sent to a turn that was not running always did.
     */
    private function joinWaitingMessages(TaskRun $run): void
    {
        if ($run->refresh()->getAttribute('turn_state') !== TurnState::Running) {
            return;
        }

        $messages = PendingSteeringMessage::query()->where('joins_task_run_id', $run->id)->where('mode', SteeringMode::Queue)->oldest('id')->get();
        $thread = $messages->isEmpty() ? null : Thread::query()->withoutGlobalScopes()->find($run->thread_id);

        if ($thread === null) {
            return;
        }

        foreach ($messages as $message) {
            try {
                app(SteeringDelivery::class)->deliver($thread, $message);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** A turn written on a thread whose account cannot run it waits for the person, not for a worker. */
    private static function isBlockedOnAccount(Thread $thread): bool
    {
        return in_array($thread->blocked_reason, [ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired, ThreadBlockReason::UsageLimit], true);
    }

    private function reportStep(string $step): void
    {
        if ($this->progress !== null) {
            ($this->progress)($step);
        }
    }

    /** Whoever holds it starts the turn, or changes the sandbox that the turn starts in. */
    public static function advanceLock(TaskRun $run): Lock
    {
        return Cache::lock("thread-turns:advance:{$run->id}", self::ADVANCE_LOCK_SECONDS);
    }

    /**
     * Moves a turn on that has not started. Waking a sandbox can take minutes, so this runs in no transaction: no row
     * stays locked meanwhile, and other workers see the place that the sandbox takes. The lock keeps a second worker
     * off the same turn. False when another worker holds it, so nothing was tried.
     */
    private function advance(Thread $thread, TaskRun $run, ClaudeAccount $account): bool
    {
        $lock = self::advanceLock($run);

        if (! $lock->get()) {
            return false;
        }

        try {
            if (in_array($run->refresh()->getAttribute('turn_state'), self::WAITING_STATES, true)) {
                // The turn can have moved to another account since the caller read it.
                if ($run->claude_account_id !== null && $run->claude_account_id !== $account->id) {
                    $account = ClaudeAccount::query()->findOrFail($run->claude_account_id);
                }

                $this->advanceLocked($thread->refresh(), $run, $account);
                $this->joinWaitingMessages($run);
            }

            return true;
        } catch (SandboxServerUnreachable) {
            // The server went silent after the sandbox was found awake.
            app(LostServers::class)->block($thread->sandboxParent() ?? $thread);
            $this->park($thread->refresh(), $run);

            return true;
        } catch (Throwable $exception) {
            // The next try takes a slot again. Only a turn that waits for its sandbox keeps the one it has.
            if ($run->refresh()->account_slot_held_at !== null && $run->getAttribute('turn_state') !== TurnState::WaitingForSandbox) {
                $this->concurrency->releaseRun($run);
            }

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * Takes the account slot, wakes the sandbox and sends the turn, or records
     * what the turn is waiting for.
     */
    private function advanceLocked(Thread $thread, TaskRun $run, ClaudeAccount $account): void
    {
        if ($run->getAttribute('turn_state') !== TurnState::WaitingForSandbox && ! $this->concurrency->acquire($account, $run)) {
            $this->wait($thread, $run, TurnState::WaitingForAccount, ThreadBlockReason::WaitingForAccount);

            return;
        }

        $this->reportStep(self::STEP_SANDBOX);
        $wake = $this->wake($thread, $run);

        // A failed restore needs a person's Retry, and a silent server has to come back or be left. The block stays for
        // them to see, and the turn waits for that. A research sub-thread works in the sandbox of its parent, which carries the block.
        $parent = $thread->sandboxParent();

        if (in_array(($parent ?? $thread)->blocked_reason, Thread::SANDBOX_BLOCKS, true)) {
            $this->park($thread, $run);

            return;
        }

        if ($wake->waitingForSlot || $wake->restoring || ! $wake->ready) {
            // A sandbox that cannot be cloned until its repository template is rebuilt is a repository wait.
            $reason = in_array($thread->blocked_reason, [ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed], true) ? $thread->blocked_reason : ThreadBlockReason::WaitingForSandbox;
            $this->wait($thread, $run, TurnState::WaitingForSandbox, $reason);

            return;
        }

        $this->reportStep(self::STEP_TURN);

        // A recording turn needs the recorder and the export of the thread's requests in the sandbox, which is awake
        // only from here: a late answer that carries a recording on finds it paused, and a rebuilt one lost both.
        if (app(WalkthroughTurn::class)->isRecordingTurn($run)) {
            app(SandboxManager::class)->pushRecorder($thread);
            app(WalkthroughExport::class)->write($thread);
        }

        $this->dispatchTurn($thread, $run);
    }

    /** The turn waits for its sandbox to be unblocked, without its account slot. */
    private function park(Thread $thread, TaskRun $run): void
    {
        if ($this->moveWaiting($run, TurnState::Pending) && $run->account_slot_held_at !== null) {
            $this->concurrency->releaseRun($run);
        }

        $this->leaveLine($thread)->save();

        // Nothing on a sub-thread itself changed, so its open page would not show the notice.
        if ($thread->isResearchChild()) {
            ThreadPageRevision::bump($thread->id);
        }
    }

    /**
     * Puts a turn whose sandbox is gone back to its start, so its prompt is sent once more, to a new runner. What Claude
     * read meanwhile is gone with the old session, so the messages sent into the turn wait for it again. The caller holds
     * the thread row lock and saves the thread.
     *
     * @param  list<object>  $events
     */
    public function startOver(Thread $thread, array &$events): void
    {
        app(ThreadAgents::class)->failRunning($thread, $events);
        $run = self::runningTurn($thread);

        if ($run === null) {
            return;
        }

        app(ThreadLiveQuestions::class)->abandonForThread($thread);

        // A held step waits for a person, and its answer starts the next turn: nothing may reach Claude before.
        if (StepHold::gateClosedFor($thread->id)) {
            app(TurnFinisher::class)->finish($thread, $run, TurnState::Interrupted, $events);
            $thread->forceFill(['runner_state' => RunnerState::None]);

            return;
        }

        // A session file that already names the uuid would make Claude skip the prompt.
        $oldUuid = (string) $run->prompt_uuid;
        $uuid = (string) Str::uuid();
        $messages = ThreadTurnMessage::query()->where('task_run_id', $run->id)->get();

        foreach ($messages as $message) {
            if ($message->uuid === $oldUuid) {
                $message->forceFill(['uuid' => $uuid, 'state' => TurnMessageState::Sent])->save();
            } elseif ($message->pending_steering_message_id !== null) {
                PendingSteeringMessage::query()->whereKey($message->pending_steering_message_id)
                    ->update(['mode' => SteeringMode::Queue, 'joins_task_run_id' => $run->id, 'delivered_at' => null, 'absorbed_at' => null]);
                $message->delete();
            } elseif ($message->intent === RunnerRecovery::INTENT) {
                $message->forceFill(['state' => TurnMessageState::Cancelled])->save();
            }
        }

        StepHold::query()->where('reply_message_uuid', $oldUuid)->update(['reply_message_uuid' => $uuid]);
        $this->concurrency->releaseRun($run);
        $run->forceFill([
            'turn_state' => TurnState::Pending,
            'prompt_uuid' => $uuid,
            'tracker_state' => null,
            'agent_started_at' => null,
            'started_at' => now(),
            'restart_count' => 0,
            // No runner is left to wait for Claude, and a stop would take the new one for missing.
            'claude_wait' => null,
        ])->save();
    }

    /**
     * A later turn of a research sub-thread reads its parent's work as it is now, so its worktree is made again first. So
     * does its first one when the sandbox with its worktree is gone.
     */
    private function wake(Thread $thread, TaskRun $run): SandboxWake
    {
        if ($thread->isResearchChild()
            && ($thread->sandbox_container === null || TaskRun::query()->where('thread_id', $thread->id)->where('id', '<', $run->id)->exists())
            && ! app(ResearchChildRunner::class)->refreshWorktree($thread)) {
            return SandboxWake::waitingForSlot();
        }

        return $this->sandbox->ensureAwake($thread);
    }

    /**
     * Moves the turn to the state, unless it ended meanwhile: a person can stop it while its sandbox wakes. Takes the
     * same row lock as a stop.
     */
    private function moveWaiting(TaskRun $run, TurnState $state): bool
    {
        return DB::transaction(function () use ($run, $state): bool {
            Thread::query()->withoutGlobalScopes()->whereKey($run->thread_id)->lockForUpdate()->value('id');

            return in_array($run->refresh()->getAttribute('turn_state'), self::WAITING_STATES, true)
                && $run->forceFill(['turn_state' => $state])->save();
        });
    }

    /**
     * Adds text to the prompt of a turn that has not started. False when it runs or has ended. Takes the same row lock
     * as the start, which reads the prompt again under it, so the text is never lost in between.
     */
    public function appendToWaitingPrompt(TaskRun $run, string $text): bool
    {
        return DB::transaction(function () use ($run, $text): bool {
            Thread::query()->withoutGlobalScopes()->whereKey($run->thread_id)->lockForUpdate()->value('id');

            return in_array($run->refresh()->getAttribute('turn_state'), self::WAITING_STATES, true)
                && $run->forceFill(['prompt' => rtrim((string) $run->prompt) . "\n\n" . $text])->save();
        });
    }

    private function wait(Thread $thread, TaskRun $run, TurnState $state, ThreadBlockReason $reason): void
    {
        if (! $this->moveWaiting($run, $state)) {
            $this->leaveLine($thread->refresh())->save();

            return;
        }

        $thread->forceFill(['blocked_reason' => $reason, 'blocked_at' => $thread->blocked_reason === $reason ? $thread->blocked_at : now()])->save();
    }
}
