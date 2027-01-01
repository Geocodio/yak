<?php

namespace App\Services\Ask;

use App\DataTransferObjects\StreamEntry;
use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TurnState;
use App\Events\AskAnswerGrew;
use App\Events\AskMessageChanged;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\TaskRun;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\AccountFailureClassifier;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Services\ClaudeAccounts\UsageReadings;
use App\Services\Threads\BrokerLine;
use App\Services\Threads\TurnCost;
use App\Support\SecretRedactor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies what Claude writes in a conversation: the growing answer, its tool calls, its end and its cost. Runs in the
 * loop of `yak:thread-drivers`, so it never waits for a tool or a container.
 */
class AskDriver
{
    private const int FLUSH_MILLISECONDS = 150;

    /** What the broker says when the session's runner is not there any more. */
    private const array LOST = ['runner_exited', 'no_runner', 'start_refused', 'restarted'];

    /**
     * The answers being written, by channel. `text` is the answer so far, `sent` how much of it was handled and
     * `shown` what the person has of it, without secrets.
     * An answer starts again when Claude writes after a tool call, so `isNextFresh` says that the next text replaces it.
     *
     * @var array<string, array{messageId: int, userId: int, isAboutReview: bool, text: string, sent: int, shown: string, isNextFresh: bool, flushedAt: int}>
     */
    private array $writing = [];

    /** @var array<string, array{0: int, 1: int}> the last line applied per channel: the broker can deliver one twice */
    private array $applied = [];

    public function __construct(private readonly AskSessions $sessions, private readonly AskTools $tools, private readonly UsageReadings $usageReadings) {}

    public function handle(StreamEntry $entry): void
    {
        $position = [$entry->generation, $entry->sequence];

        if ($position <= ($this->applied[$entry->channel] ?? [0, 0])) {
            return;
        }

        $this->apply($entry, $position);
        $this->applied[$entry->channel] = $position;
    }

    /**
     * @param  array{0: int, 1: int}  $position
     */
    private function apply(StreamEntry $entry, array $position): void
    {
        $line = $entry->line;
        $type = $line['type'] ?? null;

        // Text comes many times a second, so it is only collected here and needs no query.
        if (! $entry->fromBroker && $type === 'stream_event' && ($line['event']['type'] ?? null) === 'content_block_delta') {
            $this->write($entry->channel, $line['event']['delta'] ?? []);

            return;
        }

        $session = AskSession::query()->live()->with(['user', 'claudeAccount'])->find(AskSession::idOf($entry->channel));

        if ($session === null) {
            $this->forget($entry->channel);

            return;
        }

        if ($entry->fromBroker) {
            if (in_array(BrokerLine::event($line), self::LOST, true)) {
                $this->forget($entry->channel);
                $this->sessions->lose($session);
            }

            return;
        }

        match ($type) {
            'stream_event' => ($line['event']['type'] ?? null) === 'message_start' ? $this->beginMessage($session) : null,
            'assistant' => $this->showActivity($session, $line),
            'yak.tool_call' => $this->callTool($session, $line),
            'rate_limit_event' => $session->claudeAccount === null ? null : $this->usageReadings->record($session->claudeAccount, $line, CarbonImmutable::now(), $session->model),
            'result' => $this->finish($session, $line, $position),
            default => null,
        };
    }

    private function beginMessage(AskSession $session): void
    {
        $message = $this->runningMessage($session);

        if ($message === null) {
            $this->forget($session->channel());

            return;
        }

        if ($message->first_sign_ms === null) {
            $message->update(['first_sign_ms' => $message->millisecondsSinceAsked()]);
        }

        $this->flush($session->channel());
        $known = $this->writing[$session->channel()] ?? null;
        $text = $known !== null && $known['messageId'] === $message->id ? $known['text'] : (string) $message->answer;
        $this->writing[$session->channel()] = ['messageId' => $message->id, 'userId' => $message->user_id, 'isAboutReview' => $message->isAboutReview(), 'text' => $text, 'sent' => mb_strlen($text), 'shown' => SecretRedactor::redact($text), 'isNextFresh' => true, 'flushedAt' => AskMessage::nowInMilliseconds()];
    }

    private function write(string $channel, mixed $delta): void
    {
        if (! isset($this->writing[$channel]) || ! is_array($delta) || ($delta['type'] ?? null) !== 'text_delta' || ! is_string($delta['text'] ?? null) || $delta['text'] === '') {
            return;
        }

        $isFresh = $this->writing[$channel]['isNextFresh'];

        if ($isFresh) {
            $this->writing[$channel] = [...$this->writing[$channel], 'text' => '', 'sent' => 0, 'shown' => '', 'isNextFresh' => false];
        }

        $this->writing[$channel]['text'] .= $delta['text'];

        if ($isFresh) {
            $message = AskMessage::query()->find($this->writing[$channel]['messageId']);
            $message?->update(['first_word_ms' => $message->first_word_ms ?? $message->millisecondsSinceAsked(), 'activity' => null]);
            $this->flush($channel);
        }
    }

    /** Sends the text that came in since the last time, for the answers that are due. */
    public function flushDue(): void
    {
        foreach ($this->writing as $channel => $answer) {
            if (AskMessage::nowInMilliseconds() - $answer['flushedAt'] >= self::FLUSH_MILLISECONDS) {
                $this->flush($channel);
            }
        }
    }

    public function hasPending(): bool
    {
        return array_any($this->writing, fn (array $answer): bool => mb_strlen($answer['text']) > $answer['sent']);
    }

    private function flush(string $channel): void
    {
        $answer = $this->writing[$channel] ?? null;

        if ($answer === null || mb_strlen($answer['text']) <= $answer['sent']) {
            return;
        }

        // Read and saved as a model, so the text is encrypted. A question that was stopped takes no more text.
        $message = AskMessage::query()->where('state', AskMessageState::Running)->find($answer['messageId']);

        if ($message === null) {
            $this->forget($channel);

            return;
        }

        // The whole answer is checked each time: a secret can come in two pieces, and then its first piece is taken back.
        $shown = SecretRedactor::redact($answer['text']);
        $same = mb_strlen(mb_strcut($shown, 0, strspn($shown ^ $answer['shown'], "\0")));
        $message->update(['answer' => $shown]);
        AskAnswerGrew::dispatch($answer['userId'], $answer['messageId'], $same, mb_substr($shown, $same), $answer['isAboutReview']);
        $this->writing[$channel] = [...$answer, 'sent' => mb_strlen($answer['text']), 'shown' => $shown, 'flushedAt' => AskMessage::nowInMilliseconds()];
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function showActivity(AskSession $session, array $line): void
    {
        foreach ((array) ($line['message']['content'] ?? []) as $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== 'tool_use') {
                continue;
            }

            $message = $this->runningMessage($session);

            if ($message !== null) {
                $message->update(['activity' => AskTools::activity((string) ($block['name'] ?? ''), (array) ($block['input'] ?? []))]);
                AskMessageChanged::dispatch($message);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function callTool(AskSession $session, array $line): void
    {
        $callId = (string) ($line['call_id'] ?? '');
        $message = $this->runningMessage($session);

        if ($message === null) {
            $this->tools->answer($session, $callId, 'The person stopped this question.', isError: true);

            return;
        }

        $session->update(['last_used_at' => now()]);
        $this->tools->handle($session, $message, $callId, (string) ($line['tool'] ?? ''), (array) ($line['input'] ?? []));
    }

    /**
     * The result line ends the question: Claude has no background work here that could go on after it.
     *
     * @param  array<string, mixed>  $line
     * @param  array{0: int, 1: int}  $position
     */
    private function finish(AskSession $session, array $line, array $position): void
    {
        // Saved before, and only what follows failed. The next question can run already, so nothing here may touch it.
        if ($this->isFinished($session, $position)) {
            $this->sessions->handOver($session);

            return;
        }

        $message = $session->ask_message_id === null ? null : AskMessage::query()->find($session->ask_message_id);
        $this->flush($session->channel());
        $this->forget($session->channel());

        $failure = (new AccountFailureClassifier)->classify($line);
        $answer = is_string($line['result'] ?? null) ? trim(SecretRedactor::redact($line['result'])) : '';
        $isAnswered = $failure === null && ($line['is_error'] ?? false) !== true && $answer !== '';

        // Yak's own proxy refused the placeholder: a new session gets a new one.
        if ($failure?->kind === AccountFailureKind::ProxyRejected) {
            $this->recordUsage($session, $message, $line, $isAnswered);
            $this->sessions->lose($session);

            return;
        }

        $running = $message?->state === AskMessageState::Running ? $message : null;

        if ($running !== null && ! $isAnswered) {
            $this->failWith($session, $running, $failure);
        }

        // All or nothing: a line whose writes fail comes again and must find the question still in work.
        DB::transaction(function () use ($session, $message, $line, $position, $running, $isAnswered, $answer): void {
            $this->recordUsage($session, $message, $line, $isAnswered);
            $session->update(['ask_message_id' => null, 'finished_line' => $position, 'last_used_at' => now()]);

            if ($running !== null && $isAnswered) {
                $elapsed = $running->millisecondsSinceAsked();
                $running->update(['state' => AskMessageState::Answered, 'answer' => $answer, 'activity' => null, 'first_sign_ms' => $running->first_sign_ms ?? $elapsed, 'first_word_ms' => $running->first_word_ms ?? $elapsed, 'answer_ms' => $elapsed, 'finished_at' => now()]);
            }
        });

        if ($running !== null && $isAnswered) {
            AskMessageChanged::dispatch($running);
        }

        if ($session->claudeAccount !== null && $failure?->kind === AccountFailureKind::AuthFailed) {
            $this->sessions->end($session);
        }

        $this->sessions->handOver($session);
    }

    private function failWith(AskSession $session, AskMessage $message, ?AccountFailure $failure): void
    {
        $account = $session->claudeAccount;

        if ($account !== null && $failure?->kind === AccountFailureKind::AuthFailed) {
            $account->markInvalid('Claude rejected this secret.');
            $this->sessions->fail($message, AskFailure::AccountRefused);

            return;
        }

        if ($account !== null && $failure?->kind === AccountFailureKind::UsageLimit) {
            $account->recordUsageLimit(null, $session->model);
            // Without a name: the notice of a shared account goes to other people.
            app(UsageLimitNotice::class)->send($account, $account->usage_limit_resets_at);
            $this->sessions->fail($message, AskFailure::AccountLimit, $account->usage_limit_resets_at);

            return;
        }

        $this->sessions->fail($message, AskFailure::Broke);
    }

    /**
     * What the question used, on the account it ran on. The row holds no text, and it stays when the question is deleted.
     *
     * @param  array<string, mixed>  $line
     */
    private function recordUsage(AskSession $session, ?AskMessage $message, array $line, bool $isAnswered): void
    {
        $tokens = TurnCost::tokens($line);
        $startedAt = $message === null ? now() : CarbonImmutable::createFromTimestampMs($message->asked_at_ms);

        TaskRun::query()->create([
            'kind' => TaskRunKind::Ask,
            'claude_account_id' => $session->claude_account_id,
            'driver_user_id' => $session->user_id,
            'model' => $session->model,
            'turn_state' => match (true) {
                $message?->state === AskMessageState::Stopped => TurnState::Interrupted,
                $isAnswered => TurnState::Completed,
                default => TurnState::Failed,
            },
            'outcome' => $isAnswered ? TaskRunOutcome::Success : TaskRunOutcome::Error,
            'started_at' => $startedAt,
            'agent_started_at' => $startedAt,
            'agent_finished_at' => now(),
            'finished_at' => now(),
            'num_turns' => (int) ($line['num_turns'] ?? 0),
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cache_read_tokens' => $tokens['cache_read'],
            'cache_creation_tokens' => $tokens['cache_creation'],
            'model_usage' => TurnCost::modelUsage($line),
            'recorded_cost_usd' => TurnCost::deltaUsd($line, $session->cost_usd),
        ]);

        $session->update(['cost_usd' => TurnCost::sessionTotalUsd($line, $session->cost_usd)]);
    }

    /** A line that keeps failing ends its question. Its text is not kept anywhere. */
    public function giveUp(StreamEntry $entry): void
    {
        $session = AskSession::query()->live()->find(AskSession::idOf($entry->channel));

        if ($session !== null && ! $this->isFinished($session, [$entry->generation, $entry->sequence])) {
            $message = $this->runningMessage($session);
            $message === null ?: $this->sessions->fail($message, AskFailure::Broke);
            $this->forget($entry->channel);
            $this->sessions->lose($session);
        }
    }

    /**
     * @param  array{0: int, 1: int}  $position
     */
    private function isFinished(AskSession $session, array $position): bool
    {
        return $session->finished_line !== null && $position <= $session->finished_line;
    }

    private function runningMessage(AskSession $session): ?AskMessage
    {
        return $session->ask_message_id === null ? null : AskMessage::query()->where('state', AskMessageState::Running)->find($session->ask_message_id);
    }

    private function forget(string $channel): void
    {
        unset($this->writing[$channel]);
    }
}
