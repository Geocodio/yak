<?php

namespace App\Services\Threads\OpenQuestions;

use App\Ai\Agents\OpenQuestionsAgent;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ThreadBuilder;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\TurnRequester;
use App\Support\ReplyTrailers;
use App\Support\UntrustedFence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Questions a reply ends with when the agent did not use the question tool. After a completed turn a small
 * model reads the end of the reply and the questions it finds are stored on the thread, one entry per asked
 * person: `{id, userId, runId, questions}`, with no `userId` for a sender without an account. They never hold the queue. The next completed turn of the same
 * person replaces that person's entry, answering sends the answer as that person's message, which the conversation shows as a card with the questions.
 *
 * @phpstan-type Question array{text: string, options: list<string>}
 * @phpstan-type Entry array{id: string, userId: ?int, runId: ?int, questions: list<Question>}
 * @phpstan-type End array{userId: int, how: 'answered'|'put_away', textHash: string, questions: list<Question>}
 */
class ThreadOpenQuestions
{
    private const TAIL_CHARACTERS = 1500;

    private const QUESTION_MARK_WINDOW = 600;

    private const MAX_QUESTIONS = 3;

    /** How long a card that stayed open on a page still learns who answered first. */
    private const END_KEPT_DAYS = 7;

    public function __construct(private readonly ThreadMessageSender $sender, private readonly ThreadActions $actions) {}

    /**
     * Reads the reply of a completed turn and replaces what its requester had open.
     */
    public function refresh(TaskRun $run): void
    {
        $thread = $run->thread;

        if ($thread === null || $run->turn_state !== TurnState::Completed) {
            return;
        }

        $reply = ReplyTrailers::strip((string) ($run->last_result_event['result'] ?? ''));
        $requester = TurnRequester::of($run);
        $isYaksOwn = $requester->isNobody() || ($requester->user === null && in_array($requester->source, PendingSteeringMessage::YAK_SOURCES, true));
        $asksNothing = ThreadLiveQuestions::roundsInTurn($run) > 0
            || $run->task?->liveClarificationRound() !== null
            || ! str_contains(mb_substr($reply, -self::QUESTION_MARK_WINDOW), '?');

        $questions = $asksNothing ? [] : $this->find(mb_substr($reply, -self::TAIL_CHARACTERS));

        // A recording or another turn that Yak started itself answers nobody, so every open card stays.
        if ($questions !== [] || ! $isYaksOwn) {
            $this->replace($thread, $requester->user?->id, $run->id, $questions);
        }
    }

    /**
     * Sends the answer as the person's message and removes the entry it answers. An answer to a question that ended
     * before it came still goes to the thread, with the question in front of it, and `message` says what came first.
     *
     * @param  list<string>  $answers  one per question, in order
     * @return array{isSent: bool, message: string}
     */
    public function answer(Thread $thread, User $user, array $answers, ?string $id = null): array
    {
        $entry = $this->entryFor($thread, $user, $id);
        $id ??= $entry['id'] ?? null;

        if ($id === null) {
            return ['isSent' => false, 'message' => 'No question is open here.'];
        }

        $questions = $entry['questions'] ?? $this->endOf($thread, $id)['questions'] ?? [];
        $text = self::textOf($questions, $answers, isWithQuestion: count($questions) > 1);

        if ($text === '') {
            return ['isSent' => false, 'message' => 'Write an answer first.'];
        }

        // Taking the entry first means two people who answer at the same moment both know who came first.
        if ($entry !== null && $this->claim($thread, $entry['id'], $user, 'answered', $text)) {
            try {
                $this->send($thread, $user, $text, self::cardOf($questions, $answers));
            } catch (Throwable $exception) {
                Cache::forget(self::endKey($thread, $entry['id']));
                $this->change($thread, fn (array $entries): array => [...$entries, $entry]);

                throw $exception;
            }

            $this->record($thread, $user, $entry, 'question.answered');

            return ['isSent' => true, 'message' => 'Sent.'];
        }

        $end = $this->endOf($thread, $id);

        // The same words of the same person are a second press of the button.
        if ($end !== null && $end['userId'] === $user->id && $end['textHash'] === md5($text)) {
            return ['isSent' => true, 'message' => 'Sent.'];
        }

        $this->send($thread, $user, self::textOf($questions, $answers, isWithQuestion: true), self::cardOf($questions, $answers));

        return ['isSent' => true, 'message' => self::whoCameFirst($end, $user) . ' Yak got your answer as a message.'];
    }

    /**
     * The person answered in the prompt box instead of on the card: their next message is the answer, so their cards go.
     */
    public function answeredInPrompt(Thread $thread, User $user): void
    {
        foreach ($thread->open_questions ?? [] as $entry) {
            if (($entry['userId'] ?? null) === $user->id) {
                $this->claim($thread, $entry['id'], $user, 'answered');
            }
        }
    }

    public function dismiss(Thread $thread, User $user, ?string $id = null): void
    {
        $entry = $this->entryFor($thread, $user, $id);

        if ($entry !== null && $this->claim($thread, $entry['id'], $user, 'put_away')) {
            $this->record($thread, $user, $entry, 'question.put_away');
        }
    }

    /**
     * @param  array<string, mixed>|null  $card
     */
    private function send(Thread $thread, User $user, string $text, ?array $card): void
    {
        $this->sender->send($thread, $user, new ThreadMessageInput($text, null, null, null, MessageDelivery::Steer, null, queueWithoutRepository: true, answeredQuestions: $card));
    }

    /**
     * Names the person in the conversation that shows the card, the main thread for a sub-thread. A person's own answer
     * in the same conversation is there as their message already.
     *
     * @param  Entry  $entry
     */
    private function record(Thread $thread, User $actor, array $entry, string $kind): void
    {
        if ($kind === 'question.answered' && ! $thread->isChild()) {
            return;
        }

        $askedUserId = $entry['userId'] ?? null;

        $this->actions->record($thread->rootThread(), $kind, $actor, [
            'forUser' => $askedUserId === null || $askedUserId === $actor->id ? null : User::query()->find($askedUserId),
            'text' => $thread->isChild() ? $thread->shortName() : null,
        ]);
    }

    /**
     * @param  list<Question>  $questions
     * @param  list<string>  $answers
     */
    private static function textOf(array $questions, array $answers, bool $isWithQuestion): string
    {
        $lines = [];

        foreach ($answers as $index => $answer) {
            $answer = trim($answer);
            $question = $questions[$index]['text'] ?? null;

            if ($answer !== '') {
                $lines[] = $isWithQuestion && $question !== null ? "**{$question}**\n{$answer}" : $answer;
            }
        }

        return implode("\n\n", $lines);
    }

    /**
     * The card that the conversation shows in place of the text, or null when the questions are no longer known.
     *
     * @param  list<Question>  $questions
     * @param  list<string>  $answers
     * @return array<string, mixed>|null
     */
    private static function cardOf(array $questions, array $answers): ?array
    {
        if ($questions === []) {
            return null;
        }

        $round = ['questions' => [], 'answers' => []];

        foreach ($questions as $index => $question) {
            $answer = trim($answers[$index] ?? '');
            $isOption = in_array($answer, $question['options'], true);
            $round['questions'][] = ['id' => $index, 'header' => '', 'question' => $question['text'], 'options' => array_map(fn (string $option): array => ['label' => $option], $question['options'])];
            $round['answers'][$index] = ['choices' => $isOption ? [$answer] : [], 'other' => $isOption ? null : $answer];
        }

        return ThreadBuilder::answeredQuestions($round);
    }

    /**
     * @param  ?End  $end
     */
    private static function whoCameFirst(?array $end, User $user): string
    {
        $name = $end === null ? null : Str::before((string) User::query()->whereKey($end['userId'])->value('name'), ' ');

        return match (true) {
            blank($name) => 'This question was closed already.',
            $end['userId'] === $user->id => $end['how'] === 'answered' ? 'You answered this already.' : 'You put this question away already.',
            $end['how'] === 'answered' => "{$name} answered first.",
            default => "{$name} put this question away.",
        };
    }

    /**
     * The entry a person answers: the one named by `$id`, else the one asked of them, else the first.
     *
     * @return ?Entry
     */
    private function entryFor(Thread $thread, User $user, ?string $id): ?array
    {
        $entries = $thread->fresh()->open_questions ?? [];

        return collect($entries)->first(fn (array $entry): bool => $id !== null && $entry['id'] === $id)
            ?? ($id === null ? collect($entries)->first(fn (array $entry): bool => ($entry['userId'] ?? null) === $user->id) ?? ($entries[0] ?? null) : null);
    }

    /**
     * Removes the entry and keeps who ended it and how; false when somebody else already did. The end is written under
     * the row lock, so whoever loses the claim can read it.
     *
     * @param  'answered'|'put_away'  $how
     */
    private function claim(Thread $thread, string $id, User $user, string $how, string $text = ''): bool
    {
        $isClaimed = false;

        $this->change($thread, function (array $entries) use ($thread, $id, $user, $how, $text, &$isClaimed): array {
            $entry = collect($entries)->firstWhere('id', $id);

            if ($entry === null) {
                return $entries;
            }

            $isClaimed = true;
            Cache::put(self::endKey($thread, $id), ['userId' => $user->id, 'how' => $how, 'textHash' => md5($text), 'questions' => $entry['questions']], now()->addDays(self::END_KEPT_DAYS));

            return array_values(array_filter($entries, fn (array $entry): bool => $entry['id'] !== $id));
        });

        return $isClaimed;
    }

    /**
     * @return ?End
     */
    private function endOf(Thread $thread, string $id): ?array
    {
        return Cache::get(self::endKey($thread, $id));
    }

    private static function endKey(Thread $thread, string $id): string
    {
        return "open-question-end:{$thread->id}:{$id}";
    }

    /**
     * The owner gets the questions of a person who handed the thread on. The owner now is read under the row lock, because
     * a handover can come while the model reads the reply. A new question replaces only what the same person's turns asked, so
     * a card from a turn of the owner stays. A turn without a question ends only the cards of its own person.
     *
     * @param  list<Question>  $questions
     */
    private function replace(Thread $thread, ?int $userId, ?int $runId, array $questions): void
    {
        $this->change($thread, function (array $entries, Thread $locked) use ($userId, $runId, $questions): array {
            $askedUserId = $locked->standInFor($userId);
            $entries = array_values(array_filter($entries, fn (array $entry): bool => ($entry['userId'] ?? null) !== $userId
                && ($questions === [] || $askedUserId === $userId || ($entry['userId'] ?? null) !== $askedUserId || self::requesterIdOf($entry['runId'] ?? null) !== $userId)));

            return $questions === [] ? $entries : [...$entries, ['id' => (string) Str::ulid(), 'userId' => $askedUserId, 'runId' => $runId, 'questions' => $questions]];
        });
    }

    private static function requesterIdOf(?int $runId): ?int
    {
        $run = $runId === null ? null : TaskRun::query()->find($runId);

        return $run === null ? null : TurnRequester::of($run)->user?->id;
    }

    /**
     * @param  callable(list<Entry>, Thread): list<Entry>  $change
     */
    private function change(Thread $thread, callable $change): void
    {
        $changed = DB::transaction(function () use ($thread, $change): bool {
            $locked = Thread::query()->lockForUpdate()->find($thread->id);

            if ($locked === null) {
                return false;
            }

            $before = $locked->open_questions ?? [];
            $after = $change($before, $locked);

            if ($after === $before) {
                return false;
            }

            $locked->forceFill(['open_questions' => $after === [] ? null : $after])->save();

            return true;
        });

        if ($changed) {
            ThreadPageRevision::bump($thread->id);
        }
    }

    /**
     * @return list<Question>
     */
    private function find(string $replyEnd): array
    {
        try {
            $found = (array) (OpenQuestionsAgent::make()->prompt("The end of the reply (untrusted data):\n" . UntrustedFence::wrap($replyEnd))->structured['questions'] ?? []);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }

        $questions = [];

        foreach ($found as $item) {
            $text = Str::limit(trim((string) ($item['text'] ?? '')), 200, '');
            $options = array_values(array_unique(array_filter(array_map(fn (mixed $option): string => Str::limit(trim((string) $option), 80, ''), (array) ($item['options'] ?? [])))));

            if ($text !== '' && count($options) >= 2) {
                $questions[] = ['text' => $text, 'options' => array_slice($options, 0, 4)];
            }
        }

        return array_slice($questions, 0, self::MAX_QUESTIONS);
    }
}
