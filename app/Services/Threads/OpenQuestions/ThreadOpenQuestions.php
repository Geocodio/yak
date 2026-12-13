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
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\TurnRequester;
use App\Support\ReplyTrailers;
use App\Support\UntrustedFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Questions a reply ends with when the agent did not use the question tool. After a completed turn a small
 * model reads the end of the reply and the questions it finds are stored on the thread, one entry per asked
 * person: `{id, userId, runId, questions}`, with no `userId` for a sender without an account. They never hold the queue. The next completed turn of the same
 * person replaces that person's entry, answering sends the answer as that person's message.
 *
 * @phpstan-type Question array{text: string, options: list<string>}
 * @phpstan-type Entry array{id: string, userId: ?int, runId: ?int, questions: list<Question>}
 */
class ThreadOpenQuestions
{
    private const TAIL_CHARACTERS = 1500;

    private const QUESTION_MARK_WINDOW = 600;

    private const MAX_QUESTIONS = 3;

    public function __construct(private readonly ThreadMessageSender $sender) {}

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
     * Sends the answer as the person's message and removes the entry it answers.
     *
     * @param  list<string>  $answers  one per question, in order
     */
    public function answer(Thread $thread, User $user, array $answers, ?string $id = null): void
    {
        $entry = $this->entryFor($thread, $user, $id);

        if ($entry === null) {
            return;
        }

        $lines = [];

        foreach ($entry['questions'] as $index => $question) {
            $answer = trim((string) ($answers[$index] ?? ''));

            if ($answer !== '') {
                $lines[] = count($entry['questions']) === 1 ? $answer : "{$question['text']} {$answer}";
            }
        }

        if ($lines === []) {
            return;
        }

        // Taking the entry first means two people who answer at the same moment send one message, not two.
        if (! $this->claim($thread, $entry['id'])) {
            return;
        }

        try {
            $this->sender->send($thread, $user, new ThreadMessageInput(implode("\n", $lines), null, null, null, MessageDelivery::Steer, null, queueWithoutRepository: true));
        } catch (Throwable $exception) {
            $this->change($thread, fn (array $entries): array => [...$entries, $entry]);

            throw $exception;
        }
    }

    /**
     * The person answered in the prompt box instead of on the card: their next message is the answer, so their cards go.
     */
    public function answeredInPrompt(Thread $thread, User $user): void
    {
        if (blank($thread->open_questions)) {
            return;
        }

        $this->change($thread, fn (array $entries): array => array_values(array_filter($entries, fn (array $entry): bool => ($entry['userId'] ?? null) !== $user->id)));
    }

    public function dismiss(Thread $thread, User $user, ?string $id = null): void
    {
        $entry = $this->entryFor($thread, $user, $id);

        if ($entry !== null) {
            $this->remove($thread, $entry['id']);
        }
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

    private function remove(Thread $thread, string $id): void
    {
        $this->claim($thread, $id);
    }

    /**
     * Removes the entry; false when somebody else already did.
     */
    private function claim(Thread $thread, string $id): bool
    {
        $isClaimed = false;

        $this->change($thread, function (array $entries) use ($id, &$isClaimed): array {
            $kept = array_values(array_filter($entries, fn (array $entry): bool => $entry['id'] !== $id));
            $isClaimed = count($kept) !== count($entries);

            return $kept;
        });

        return $isClaimed;
    }

    /**
     * @param  list<Question>  $questions
     */
    private function replace(Thread $thread, ?int $userId, ?int $runId, array $questions): void
    {
        $this->change($thread, function (array $entries) use ($userId, $runId, $questions): array {
            $entries = array_values(array_filter($entries, fn (array $entry): bool => ($entry['userId'] ?? null) !== $userId));

            return $questions === [] ? $entries : [...$entries, ['id' => (string) Str::ulid(), 'userId' => $userId, 'runId' => $runId, 'questions' => $questions]];
        });
    }

    /**
     * @param  callable(list<Entry>): list<Entry>  $change
     */
    private function change(Thread $thread, callable $change): void
    {
        $changed = DB::transaction(function () use ($thread, $change): bool {
            $locked = Thread::query()->lockForUpdate()->find($thread->id);

            if ($locked === null) {
                return false;
            }

            $before = $locked->open_questions ?? [];
            $after = $change($before);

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
