<?php

namespace App\Services\Threads\Decisions;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Enums\QueuePauseReason;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadDecisionData;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Devices\ShortLockWait;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Collection;

/**
 * A request that cannot be done together with another person's work waits on a decision card until someone in the
 * thread decides. The held request is one waiting message; while the decision is open the queue is paused for it and
 * nothing but an answer or a withdrawal lifts that pause. A thread with one person has no decisions and runs no query on them.
 */
class ThreadDecisions
{
    public const string DECISION_OPEN_SENTENCE = 'A decision is already open. Answer it first.';

    public const string DECISION_ANSWERED_SENTENCE = 'Someone answered this decision already.';

    public const string DECISION_WITHDRAWN_SENTENCE = 'This decision was withdrawn.';

    public const string NO_COUNTERPART_SENTENCE = 'There is no request from someone else to weigh this against.';

    public const string NOT_HOLDABLE_SENTENCE = 'This request cannot be held for a decision.';

    public const string BUILD_BOTH_CODE_SENTENCE = 'Build both is for shared files. For code changes, pick whose request goes first.';

    public const string NOT_A_REQUEST_SENTENCE = 'This turn is not a person\'s request.';

    public const string NOTE_SET_SENTENCE = 'A set of notes cannot be held for a decision.';

    public const string VARIANT_MISSING_SENTENCE = 'That variant is not ready yet.';

    public const string DECISION_WAITS_SENTENCE = 'This request waits for a decision. Answer the decision first.';

    /** The shortest text that counts when one request's first line contains the other. */
    private const int MIN_CONTAINED_LENGTH = 12;

    public function __construct(
        private readonly ThreadEventPublisher $publisher,
        private readonly ThreadQueue $queue,
    ) {}

    /**
     * The decision that holds the thread's queue, or null. Answers from the thread row alone unless the queue is
     * paused for a decision. A choice between two pages never holds the queue.
     */
    public static function openFor(Thread $thread): ?ThreadDecision
    {
        if ($thread->queue_paused_reason !== QueuePauseReason::Decision) {
            return null;
        }

        return ThreadDecision::query()->where('thread_id', $thread->id)->where('kind', '!=', 'choice')->whereIn('state', [DecisionState::Open, DecisionState::Variants])->latest('id')->first();
    }

    /**
     * Whether an open decision holds this waiting request. No query unless the queue is paused for a decision.
     */
    public function holds(PendingSteeringMessage $row, Thread $thread): bool
    {
        if ($thread->queue_paused_reason !== QueuePauseReason::Decision) {
            return false;
        }

        return ThreadDecision::query()->where('thread_id', $thread->id)->where('state', DecisionState::Open)->where('pending_steering_message_id', $row->id)->exists();
    }

    /**
     * A person holds a waiting request on a decision card, with their reason. The raiser joins the thread's people
     * first, so the card carries their colour.
     *
     * @throws ThreadActionRefused
     */
    public function raiseByHand(Thread $thread, User $raiser, int $requestId, string $reason): ThreadDecision
    {
        $decision = ShortLockWait::threadTransaction(function () use ($thread, $raiser, $requestId, $reason): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($locked->queue_paused_reason === QueuePauseReason::Decision) {
                throw new ThreadActionRefused('decision_open', self::DECISION_OPEN_SENTENCE, [], 409);
            }

            $row = PendingSteeringMessage::queuedRequestsFor($locked)->whereKey($requestId)->lockForUpdate()->first();

            if ($row === null || $row->note_set !== null || $row->starts_as !== null || $row->isStackReport()) {
                throw new ThreadActionRefused('not_holdable', self::NOT_HOLDABLE_SENTENCE, [], 409);
            }

            if (! $locked->hasSharedWork()) {
                throw new ThreadActionRefused('no_counterpart', self::NO_COUNTERPART_SENTENCE, [], 409);
            }

            $author = $row->conversationAuthor();
            $secondName = (string) ($author['author_name'] ?? 'Someone');
            $running = ThreadTurns::activeTurn($locked);
            $counterpart = $this->counterpartFor($locked, $row->author_user_id, $secondName, $running);

            if ($counterpart === null) {
                throw new ThreadActionRefused('no_counterpart', self::NO_COUNTERPART_SENTENCE, [], 409);
            }

            app(ThreadParticipants::class)->record($locked, $raiser, now());

            return $this->open($locked, $counterpart['run'], $counterpart['isDone'], $row, $secondName, $reason, $raiser, $running);
        });

        $this->publisher->flush();
        ThreadShowChanged::publish($thread->id);
        $this->notifyOpened($thread, $decision, $raiser);

        return $decision;
    }

    /**
     * Claude holds the request it is working on, because a person who finished earlier work would see it undone. The
     * drained request goes back into the queue as one waiting message, which the decision holds, and the queue pauses
     * until a person answers. The raising turn ends and starts nothing. `$firstRequest` is Claude's words for the earlier
     * request: the completed request of another person that matches it is the one weighed; Yak's record of who asked
     * comes from that run.
     *
     * @throws ThreadActionRefused
     */
    public function raiseFromClaude(Thread $thread, TaskRun $run, string $reason, ?string $firstRequest = null): ThreadDecision
    {
        $decision = ShortLockWait::threadTransaction(function () use ($thread, $run, $reason, $firstRequest): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($locked->queue_paused_reason === QueuePauseReason::Decision) {
                throw new ThreadActionRefused('decision_open', self::DECISION_OPEN_SENTENCE, [], 409);
            }

            $speaker = TurnRequester::of($run);
            $asked = TurnRequester::requestMessage($run);

            if ($speaker->isNobody() || $asked === null) {
                throw new ThreadActionRefused('not_a_request', self::NOT_A_REQUEST_SENTENCE, [], 409);
            }

            if ($asked->note_set !== null) {
                throw new ThreadActionRefused('note_set', self::NOTE_SET_SENTENCE, [], 409);
            }

            $secondName = (string) ($speaker->name ?? 'Someone');
            $counterpart = $this->counterpartFor($locked, $speaker->user?->id, $secondName, null, $firstRequest);

            if ($counterpart === null) {
                throw new ThreadActionRefused('no_counterpart', self::NO_COUNTERPART_SENTENCE, [], 409);
            }

            $held = PendingSteeringMessage::requeueForDecision($locked, $asked, $run);
            $this->queue->moveToFront($locked, $held);

            return $this->open($locked, $counterpart['run'], $counterpart['isDone'], $held, $secondName, DecisionText::reasonLine($reason), null, $run);
        });

        $this->publisher->flush();
        ThreadShowChanged::publish($thread->id);
        $this->notifyOpened($thread, $decision, null);

        return $decision;
    }

    /**
     * A person answers whose request goes first, or asks to build both. The held request carries the decision and moves
     * to the front; the pause lifts, and the request starts now or when the running turn ends. Build both keeps the
     * pause until the variants are settled, and starts the request that writes them regardless. The decider joins the thread's people
     * first. A request that left the thread (`/clear`) settles the decision and starts nothing here.
     *
     * @throws ThreadActionRefused
     */
    public function choose(Thread $thread, ThreadDecision $decision, User $decider, DecisionChoice $choice): ThreadDecision
    {
        $startId = null;

        $settled = ShortLockWait::threadTransaction(function () use ($thread, $decision, $decider, $choice, &$startId): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);
            $current = ThreadDecision::query()->where('thread_id', $locked->id)->whereKey($decision->id)->lockForUpdate()->firstOrFail();

            if ($current->state !== DecisionState::Open) {
                throw new ThreadActionRefused('decision_answered', $current->state === DecisionState::Withdrawn ? self::DECISION_WITHDRAWN_SENTENCE : self::DECISION_ANSWERED_SENTENCE, [], 409);
            }

            if ($choice === DecisionChoice::Both && $current->output_kind === 'code') {
                throw new ThreadActionRefused('build_both_code', self::BUILD_BOTH_CODE_SENTENCE, [], 422);
            }

            app(ThreadParticipants::class)->record($locked, $decider, now());

            $held = $current->pending_steering_message_id === null ? null : PendingSteeringMessage::queuedRequestsFor($locked)->whereKey($current->pending_steering_message_id)->lockForUpdate()->first();
            $buildsVariants = $choice === DecisionChoice::Both && $held !== null;
            $current->forceFill(['choice' => $choice, 'decided_by_user_id' => $decider->id, 'decided_at' => now(), 'state' => $buildsVariants ? DecisionState::Variants : DecisionState::Settled])->save();

            if ($held !== null) {
                $held->forceFill(['decision' => DecisionText::card($current, $buildsVariants ? 'both' : 'request')])->save();
                $this->queue->moveToFront($locked, $held);
                $startId = $held->id;
            }

            if (! $buildsVariants) {
                $this->queue->liftDecisionPauseLocked($locked);
            }

            $this->record($locked, $current);

            return $current;
        });

        $this->publisher->flush();
        ThreadShowChanged::publish($thread->id);

        if ($startId !== null) {
            app(QueuedMessageRunner::class)->startNext($thread->refresh(), ignoresPause: $settled->state === DecisionState::Variants, requestId: $startId);
        }

        $this->notifySettled($thread, $settled, $decider);

        return $settled;
    }

    /**
     * Anyone who can drive the thread takes back a decision nobody answered. The held request carries a card that says
     * so, moves to the front, and starts like an answered one; the pause lifts. The person joins the thread's people
     * first. A request that left the thread withdraws the decision and starts nothing here.
     *
     * @throws ThreadActionRefused
     */
    public function withdraw(Thread $thread, ThreadDecision $decision, User $person): ThreadDecision
    {
        $startId = null;

        $withdrawn = ShortLockWait::threadTransaction(function () use ($thread, $decision, $person, &$startId): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);
            $current = ThreadDecision::query()->where('thread_id', $locked->id)->whereKey($decision->id)->lockForUpdate()->firstOrFail();

            if ($current->state !== DecisionState::Open) {
                throw new ThreadActionRefused('decision_answered', $current->state === DecisionState::Withdrawn ? self::DECISION_WITHDRAWN_SENTENCE : self::DECISION_ANSWERED_SENTENCE, [], 409);
            }

            app(ThreadParticipants::class)->record($locked, $person, now());

            $held = $current->pending_steering_message_id === null ? null : PendingSteeringMessage::queuedRequestsFor($locked)->whereKey($current->pending_steering_message_id)->lockForUpdate()->first();
            $current->forceFill(['withdrawn_by_user_id' => $person->id, 'withdrawn_at' => now(), 'state' => DecisionState::Withdrawn])->save();

            if ($held !== null) {
                $held->forceFill(['decision' => DecisionText::card($current, 'withdrawn')])->save();
                $this->queue->moveToFront($locked, $held);
                $startId = $held->id;
            }

            $this->queue->liftDecisionPauseLocked($locked);
            $this->record($locked, $current);

            return $current;
        });

        $this->publisher->flush();
        ThreadShowChanged::publish($thread->id);

        if ($startId !== null) {
            app(QueuedMessageRunner::class)->startNext($thread->refresh(), requestId: $startId);
        }

        $this->pushToRequesters($thread, $withdrawn, $person, DecisionText::firstName($person->name) . ' withdrew the decision');

        return $withdrawn;
    }

    /**
     * A person says which variant they prefer, or takes it back with null. The preference is a name on the variant,
     * never a count. The person joins the thread's people first. Only while the variants wait for a pick.
     *
     * @param  'a'|'b'|string|null  $variant
     *
     * @throws ThreadActionRefused
     */
    public function prefer(Thread $thread, ThreadDecision $decision, User $person, ?string $variant): ThreadDecision
    {
        $updated = ShortLockWait::threadTransaction(function () use ($thread, $decision, $person, $variant): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);
            $current = $this->variantsDecisionLocked($locked, $decision);

            app(ThreadParticipants::class)->record($locked, $person, now());
            $preferences = $current->preferences ?? [];

            if ($variant === null) {
                unset($preferences[(string) $person->id]);
            } else {
                $preferences[(string) $person->id] = $variant === 'b' ? 'b' : 'a';
            }

            $current->forceFill(['preferences' => $preferences === [] ? null : $preferences])->save();
            $this->record($locked, $current);

            return $current;
        });

        $this->publisher->flush();

        return $updated;
    }

    /**
     * A person settles the variants: one of them, or a mix of the two. Yak writes the request that carries it out,
     * under the person's name, and starts it now or when the running turn ends. A variant that was never written
     * cannot be picked; a mix needs no file. The person joins the thread's people first.
     *
     * @throws ThreadActionRefused
     */
    public function pick(Thread $thread, ThreadDecision $decision, User $picker, DecisionPick $pick, ?string $mixText): ThreadDecision
    {
        $startId = null;

        $settled = ShortLockWait::threadTransaction(function () use ($thread, $decision, $picker, $pick, $mixText, &$startId): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);
            $current = $this->variantsDecisionLocked($locked, $decision);
            $fileName = (string) Artifact::query()->whereKey($current->artifact_id)->value('filename');
            $options = $current->kind === 'choice' ? $current->choice_options : null;

            if ($pick !== DecisionPick::Mix && ! $this->variantExists($locked, $options === null ? DecisionText::variantName($fileName, $pick->value) : $options[$pick->value]['path'])) {
                throw new ThreadActionRefused('variant_missing', self::VARIANT_MISSING_SENTENCE, [], 409);
            }

            app(ThreadParticipants::class)->record($locked, $picker, now());
            $current->forceFill(['pick' => $pick, 'mix_text' => $pick === DecisionPick::Mix ? $mixText : null, 'picked_by_user_id' => $picker->id, 'picked_at' => now(), 'state' => DecisionState::Settled])->save();

            $request = PendingSteeringMessage::queueForDecisionPick(
                $locked,
                match (true) {
                    $pick === DecisionPick::Mix => (string) $mixText,
                    $options !== null => 'Use ' . $options[$pick->value]['title'] . '.',
                    default => 'Use variant ' . strtoupper($pick->value) . " for {$fileName}",
                },
                $picker,
                DecisionText::card($current, $pick === DecisionPick::Mix ? 'mix' : 'pick', $pick),
            );
            $this->queue->moveToFront($locked, $request);
            $startId = $request->id;

            if ($options === null) {
                $this->queue->liftDecisionPauseLocked($locked);
            }

            $this->record($locked, $current);

            return $current;
        });

        $this->publisher->flush();
        ThreadShowChanged::publish($thread->id);

        if ($startId !== null) {
            app(QueuedMessageRunner::class)->startNext($thread->refresh(), requestId: $startId);
        }

        $this->notifySettled($thread, $settled, $picker);

        return $settled;
    }

    /**
     * The decision, locked, while its variants wait for a pick.
     *
     * @throws ThreadActionRefused
     */
    private function variantsDecisionLocked(Thread $locked, ThreadDecision $decision): ThreadDecision
    {
        $current = ThreadDecision::query()->where('thread_id', $locked->id)->whereKey($decision->id)->lockForUpdate()->firstOrFail();

        if ($current->state !== DecisionState::Variants) {
            throw new ThreadActionRefused('decision_answered', self::DECISION_ANSWERED_SENTENCE, [], 409);
        }

        return $current;
    }

    private function variantExists(Thread $thread, string $fileName): bool
    {
        return Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->select('id'))->where('filename', $fileName)->exists();
    }

    /**
     * Tells the first and the second requester who answered and what, never the person who answered.
     */
    public function notifySettled(Thread $thread, ThreadDecision $decision, User $actor): void
    {
        $who = DecisionText::firstName($actor->name);
        $what = match (true) {
            $decision->pick === DecisionPick::Mix => 'asked for a mix of the two variants',
            $decision->pick !== null => 'picked ' . ($decision->titleOf($decision->pick) ?? 'variant ' . strtoupper($decision->pick->value)),
            $decision->choice === DecisionChoice::First => 'chose ' . DecisionText::firstName($decision->first_name) . "'s first",
            $decision->choice === DecisionChoice::Second => 'chose ' . DecisionText::firstName($decision->second_name) . "'s first",
            default => null,
        };

        if ($what !== null) {
            $this->pushToRequesters($thread, $decision, $actor, "{$who} {$what}");
        }
    }

    /**
     * Writes the decision, pauses the queue and records the event. The caller holds the thread row lock.
     */
    private function open(Thread $locked, TaskRun $firstRun, bool $isDone, PendingSteeringMessage $held, string $secondName, string $reason, ?User $raiser, ?TaskRun $running): ThreadDecision
    {
        $first = TurnRequester::of($firstRun);
        $file = $this->sharedFileOf($firstRun);
        $firstText = $this->requestTextOf($firstRun);

        $decision = ThreadDecision::query()->create([
            'thread_id' => $locked->id,
            'raised_by_user_id' => $raiser?->id,
            'raised_by_name' => $raiser?->name,
            'task_run_id' => $running?->id,
            'first_task_run_id' => $firstRun->id,
            'first_user_id' => $first->user?->id,
            'first_name' => (string) ($first->name ?? 'Someone'),
            'first_text' => $firstText,
            'first_is_done' => $isDone,
            'second_user_id' => $held->author_user_id,
            'second_name' => $secondName,
            'second_source' => $held->source,
            'second_text' => (string) $held->text,
            'pending_steering_message_id' => $held->id,
            'reason' => $reason,
            'output_kind' => $file === null ? 'code' : 'shared_file',
            'artifact_id' => $file['artifact']->id ?? null,
            'artifact_version' => $file['version'] ?? null,
            'state' => DecisionState::Open,
        ]);

        $this->queue->pauseForDecisionLocked($locked, $raiser);
        $this->record($locked, $decision);

        return $decision;
    }

    /**
     * Stores the decision's whole record as a `decision` event and remembers its sequence. The caller holds the
     * thread row lock and flushes after the commit.
     */
    public function record(Thread $locked, ThreadDecision $decision): void
    {
        $event = $this->publisher->record($locked->id, 'decision', ThreadDecisionData::for($locked, $decision));
        $decision->forceFill(['event_sequence' => $event['sequence']])->save();
    }

    /**
     * Sends what `record()` stored to the open pages. Another service that records a decision calls this after its
     * commit: each service has a publisher of its own, and only this one holds the event.
     */
    public function publish(): void
    {
        $this->publisher->flush();
    }

    /**
     * The work to weigh a request against: the running turn when it works for another person (not done yet), else the
     * newest completed turn of another person (done). With `$matching` (Claude's words for the earlier request), the
     * completed turn of another person whose request matches it wins over the newest. Null when nobody else has a
     * request in this thread.
     *
     * @return array{run: TaskRun, isDone: bool}|null
     */
    public function counterpartFor(Thread $locked, ?int $secondUserId, ?string $secondName, ?TaskRun $running, ?string $matching = null): ?array
    {
        if ($running !== null && $this->isRequestOfAnother($running, $secondUserId, $secondName)) {
            return ['run' => $running, 'isDone' => false];
        }

        $completed = TaskRun::query()->where('thread_id', $locked->id)->where('turn_state', TurnState::Completed)->latest('id')->limit(20)->get();

        $others = $completed->filter(fn (TaskRun $run): bool => $this->isRequestOfAnother($run, $secondUserId, $secondName));
        $run = $this->bestMatch($others, self::comparable((string) $matching)) ?? $others->first();

        return $run === null ? null : ['run' => $run, 'isDone' => true];
    }

    /**
     * The run, newest first in `$runs`, whose request's first line best matches `$wanted`: an equal line wins;
     * otherwise the longest line where one contains the other, counted only when the contained text has at least
     * MIN_CONTAINED_LENGTH characters, so a one-word answer such as "a" or "ok" never matches; ties go to the newest.
     *
     * @param  Collection<int, TaskRun>  $runs
     */
    private function bestMatch(Collection $runs, string $wanted): ?TaskRun
    {
        if ($wanted === '') {
            return null;
        }

        $best = null;
        $bestLength = 0;

        foreach ($runs as $run) {
            $asked = self::comparable(strtok($this->requestTextOf($run), "\n") ?: '');

            if ($asked === $wanted) {
                return $run;
            }

            $contained = match (true) {
                str_contains($asked, $wanted) => $wanted,
                str_contains($wanted, $asked) => $asked,
                default => '',
            };
            $length = mb_strlen($contained);

            if ($length >= self::MIN_CONTAINED_LENGTH && $length > $bestLength) {
                $best = $run;
                $bestLength = $length;
            }
        }

        return $best;
    }

    /**
     * The text a run's requester asked: its request message, else, for the task's first run only, the task's
     * description. A later run without a stored text gives an empty string, never another person's request.
     */
    private function requestTextOf(TaskRun $run): string
    {
        $message = TurnRequester::requestMessage($run);

        if (filled($message?->text)) {
            return (string) $message->text;
        }

        if (TaskRun::query()->where('yak_task_id', $run->yak_task_id)->where('id', '<', $run->id)->exists()) {
            return '';
        }

        return (string) YakTask::query()->whereKey($run->yak_task_id)->value('description');
    }

    /**
     * Lower case with every run of whitespace as one space, for comparing Claude's words with a stored request.
     */
    private static function comparable(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * A turn that reads Yak's own text between threads is nobody's request, also when it runs in a person's name.
     */
    private function isRequestOfAnother(TaskRun $run, ?int $secondUserId, ?string $secondName): bool
    {
        return $this->isAnotherPerson(TurnRequester::of($run), $secondUserId, $secondName)
            && TurnRequester::stackLineOf(ThreadTurnMessage::query()->where('task_run_id', $run->id)->orderBy('id')->get()) === null;
    }

    private function isAnotherPerson(TurnSpeaker $speaker, ?int $secondUserId, ?string $secondName): bool
    {
        if ($speaker->isNobody()) {
            return false;
        }

        if ($speaker->user !== null && $secondUserId !== null) {
            return $speaker->user->id !== $secondUserId;
        }

        return $speaker->name !== null && $speaker->name !== $secondName;
    }

    /**
     * The shared HTML file whose latest version the run wrote, only when the run wrote exactly one such file.
     *
     * @return array{artifact: Artifact, version: int}|null
     */
    public function sharedFileOf(TaskRun $run): ?array
    {
        $files = Artifact::query()->shared()
            ->where('filename', 'like', '%.html')
            ->whereIn('yak_task_id', fn ($tasks) => $tasks->select('id')->from('tasks')->where('thread_id', $run->thread_id))
            ->where(fn ($query) => $query->where('task_run_id', $run->id)->orWhereIn('id', ArtifactVersion::query()->where('task_run_id', $run->id)->select('artifact_id')))
            ->get();

        $artifact = $files->first();

        if ($files->count() !== 1 || $artifact === null) {
            return null;
        }

        $version = (int) ArtifactVersion::query()->where('artifact_id', $artifact->id)->where('task_run_id', $run->id)->max('version');

        return ['artifact' => $artifact, 'version' => max(1, $version)];
    }

    /**
     * Tells the first and the second requester who have an account that a decision is open, never the person who
     * raised it. A failure is reported and never fails the raise.
     */
    public function notifyOpened(Thread $thread, ThreadDecision $decision, ?User $actor): void
    {
        $raiser = $actor === null ? 'Yak' : DecisionText::firstName($actor->name);

        $this->pushToRequesters($thread, $decision, $actor, "{$raiser} raised a decision: " . DecisionText::clashTitle($decision->second_name, $decision->first_name));
    }

    /**
     * @param  string  $body  the push text
     */
    public function pushToRequesters(Thread $thread, ThreadDecision $decision, ?User $actor, string $body): void
    {
        rescue(function () use ($thread, $decision, $actor, $body): void {
            $ids = array_values(array_unique(array_filter([$decision->first_user_id, $decision->second_user_id], fn (?int $id): bool => $id !== null && $id !== $actor?->id)));

            if ($ids === []) {
                return;
            }

            app(ThreadPush::class)->send(PushEvent::Decision, $thread, User::query()->whereKey($ids)->get(), $body, "decision-{$decision->id}", "decision-{$decision->id}");
        });
    }
}
