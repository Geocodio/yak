<?php

namespace App\Services\Threads\Reviews;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Exceptions\ThreadActionRefused;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ThreadBuilder;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The review question card of a thread. Unlike Claude's own question card it is kept on the server and does not pause
 * the turn: Yak asks, goes on fixing the clear items, and the answers arrive as a message into the running turn, or
 * start the next one. Anyone who can drive the thread may answer.
 *
 * @phpstan-import-type ReviewQuestionStep from ReviewQuestionCard
 */
class ReviewQuestionCards
{
    private const MAX_STEPS = 12;

    public function open(Thread $thread): ?ReviewQuestionCard
    {
        return ReviewQuestionCard::query()->where('thread_id', $thread->id)->where('state', 'open')->latest('id')->first();
    }

    /**
     * Puts the steps on the thread's card: a new card, or new steps on the open one.
     *
     * @param  array<int, mixed>  $steps  as Claude wrote them
     * @return list<string> the ids of the new steps
     *
     * @throws ThreadActionRefused
     */
    public function ask(Thread $thread, ?TaskRun $run, array $steps): array
    {
        if ($steps === []) {
            throw self::refused('Give at least one step.');
        }

        return DB::transaction(function () use ($thread, $run, $steps): array {
            $card = ReviewQuestionCard::query()->where('thread_id', $thread->id)->where('state', 'open')->lockForUpdate()->latest('id')->first();
            $isNew = $card === null;
            $card ??= new ReviewQuestionCard(['thread_id' => $thread->id, 'task_run_id' => $run?->id, 'version' => 0, 'steps' => [], 'state' => 'open']);
            $existing = $card->steps;

            if (count($existing) + count($steps) > self::MAX_STEPS) {
                throw self::refused('A card holds at most ' . self::MAX_STEPS . ' steps. Decide the clear ones yourself.');
            }

            $version = $card->version + 1;
            $added = [];

            foreach ($steps as $input) {
                $step = $this->step(is_array($input) ? $input : [], 's' . (count($existing) + 1), $version);
                $existing[] = $step;
                $added[] = $step['id'];
            }

            $card->forceFill(['steps' => $existing, 'version' => $isNew ? 1 : $version, 'task_run_id' => $run->id ?? $card->task_run_id])->save();
            ThreadPageRevision::bump($thread->id);

            return $added;
        });
    }

    /**
     * Withdraws steps from the open card with the one-line reason the card shows. Answers on other steps stay.
     *
     * @param  list<array{id: string, reason: string}>  $removals
     * @return int how many steps were withdrawn
     */
    public function remove(Thread $thread, array $removals): int
    {
        $byId = [];

        foreach ($removals as $removal) {
            $byId[$removal['id']] = Str::limit(trim($removal['reason']) === '' ? 'Yak withdrew this question.' : trim($removal['reason']), 160);
        }

        return $this->withdrawWhere($thread, fn (array $step): ?string => $byId[$step['id']] ?? null);
    }

    /**
     * Withdraws the steps about one plan item or finding, as when the deep review withdraws the finding.
     */
    public function removeFor(Thread $thread, string $itemKey, string $reason): int
    {
        $findingId = str_starts_with($itemKey, 'finding:') ? (int) substr($itemKey, 8) : null;

        return $this->withdrawWhere($thread, fn (array $step): ?string => $step['itemKey'] === $itemKey || ($findingId !== null && $step['findingId'] === $findingId) ? $reason : null);
    }

    /**
     * Turns answers into the card's answers, who gave them and when, and clears that person's draft of them. Only a send
     * does this: until then a pick and a note are the person's private draft. A withdrawn step is refused with its reason.
     *
     * @param  array<string, array{choices?: mixed, other?: mixed}>  $answers  by step id
     *
     * @throws ThreadActionRefused
     */
    public function answer(ReviewQuestionCard $card, User $person, array $answers): ReviewQuestionCard
    {
        return DB::transaction(function () use ($card, $person, $answers): ReviewQuestionCard {
            $card = ReviewQuestionCard::query()->lockForUpdate()->findOrFail($card->id);

            if ($card->state !== 'open') {
                throw self::refused('These questions were already answered.');
            }

            $steps = $card->steps;
            $drafts = $card->drafts ?? [];

            foreach ($steps as $index => $step) {
                if (! array_key_exists($step['id'], $answers)) {
                    continue;
                }

                if ($step['removedReason'] !== null) {
                    throw self::refused("That question is no longer asked: {$step['removedReason']}");
                }

                [$choices, $other] = $this->given($step, $answers[$step['id']]);
                unset($drafts[(string) $person->id][$step['id']]);

                $steps[$index]['answer'] = $choices === [] && $other === null ? null : [
                    'choices' => $choices,
                    'other' => $other,
                    'byUserId' => $person->id,
                    'byName' => $person->name,
                    'at' => now()->toIso8601String(),
                ];
            }

            $card->forceFill(['steps' => $steps, 'drafts' => array_filter($drafts)])->save();
            ThreadPageRevision::bump($card->thread_id);

            return $card;
        });
    }

    /**
     * Keeps one person's unsent pick and note for a step, so a reload, another device or a failed send does not lose
     * them. Sending turns it into the answer. Nobody else sees a draft, so the page is not told to reload.
     *
     * @param  array{choices?: mixed, other?: mixed}  $given
     *
     * @throws ThreadActionRefused
     */
    public function saveDraft(ReviewQuestionCard $card, User $person, string $stepId, array $given): void
    {
        DB::transaction(function () use ($card, $person, $stepId, $given): void {
            $card = ReviewQuestionCard::query()->lockForUpdate()->findOrFail($card->id);
            $step = collect($card->steps)->firstWhere('id', $stepId);

            if ($card->state !== 'open' || $step === null) {
                throw self::refused('These questions were already answered.');
            }

            [$choices, $other] = $this->given($step, $given);
            $drafts = $card->drafts ?? [];
            $drafts[(string) $person->id][$stepId] = ['choices' => $choices, 'other' => $other, 'at' => now()->toIso8601String()];

            $card->forceFill(['drafts' => $drafts])->save();
        });
    }

    /**
     * The picks that are options of the step, one unless it takes several, and the trimmed note.
     *
     * @param  ReviewQuestionStep  $step
     * @param  array{choices?: mixed, other?: mixed}  $given
     * @return array{0: list<string>, 1: ?string}
     */
    private function given(array $step, array $given): array
    {
        $labels = array_column($step['options'], 'label');
        $choices = array_values(array_intersect(array_map(strval(...), array_filter((array) ($given['choices'] ?? []), is_scalar(...))), $labels));
        $other = is_string($given['other'] ?? null) && trim($given['other']) !== '' ? Str::limit(trim($given['other']), 2000) : null;

        return [$step['multiSelect'] ? $choices : array_slice($choices, 0, 1), $other];
    }

    /**
     * Sends the person's draft as the card's answers into the thread: into the running turn, or as the start of the next one. The person must have
     * seen the card's current version, so a step Yak added a moment ago is never sent unseen.
     *
     * @throws ThreadActionRefused
     */
    public function send(Thread $thread, ReviewQuestionCard $card, User $person, int $seenVersion): void
    {
        $before = [];
        $card = DB::transaction(function () use ($card, $seenVersion, $person, &$before): ReviewQuestionCard {
            $card = ReviewQuestionCard::query()->lockForUpdate()->findOrFail($card->id);

            if ($card->state !== 'open') {
                throw self::refused('These answers were already sent.');
            }

            if ($card->version !== $seenVersion) {
                throw self::refused('Yak changed the questions. Look at the new ones, then send.');
            }

            $mine = array_intersect_key($card->drafts[(string) $person->id] ?? [], array_column(array_filter($card->steps, fn (array $step): bool => $step['removedReason'] === null), null, 'id'));
            $before = ['steps' => $card->steps, 'drafts' => $card->drafts ?? []];
            $card = $this->answer($card, $person, $mine);
            $card->forceFill(['state' => 'sent', 'sent_at' => now(), 'sent_by_user_id' => $person->id])->save();

            return $card;
        });

        $steps = $card->currentSteps();
        $round = [
            'questions' => array_map(fn (array $step): array => ['id' => $step['id'], 'header' => $this->label($step), 'question' => $step['question'], 'options' => $step['options']], $steps),
            'answers' => array_column(array_map(fn (array $step): array => ['id' => $step['id'], 'choices' => $step['answer']['choices'] ?? [], 'other' => $step['answer']['other'] ?? null], $steps), null, 'id'),
        ];

        try {
            app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput(
                $this->textForClaude($steps),
                null,
                null,
                null,
                MessageDelivery::Steer,
                null,
                answeredQuestions: ThreadBuilder::answeredQuestions($round),
            ));
        } catch (ThreadActionRefused $refusal) {
            $card->forceFill([...$before, 'state' => 'open', 'sent_at' => null, 'sent_by_user_id' => null])->save();

            throw $refusal;
        }

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * Drops the open card, as when the pull request merges mid-turn.
     */
    public function close(Thread $thread, string $reason): void
    {
        if (ReviewQuestionCard::query()->where('thread_id', $thread->id)->where('state', 'open')->update(['state' => 'closed', 'closed_reason' => $reason]) > 0) {
            ThreadPageRevision::bump($thread->id);
        }
    }

    /**
     * @param  list<ReviewQuestionStep>  $steps
     */
    public function textForClaude(array $steps): string
    {
        $lines = ['Answers to your review questions. Act on them now; the card is closed.'];

        foreach ($steps as $step) {
            $answer = $step['answer'];
            $chosen = $answer === null ? 'no answer: decide yourself, or leave the item open and say so' : implode('; ', array_filter([
                $answer['choices'] === [] ? null : implode(', ', $answer['choices']),
                $answer['other'] === null ? null : ($answer['choices'] === [] ? "no option picked, they wrote: \"{$answer['other']}\"" : "and they added: \"{$answer['other']}\""),
            ]));
            $who = $answer === null ? '' : " (answered by {$answer['byName']})";
            $about = $step['itemKey'] ?? ($step['findingId'] !== null ? "finding:{$step['findingId']}" : null);
            $lines[] = "- [{$step['id']}" . ($about === null ? '' : " {$about}") . "] {$this->label($step)}: {$step['question']} → {$chosen}{$who}";
        }

        return implode("\n", $lines);
    }

    /**
     * @param  ReviewQuestionStep  $step
     */
    public function label(array $step): string
    {
        return $step['pr'] === null ? $step['header'] : "#{$step['pr']} · {$step['header']}";
    }

    /**
     * @param  callable(ReviewQuestionStep): ?string  $reasonFor
     */
    private function withdrawWhere(Thread $thread, callable $reasonFor): int
    {
        return DB::transaction(function () use ($thread, $reasonFor): int {
            $card = ReviewQuestionCard::query()->where('thread_id', $thread->id)->where('state', 'open')->lockForUpdate()->latest('id')->first();

            if ($card === null) {
                return 0;
            }

            $steps = $card->steps;
            $removed = 0;

            foreach ($steps as $index => $step) {
                $reason = $step['removedReason'] === null ? $reasonFor($step) : null;

                if ($reason !== null) {
                    $steps[$index]['removedReason'] = $reason;
                    $removed++;
                }
            }

            if ($removed > 0) {
                $card->forceFill(['steps' => $steps, 'version' => $card->version + 1])->save();
                ThreadPageRevision::bump($thread->id);
            }

            return $removed;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return ReviewQuestionStep
     *
     * @throws ThreadActionRefused
     */
    private function step(array $input, string $id, int $version): array
    {
        $header = trim((string) ($input['header'] ?? ''));
        $question = trim((string) ($input['question'] ?? ''));
        $options = array_values(array_filter((array) ($input['options'] ?? []), is_array(...)));

        if ($header === '' || $question === '' || count($options) < 2 || count($options) > 4) {
            throw self::refused('Each step needs a header, a question and 2 to 4 options.');
        }

        $options = array_map(fn (array $option): array => [
            'label' => Str::limit(trim((string) ($option['label'] ?? '')), 80, ''),
            'example' => Str::limit(trim((string) ($option['example'] ?? '')), 120),
            'description' => Str::limit(trim((string) ($option['description'] ?? '')), 300),
            'recommended' => ($option['recommended'] ?? false) === true,
        ], $options);

        if (in_array('', array_column($options, 'label'), true) || count(array_unique(array_column($options, 'label'))) !== count($options)) {
            throw self::refused('Every option needs its own label.');
        }

        $pr = $input['pr'] ?? null;
        $findingId = $input['finding_id'] ?? null;
        $why = trim((string) ($input['why'] ?? ''));
        $found = trim((string) ($input['found'] ?? ''));
        $recommendation = trim((string) ($input['recommendation'] ?? ''));
        $item = trim((string) ($input['item'] ?? ''));

        return [
            'id' => $id,
            'pr' => is_numeric($pr) ? (int) $pr : null,
            'header' => Str::limit($header, 40),
            'question' => Str::limit($question, 600),
            'found' => $found === '' ? null : Str::limit($found, 400),
            'why' => $why === '' ? null : Str::limit($why, 400),
            'recommendation' => $recommendation === '' ? null : Str::limit($recommendation, 300),
            'findingId' => is_numeric($findingId) ? (int) $findingId : (str_starts_with($item, 'finding:') ? (int) substr($item, 8) : null),
            'itemKey' => $item === '' ? null : $item,
            'multiSelect' => ($input['multi_select'] ?? false) === true,
            'options' => $options,
            'addedInVersion' => $version,
            'removedReason' => null,
            'answer' => null,
        ];
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }
}
