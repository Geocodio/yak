<?php

namespace App\Services\Threads;

use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Jobs\SendNotificationJob;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\ClarificationMessage;
use App\Services\CoOwner\OutsideText;
use App\Services\CoOwner\PushHold;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use App\Services\ThreadBuilder;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\Support\QuestionAttachments;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Claude's AskUserQuestion tool. The runner holds the tool call open while the turn keeps running;
 * Yak stores the questions as a clarification round marked `live`, shows them through the usual
 * question prop, and answers the runner when the person replies.
 *
 * A question never expires: only the person closes it, by answering, asking Claude to decide, or
 * cancelling. When the wait runs long, or the turn or runner ends first, Claude steps aside: the
 * runner is told to stop and the question stays open. A completed turn of an unfinished task is
 * parked by its finisher, so the answer resumes the task; any other round is `detached`, and its
 * answer goes out as a thread message that starts a turn of its own.
 */
class ThreadLiveQuestions
{
    public const MAX_QUESTIONS = 4;

    public const DECIDE_MESSAGE = 'The person asked you to decide.';

    public const TIMEOUT_MESSAGE = 'The person has not answered yet. Stop here and wait for their reply.';

    public const string TEXT_DRAWING_MESSAGE = 'The person did not see this question, because it holds a drawing made of text characters, which is unreadable on the card. Save a real wireframe or illustration as a shared file (PNG, or a self-contained HTML page with inline SVG), reference it as ![Short caption](file-name.html) in the option\'s preview or at the end of the question, and ask again. If a picture adds nothing, ask again without one.';

    public const NO_ANSWER = 'No answer given. Use your own judgment.';

    public const CANCEL_MESSAGE = 'The person cancelled these questions without answering. Do not ask them again. Stop here and wait for their next message.';

    /** What Claude reads when Claude in another thread cancels the questions. */
    public const string AGENT_CANCEL_MESSAGE = 'The agent cancelled these questions. No person answered them. Do not ask them again. Stop here and wait for the next message.';

    private const string AGENT_DECIDE_MESSAGE = 'The agent asked you to decide. No person answered.';

    public function __construct(
        private readonly ThreadCommands $commands,
        private readonly ThreadQuestionEvents $events,
    ) {}

    /**
     * Records a question line from the runner. A call Yak cannot show is declined so Claude is never left waiting.
     *
     * @param  array<string, mixed>  $line
     */
    public function open(Thread $thread, ?TaskRun $run, array $line): void
    {
        $runnerId = is_string($line['id'] ?? null) ? $line['id'] : '';

        if ($runnerId === '') {
            return;
        }

        $task = $run?->task;
        $questions = self::parse($line['questions'] ?? null);

        $refusal = match (true) {
            $task === null => 'No turn is waiting for an answer, so the question was not asked.',
            $questions === null => 'Ask 1 to ' . self::MAX_QUESTIONS . ' questions, each with 2 to ' . ClarificationQuestion::MAX_OPTIONS . ' options.',
            $task->liveClarificationRound() !== null => 'Another question is still open. Wait for its answer first.',
            // Another question would hold the turn open for one more wait and hide the one the person can still answer.
            self::hasParkMark($task) && ! CarbonImmutable::parse((string) self::latestRound($task)['asked_at'])->lt($run->started_at) => self::TIMEOUT_MESSAGE,
            array_any($questions, fn (ClarificationQuestion $question): bool => $question->hasTextDrawing()) => self::TEXT_DRAWING_MESSAGE,
            default => null,
        };

        if ($refusal !== null || $task === null || $questions === null) {
            $this->commands->declineQuestion($thread, $runnerId, $refusal ?? 'The question could not be asked.');

            return;
        }

        $task->recordClarificationRound($questions, '', [
            'live' => true,
            'runner_question_id' => $runnerId,
            'tool_use_id' => is_string($line['toolUseId'] ?? null) ? $line['toolUseId'] : null,
            'recording_intent' => app(WalkthroughTurn::class)->recordingIntent($run),
        ]);
        // Claude is blocked on the person, so the task reads as awaiting an answer: needs-you lists, counts and the status line follow.
        if ($task->status === TaskStatus::Running) {
            $task->update(['status' => TaskStatus::AwaitingClarification, 'clarification_expires_at' => null, 'clarification_reminder_at' => null]);
        } else {
            // A later turn of a finished task keeps its status, so no status change refreshes the pages.
            ThreadShowChanged::publish($thread->id);
        }
        $this->events->opened($task);
        $this->notify($thread, $task, count($questions));
        $this->collectAttachments($thread, $task, $questions, $run);
    }

    /**
     * The runner closed a question on its own (the turn was interrupted or the runner ended).
     *
     * @param  array<string, mixed>  $line
     */
    public function runnerClosed(YakTask $task, array $line): void
    {
        $round = $task->liveClarificationRound();

        if ($round !== null && ($round['runner_question_id'] ?? null) === ($line['id'] ?? null) && in_array($line['reason'] ?? null, ['aborted', 'ended'], true)) {
            self::stepAside($task);
        }
    }

    /**
     * Whether a person's answer to the question may reach Claude now. While a step is held, or its answer is on its way,
     * an answer could read as consent to it, so only a person who may answer the step gives one; anyone else's waits
     * until the gate opens, and so does one that Claude gives for a person. Cancelling is no consent and is never held back.
     */
    public static function mayReachClaude(YakTask $task, ?User $person, string $via = 'thread'): bool
    {
        $thread = $task->thread;

        if (! $thread instanceof Thread || ! StepHold::gateClosedFor($thread->id)) {
            return true;
        }

        return $person !== null && $via !== PendingSteeringMessage::AGENT_SOURCE && HoldAnswerers::canAnswer($thread, $person);
    }

    /**
     * Sends the person's answers to the waiting runner. The caller holds the task row lock.
     *
     * @param  array<string, array{choices: list<string>, other: string|null}>  $answers
     */
    public function answer(YakTask $task, array $answers, ?string $note, string $answeredBy, ?User $answeredByUser = null, string $via = 'thread'): bool
    {
        if (! self::mayReachClaude($task, $answeredByUser, $via)) {
            return false;
        }

        $this->leaveToNextTurn($task, $answeredByUser, $via);
        $round = $task->liveClarificationRound();
        $isGap = $round === null && self::isParkPending($task);

        if ((! $isGap && $round === null) || ! ($thread = $task->thread) instanceof Thread) {
            return false;
        }

        $round ??= $task->clarificationRounds()[$task->clarificationRoundCount() - 1];
        $task->recordClarificationAnswers($answers, $note, $answeredBy, $answeredByUser?->id, $via);

        if ($isGap && self::isDetached($task)) {
            $this->sendAsThreadMessage($task, $thread);
            $this->closeQuestion($task);

            return true;
        }

        // After a timeout nobody waits on the answer: it stays unconsumed and the turn's end resumes with it.
        if (! $isGap) {
            $task->markClarificationAnswersConsumed();
            $texts = self::answerTexts($round, $answers);

            // The tool's own answer has no room for who gave it, and Claude reads it as the person's. Claude's answer goes in words, under its notice.
            if ($via === PendingSteeringMessage::AGENT_SOURCE) {
                $lines = array_map(fn (string $question, string $answer): string => "Q: {$question}\nA: {$answer}", array_keys($texts), $texts);
                $this->commands->declineQuestion($thread, (string) $round['runner_question_id'], SpeakerLine::fromAgent(SpeakerLine::agentSendsFor($thread, $answeredBy), implode("\n\n", ['The agent answered your questions:', ...$lines, ...(trim((string) $note) === '' ? [] : ["Note: {$note}"])])));
            } else {
                $this->commands->answerQuestion($thread, (string) $round['runner_question_id'], array_map(SpeakerLine::neutralise(...), $texts));
            }
        }

        $this->recordAnswerMessage($task, self::shownAnswers($task), $answeredBy, $answeredByUser, ThreadBuilder::answeredQuestions(self::latestRound($task)), $via);
        $this->closeQuestion($task);

        return true;
    }

    /**
     * Tells the waiting runner the person wants Claude to choose. The caller holds the task row lock.
     */
    public function decide(YakTask $task, string $answeredBy, ?User $answeredByUser = null, string $via = 'thread'): bool
    {
        if (! self::mayReachClaude($task, $answeredByUser, $via)) {
            return false;
        }

        $this->leaveToNextTurn($task, $answeredByUser, $via);

        return $this->decline($task, [], 'Let Yak decide', $answeredBy, $via === PendingSteeringMessage::AGENT_SOURCE ? self::AGENT_DECIDE_MESSAGE : self::DECIDE_MESSAGE, 'Asked Yak to decide', $answeredByUser, $via);
    }

    /**
     * Closes the question without an answer: a waiting Claude is told to stop, and Claude hears of it either way.
     * The caller holds the task row lock.
     */
    public function cancel(YakTask $task, string $cancelledBy, ?User $cancelledByUser = null, string $via = 'thread'): bool
    {
        if (! self::isOpen($task)) {
            return false;
        }

        $task->updateCurrentClarificationRound(['cancelled' => true]);

        $message = self::cancelMessage($via);

        return $this->decline($task, [], $message, $cancelledBy, $message, 'Cancelled the questions', $cancelledByUser, $via);
    }

    public static function cancelMessage(?string $via): string
    {
        return $via === PendingSteeringMessage::AGENT_SOURCE ? self::AGENT_CANCEL_MESSAGE : self::CANCEL_MESSAGE;
    }

    /**
     * A message typed in the composer answers the open question: a reply that matches the only question's
     * option or text is its answer, any other reply goes to Claude in words. The caller holds the task row lock.
     */
    public function reply(YakTask $task, string $text, string $answeredBy, ?User $answeredByUser = null, string $via = 'thread'): bool
    {
        if (trim($text) === '' || ! self::isOpen($task) || ! self::mayReachClaude($task, $answeredByUser, $via)) {
            return false;
        }

        $questions = $task->pendingClarificationQuestions();

        if (count($questions) === 1) {
            return $this->answer($task, [$questions[0]->id => ClarificationAnswerSubmitter::matchReply($questions[0], $text)], null, $answeredBy, $answeredByUser, $via);
        }

        $this->leaveToNextTurn($task, $answeredByUser, $via);

        return $this->decline($task, [], $text, $answeredBy, ($via === PendingSteeringMessage::AGENT_SOURCE ? 'The agent' : 'The person') . ' replied instead of picking options: ' . SpeakerLine::neutralise($text), null, $answeredByUser, $via);
    }

    /**
     * Ends the wait of a question nobody answered for a while: the runner is told to stop, and the question
     * stays open. The end of the turn decides whether the answer resumes the task or starts a turn.
     */
    public function expireDue(Thread $thread, TaskRun $run, CarbonImmutable $now): void
    {
        $task = $run->task;
        $round = $task?->liveClarificationRound();

        if ($task === null || $round === null) {
            return;
        }

        $askedAt = CarbonImmutable::parse((string) $round['asked_at']);

        if ($askedAt->diffInMinutes($now, true) < (int) config('yak.threads.question_wait_minutes')) {
            return;
        }

        $this->endWait($thread, $task, $round, $now);
    }

    /**
     * The answer of somebody who may only read the repository, or one that Claude passes on, directs a Claude whose tokens
     * still push for the people who asked before. So Claude stops waiting, and the answer goes to the next turn, which
     * takes those tokens back first.
     */
    private function leaveToNextTurn(YakTask $task, ?User $answeredByUser, string $via): void
    {
        $round = $task->liveClarificationRound();
        $thread = $task->thread;

        if ($round === null || ! $thread instanceof Thread) {
            return;
        }

        $hold = app(PushHold::class);

        if ($hold->startsWith($thread, $answeredByUser) || (in_array($via, OutsideText::NOT_WRITTEN_HERE, true) && $hold->startsWithForeignText($thread))) {
            $this->endWait($thread, $task, $round, CarbonImmutable::now());
        }
    }

    /**
     * @param  array<string, mixed>  $round
     */
    private function endWait(Thread $thread, YakTask $task, array $round, CarbonImmutable $now): void
    {
        $this->commands->declineQuestion($thread, (string) $round['runner_question_id'], self::TIMEOUT_MESSAGE);
        $task->updateCurrentClarificationRound(['live' => false, 'park_pending' => true, 'declined_at' => $now->toIso8601String()]);
    }

    /**
     * Whether the round was left unanswered by a timeout and is waiting for its turn to end.
     */
    public static function isParkPending(YakTask $task): bool
    {
        $round = $task->clarificationRounds()[$task->clarificationRoundCount() - 1] ?? null;

        return $round !== null && ($round['park_pending'] ?? false) === true && $round['answers'] === null;
    }

    /**
     * Whether a question the person can still answer is open: Claude waits on it, or its wait timed out and the turn is ending.
     */
    public static function isOpen(YakTask $task): bool
    {
        return $task->liveClarificationRound() !== null || self::isParkPending($task);
    }

    /**
     * Whether the current round carries the timeout mark, answered or not.
     */
    public static function hasParkMark(YakTask $task): bool
    {
        $round = $task->clarificationRounds()[$task->clarificationRoundCount() - 1] ?? null;

        return $round !== null && ($round['park_pending'] ?? false) === true;
    }

    public static function clearParkPending(YakTask $task): void
    {
        $task->updateCurrentClarificationRound(['park_pending' => false]);
    }

    /**
     * Keeps the question of a turn that is over open. A completed turn of an unfinished task has a finisher
     * that parks it; any other round is detached, and an answer already given waits for the next prompt.
     */
    public function settleAtTurnEnd(TaskRun $run, TurnState $to): void
    {
        $task = $run->task;

        if ($task === null) {
            return;
        }

        if ($task->liveClarificationRound() !== null) {
            self::stepAside($task, detachWhenIdle: false);
        }

        if (! self::hasParkMark($task) || ($to === TurnState::Completed && ! self::isFinished($task))) {
            return;
        }

        if ($task->clarificationAnswersAwaitingResume() !== null) {
            $this->queueAnswers($task);

            return;
        }

        if (self::isParkPending($task)) {
            $task->updateCurrentClarificationRound(['detached' => true]);
        }
    }

    /**
     * Claude stops waiting on its question, which stays open. A round with no turn left to end is detached at once,
     * unless the caller is ending that turn and decides itself.
     */
    private static function stepAside(YakTask $task, bool $detachWhenIdle = true): void
    {
        $thread = $task->thread;
        $isIdle = $detachWhenIdle && ($thread === null || ThreadTurns::activeTurn($thread) === null);

        $task->updateCurrentClarificationRound(['live' => false, 'park_pending' => true, 'declined_at' => now()->toIso8601String(), ...($isIdle ? ['detached' => true] : [])]);
    }

    /**
     * Whether an answer to the open round has no finisher to resume with it, so it must start a turn itself.
     */
    private static function isDetached(YakTask $task): bool
    {
        return self::isFinished($task) || (self::latestRound($task)['detached'] ?? false) === true;
    }

    /**
     * A finished task has no turn finisher to resume it, so an answer given after the timeout would wait forever.
     */
    private static function isFinished(YakTask $task): bool
    {
        return in_array($task->status, [TaskStatus::Success, TaskStatus::Failed, TaskStatus::Expired, TaskStatus::Cancelled], true);
    }

    /**
     * Stores the unconsumed answers as a queued thread message, which the next turn hands to Claude. A reply in
     * words, a hand-off to Claude or a cancel picks no options, so its note is the message.
     */
    private function queueAnswers(YakTask $task): PendingSteeringMessage
    {
        $answered = (array) $task->clarificationAnswersAwaitingResume();
        $hasCard = (array) $answered['answers'] !== [] || ($answered['cancelled'] ?? false) === true;
        $row = PendingSteeringMessage::queueFor($task, (array) $answered['answers'] !== [] ? self::shownAnswers($task) : (string) $answered['note'], $answered['answered_via'] ?? 'thread', authorName: (string) $answered['answered_by'], authorUserId: ($answered['answered_by_user_id'] ?? null) === null ? null : (int) $answered['answered_by_user_id'], answeredQuestions: $hasCard ? ThreadBuilder::answeredQuestions($answered) : null);
        // A late answer to a recording's question carries the recording on, so that turn counts as a recording.
        // The answer carries the recording on, never its pull request step: the recording that asked has already
        // opened it or left it, and the person answering may not be allowed to publish. A cancel carries nothing.
        $carriesRecording = ($answered['cancelled'] ?? false) !== true && in_array($answered['recording_intent'] ?? null, WalkthroughTurn::INTENTS, true);
        // The answer belongs to this conversation, also one from Slack or Linear, so it runs as a turn and never as its own task.
        $row->update(['intent' => $carriesRecording ? 'record_walkthrough' : null, 'starts_as' => null]);
        $task->markClarificationAnswersConsumed();
        self::clearParkPending($task);

        return $row;
    }

    /**
     * Queues the answers of a detached round and, when the thread is idle, starts the turn that carries them.
     * While a turn still runs, its finisher starts the queued turn.
     */
    private function sendAsThreadMessage(YakTask $task, Thread $thread): void
    {
        $row = $this->queueAnswers($task);

        if (ThreadTurns::activeTurn($thread) !== null) {
            return;
        }

        DB::afterCommit(fn () => app(QueuedMessageRunner::class)->startNext($thread, ignoresPause: true, requestId: $row->id));
    }

    /**
     * The runner is gone; its question stays open for the person.
     */
    public function abandonForThread(Thread $thread): void
    {
        // The question sits on the task of the turn that asked it, which a newer task of the thread may follow.
        $task = ThreadTurns::activeTurn($thread)->task ?? $thread->headTask();

        if ($task !== null && $task->liveClarificationRound() !== null) {
            self::stepAside($task);
        }
    }

    /**
     * How many live questions this turn has asked.
     */
    public static function roundsInTurn(TaskRun $run): int
    {
        return collect($run->task?->clarificationRounds() ?? [])
            ->filter(fn (array $round): bool => array_key_exists('runner_question_id', $round) && ! CarbonImmutable::parse((string) $round['asked_at'])->lt($run->started_at))
            ->count();
    }

    /**
     * Seconds of the run's turn spent waiting on live questions, so the time limit does not count them.
     */
    public static function waitedSeconds(TaskRun $run, CarbonInterface $now): int
    {
        $task = $run->task;

        if ($task === null) {
            return 0;
        }

        $seconds = 0;

        foreach ($task->clarificationRounds() as $round) {
            if (! array_key_exists('runner_question_id', $round)) {
                continue;
            }

            $askedAt = CarbonImmutable::parse((string) $round['asked_at']);

            if ($askedAt->lt($run->started_at)) {
                continue;
            }

            $endedAt = $round['answered_at'] ?? $round['declined_at'] ?? null;
            $seconds += (int) $askedAt->diffInSeconds($endedAt === null ? $now : CarbonImmutable::parse((string) $endedAt), true);
        }

        return $seconds;
    }

    /**
     * @param  array<string, array{choices: list<string>, other: string|null}>  $answers
     */
    private function decline(YakTask $task, array $answers, string $note, string $answeredBy, string $message, ?string $shown = null, ?User $answeredByUser = null, string $via = 'thread'): bool
    {
        $round = $task->liveClarificationRound();
        $isGap = $round === null && self::isParkPending($task);

        if ((! $isGap && $round === null) || ! ($thread = $task->thread) instanceof Thread) {
            return false;
        }

        $task->recordClarificationAnswers($answers, $note, $answeredBy, $answeredByUser?->id, $via);

        if ($isGap && self::isDetached($task)) {
            $this->sendAsThreadMessage($task, $thread);
            $this->closeQuestion($task);

            return true;
        }

        if (! $isGap) {
            $task->markClarificationAnswersConsumed();
            $this->commands->declineQuestion($thread, (string) $round['runner_question_id'], $via === PendingSteeringMessage::AGENT_SOURCE ? SpeakerLine::fromAgent(SpeakerLine::agentSendsFor($thread, $answeredBy), $message) : $message);
        }

        // Handing the choice to Claude or cancelling keeps the question card; a reply in words stays a plain message.
        $this->recordAnswerMessage($task, $shown ?? $note, $answeredBy, $answeredByUser, $shown === null ? null : ThreadBuilder::answeredQuestions(self::latestRound($task), leftToClaude: in_array($message, [self::DECIDE_MESSAGE, self::AGENT_DECIDE_MESSAGE], true)), $via);
        $this->closeQuestion($task);

        return true;
    }

    /**
     * The person's answers as a message in the conversation: each question with the chosen answer.
     */
    private static function shownAnswers(YakTask $task): string
    {
        $round = self::latestRound($task);

        return collect(ThreadBuilder::answerItems($round))->map(function (array $item): string {
            $answer = collect([$item['answer'], $item['other']])->filter(fn (?string $part): bool => $part !== null && trim($part) !== '')->implode('; ');

            return "**{$item['header']}**: {$item['question']}\n" . ($answer !== '' ? $answer : '_Skipped_');
        })->implode("\n\n");
    }

    /**
     * The task's newest round of questions, which holds the answers just recorded.
     *
     * @return array<string, mixed>
     */
    private static function latestRound(YakTask $task): array
    {
        return $task->clarificationRounds()[$task->clarificationRoundCount() - 1];
    }

    /**
     * Records the answer as a message the person sent while the turn runs, taken in at once, so the conversation
     * shows it where it was given.
     *
     * @param  array<string, mixed>|null  $answeredQuestions
     */
    private function recordAnswerMessage(YakTask $task, string $text, string $answeredBy, ?User $answeredByUser, ?array $answeredQuestions = null, string $via = 'thread'): void
    {
        $run = $task->thread === null ? null : ThreadTurns::runningTurn($task->thread);

        if ($run === null || trim($text) === '') {
            return;
        }

        $message = ThreadTurnMessage::query()->create([
            'task_run_id' => $run->id,
            'uuid' => (string) Str::uuid(),
            'kind' => TurnMessageKind::Steer,
            'state' => TurnMessageState::Started,
            'text' => $text,
            'author_name' => $answeredBy,
            'author_user_id' => $answeredByUser?->id,
            // The Yak web UI, the apps and the person's own local session are the person; any other channel keeps its own name.
            'source' => $answeredByUser === null ? null : (in_array($via, ['dashboard', 'app', 'mcp'], true) ? 'thread' : $via),
            'answered_questions' => $answeredQuestions,
        ]);
        $threadId = (int) $run->thread_id;

        DB::afterCommit(function () use ($threadId, $message): void {
            try {
                app(ThreadEventPublisher::class)->append($threadId, 'message.state', ['uuid' => $message->uuid, 'state' => $message->state->value]);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * The turn carries on: the task is running again. Leaving the awaiting status emits the question closed event.
     */
    private function closeQuestion(YakTask $task): void
    {
        if ($task->status === TaskStatus::AwaitingClarification) {
            $task->update(['status' => TaskStatus::Running]);

            return;
        }

        ThreadShowChanged::publish($task->thread_id);
        $this->events->closed($task);
    }

    /**
     * The answers as the tool takes them: each question's text to the chosen labels joined by ", ", or the free text.
     *
     * @param  array<string, mixed>  $round
     * @param  array<string, array{choices: list<string>, other: string|null}>  $answers
     * @return array<string, string>
     */
    public static function answerTexts(array $round, array $answers): array
    {
        $texts = [];

        foreach ((array) $round['questions'] as $stored) {
            $question = ClarificationQuestion::fromArray((array) $stored);

            if ($question === null) {
                continue;
            }

            $answer = $answers[$question->id] ?? null;
            $parts = array_values(array_filter([...($answer['choices'] ?? []), $answer['other'] ?? null], fn (?string $part): bool => $part !== null && trim($part) !== ''));
            $texts[$question->question] = $parts === [] ? self::NO_ANSWER : implode(', ', $parts);
        }

        return $texts;
    }

    /**
     * @return list<ClarificationQuestion>|null Null when the tool input is not 1 to 4 well-formed questions.
     */
    public static function parse(mixed $input): ?array
    {
        if (! is_array($input) || $input === [] || count($input) > self::MAX_QUESTIONS) {
            return null;
        }

        $questions = [];

        foreach (array_values($input) as $index => $raw) {
            if (! is_array($raw)) {
                return null;
            }

            $optionCount = is_array($raw['options'] ?? null) ? count($raw['options']) : 0;
            $question = ClarificationQuestion::fromArray([
                'id' => 'q' . ($index + 1),
                'header' => $raw['header'] ?? '',
                'question' => $raw['question'] ?? '',
                'options' => $raw['options'] ?? [],
                'multi_select' => ($raw['multiSelect'] ?? false) === true,
            ]);

            if ($question === null || count($question->options) !== $optionCount) {
                return null;
            }

            $questions[] = $question;
        }

        return $questions;
    }

    /**
     * Pulls the shared files the questions reference once the thread lock is released, then tells clients to reload
     * the question so the card shows them. The question is already open, so a failed pull only leaves the files out.
     *
     * @param  list<ClarificationQuestion>  $questions
     */
    private function collectAttachments(Thread $thread, YakTask $task, array $questions, ?TaskRun $run): void
    {
        $names = QuestionAttachments::fileNames($questions);

        if ($names === []) {
            return;
        }

        DB::afterCommit(function () use ($thread, $task, $names, $run): void {
            try {
                app(ThreadArtifacts::class)->collectShared($thread, $names, $run);
                $this->events->opened($task);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function notify(Thread $thread, YakTask $task, int $questionCount): void
    {
        DB::afterCommit(function () use ($thread, $task, $questionCount): void {
            try {
                SendNotificationJob::dispatch($task, NotificationType::Clarification, ClarificationMessage::asked($task->refresh()), personalize: false);
                app(LiveActivities::class)->questionOpened($thread);
                $body = $questionCount === 1 ? 'Yak has a question for you.' : "Yak has {$questionCount} questions for you.";
                app(ThreadPush::class)->send(PushEvent::NeedsYou, $thread, app(PushRecipients::class)->forClarification($thread), $body, "thread-{$thread->id}-clarification", 'card-question');
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
