<?php

namespace App\Services\Threads\Reviews;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryRole;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadQuestionData;
use App\Models\Artifact;
use App\Models\PrReviewFinding;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\ThreadBuilder;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadPageRevision;
use App\Support\QuestionAttachments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The review question card of a thread. Unlike Claude's own question card it is kept on the server and does not pause
 * the turn: Yak asks, goes on fixing the clear items, and a sent answer is stored. The next fix turn of the review loop
 * carries every answer not delivered yet; an address turn a person started, and a thread that holds no pull request,
 * get it as a message. Anyone who can drive the thread may answer.
 *
 * @phpstan-import-type ReviewQuestionStep from ReviewQuestionCard
 * @phpstan-import-type ReviewQuestionFile from ReviewQuestionCard
 * @phpstan-import-type ReviewQuestionDraft from ReviewQuestionCard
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
     * @param  list<string>  $missing  filled with the names of referenced files that are not shared
     * @return list<string> the ids of the new steps
     *
     * @throws ThreadActionRefused
     */
    public function ask(Thread $thread, ?TaskRun $run, array $steps, array &$missing = []): array
    {
        if ($steps === []) {
            throw self::refused('Give at least one step.');
        }

        $files = $this->sharedFiles($thread, $run, $steps);

        $added = DB::transaction(function () use ($thread, $run, $steps, $files, &$missing): array {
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
                $step = $this->step(is_array($input) ? $input : [], 's' . (count($existing) + 1), $version, $files, $missing);
                $existing[] = $step;
                $added[] = $step['id'];
            }

            $card->forceFill(['steps' => $existing, 'version' => $isNew ? 1 : $version, 'task_run_id' => $run->id ?? $card->task_run_id])->save();
            ThreadPageRevision::bump($thread->id);

            return $added;
        });

        $missing = array_values(array_unique($missing));

        return $added;
    }

    /**
     * Pulls the files the steps reference from the sandbox, then looks them up by name. A failed pull only leaves
     * the files out; they are named in the tool's answer.
     *
     * @param  array<int, mixed>  $steps
     * @return Collection<string, Artifact>
     */
    private function sharedFiles(Thread $thread, ?TaskRun $run, array $steps): Collection
    {
        $names = [];

        foreach ($steps as $step) {
            foreach ([(string) ($step['question'] ?? ''), ...array_map(fn (mixed $option): string => is_array($option) ? (string) ($option['preview'] ?? '') : '', (array) ($step['options'] ?? []))] as $markdown) {
                array_push($names, ...array_column(QuestionAttachments::references($markdown), 'name'));
            }
        }

        $names = array_values(array_unique($names));
        $task = $thread->pullRequestTask();

        if ($names === [] || $task === null) {
            return collect();
        }

        try {
            app(ThreadArtifacts::class)->collectShared($thread, $names, $run);
        } catch (Throwable $exception) {
            report($exception);
        }

        return ThreadQuestionData::sharedFiles($task, $names);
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
     * The items the thread's open questions wait for an answer on. A question about a finding that is fixed, withdrawn or
     * answered with "don't fix" waits for nobody.
     *
     * @return list<string>
     */
    public static function waitingItemKeys(int $threadId): array
    {
        return self::waitingItemKeysOfEach([$threadId])[$threadId];
    }

    /**
     * {@see waitingItemKeys()} of several threads, read with the same few queries as one.
     *
     * @param  list<int>  $threadIds
     * @return array<int, list<string>> by thread id
     */
    public static function waitingItemKeysOfEach(array $threadIds): array
    {
        $keysByThread = array_fill_keys($threadIds, []);

        foreach (ReviewQuestionCard::query()->whereIn('thread_id', $threadIds)->where('state', 'open')->get() as $card) {
            foreach ($card->currentSteps() as $step) {
                $key = self::itemKeyOf($step);

                if ($key !== null && ($step['sentAt'] ?? null) === null) {
                    $keysByThread[$card->thread_id][] = $key;
                }
            }
        }

        $findingIds = array_map(fn (string $key): int => (int) Str::after($key, 'finding:'), array_filter(array_merge(...array_values($keysByThread)), fn (string $key): bool => str_starts_with($key, 'finding:')));
        $closed = $findingIds === [] ? [] : PrReviewFinding::query()->whereIn('id', $findingIds)->whereIn('resolution_status', PrReviewFinding::CLOSED_STATUSES)->pluck('id')->map(fn (int $id): string => "finding:{$id}")->all();

        return array_map(fn (array $keys): array => array_values(array_unique(array_diff($keys, $closed))), $keysByThread);
    }

    /**
     * @param  array<string, mixed>  $step
     */
    public static function itemKeyOf(array $step): ?string
    {
        return $step['itemKey'] ?? (($step['findingId'] ?? null) === null ? null : "finding:{$step['findingId']}");
    }

    /**
     * Withdraws the questions about findings that were settled another way, such as by a fix that a review confirmed.
     */
    public function withdrawSettled(Thread $thread): int
    {
        $waiting = self::waitingItemKeys($thread->id);

        return $this->withdrawWhere($thread, fn (array $step): ?string => self::itemKeyOf($step) === null || in_array(self::itemKeyOf($step), $waiting, true) ? null : 'The finding is settled.');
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

                if (($step['sentAt'] ?? null) !== null) {
                    throw self::refused('That question was already sent.');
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

            if ($card->state !== 'open' || $step === null || ($step['sentAt'] ?? null) !== null) {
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
     * Sends the person's draft of the named steps (every answered step when null) into the thread: into the running
     * turn, or as the start of the next one. Steps without an answer stay open and are not mentioned. A sent step is
     * locked. The card is `sent` when no step is left. The person must have seen the card's current version, so a step
     * Yak added a moment ago is never sent unseen.
     *
     * @param  list<string>|null  $stepIds
     *
     * @throws ThreadActionRefused
     */
    public function send(Thread $thread, ReviewQuestionCard $card, User $person, int $seenVersion, ?array $stepIds = null): void
    {
        $before = [];
        $sentIds = [];
        $card = DB::transaction(function () use ($card, $seenVersion, $person, $stepIds, &$before, &$sentIds): ReviewQuestionCard {
            $card = ReviewQuestionCard::query()->lockForUpdate()->findOrFail($card->id);

            if ($card->state !== 'open') {
                throw self::refused('These answers were already sent.');
            }

            if ($card->version !== $seenVersion) {
                throw self::refused('Yak changed the questions. Look at the new ones, then send.');
            }

            $unsent = array_column(array_filter($card->steps, fn (array $step): bool => $step['removedReason'] === null && ($step['sentAt'] ?? null) === null), null, 'id');
            $named = $stepIds === null ? $unsent : array_intersect_key($unsent, array_flip($stepIds));
            $before = $card->drafts[(string) $person->id] ?? [];
            $card = $this->answer($card, $person, array_intersect_key($before, $named));
            $sentIds = array_column(array_filter($card->steps, fn (array $step): bool => isset($named[$step['id']]) && $step['answer'] !== null), 'id');

            if ($sentIds === []) {
                throw self::refused($unsent === [] ? 'These answers were already sent.' : 'Pick an answer first.');
            }

            $steps = $card->steps;

            foreach ($steps as $index => $step) {
                if (in_array($step['id'], $sentIds, true)) {
                    $steps[$index]['sentAt'] = now()->toIso8601String();
                }
            }

            $isDone = array_diff(array_keys($unsent), $sentIds) === [];
            $card->forceFill(['steps' => $steps, ...($isDone ? ['state' => 'sent', 'sent_at' => now(), 'sent_by_user_id' => $person->id] : [])])->save();

            return $card;
        });

        // A fix turn runs with Yak's own GitHub rights, so an answer in a person's own words never joins it: it goes as
        // that person's message, like the answer an address turn of a person waits for and one in a thread without a
        // pull request. A picked option is stored, and the next fix turn delivers it.
        $hasOwnWords = collect($card->steps)->contains(fn (array $step): bool => in_array($step['id'], $sentIds, true) && filled($step['answer']['other'] ?? null));

        // An answer lifts the stop of its own pull request only; a question that names none counts for all.
        $numbers = array_column(array_filter($card->steps, fn (array $step): bool => in_array($step['id'], $sentIds, true)), 'pr');
        $urls = $this->openPullRequestUrls($thread, in_array(null, $numbers, true) ? null : $numbers);
        $isMessage = $hasOwnWords || $this->isWaitedFor($thread) || $this->openPullRequestUrls($thread) === [];

        if ($isMessage) {
            try {
                $this->deliverAsMessage($thread, $person, $card, $sentIds);
            } catch (Throwable $exception) {
                $this->unsend($card, $person, $sentIds, $before);

                throw $exception;
            }
        }

        foreach ($urls as $url) {
            app(ReviewLoop::class)->personActed($url, advances: ! $isMessage, restartsCount: true);
        }

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * The sent answers no fix turn has taken yet, as the text of the turn's prompt and as the card the conversation
     * shows, with where to mark them delivered once the turn has started. Null when there are none. An answer in a
     * person's own words is never among them.
     *
     * @return array{text: string, answeredQuestions: array<string, mixed>, delivered: array<int, list<string>>}|null
     */
    public function undelivered(Thread $thread, ?int $pullRequestNumber = null): ?array
    {
        $steps = [];
        $delivered = [];

        foreach ($this->sentCards($thread) as $card) {
            foreach ($card->currentSteps() as $step) {
                if (($step['sentAt'] ?? null) !== null && ($step['deliveredAt'] ?? null) === null && blank($step['answer']['other'] ?? null) && ($pullRequestNumber === null || $step['pr'] === null || $step['pr'] === $pullRequestNumber)) {
                    $steps[] = $step;
                    $delivered[$card->id][] = $step['id'];
                }
            }
        }

        return $steps === [] ? null : ['text' => $this->textForClaude($steps, $this->stillOpen($thread)), 'answeredQuestions' => $this->answeredCard($steps), 'delivered' => $delivered];
    }

    public function hasUndelivered(Thread $thread, int $pullRequestNumber): bool
    {
        return $this->undelivered($thread, $pullRequestNumber) !== null;
    }

    /**
     * Marks answers delivered once the turn that carries them has started, so a failed start loses nothing.
     *
     * @param  array<int, list<string>>  $delivered  step ids by card id
     */
    public function markDelivered(Thread $thread, array $delivered): void
    {
        DB::transaction(function () use ($delivered): void {
            foreach (ReviewQuestionCard::query()->whereIn('id', array_keys($delivered))->lockForUpdate()->get() as $card) {
                $steps = $card->steps;

                foreach ($steps as $index => $step) {
                    if (in_array($step['id'], $delivered[$card->id], true)) {
                        $steps[$index]['deliveredAt'] = now()->toIso8601String();
                    }
                }

                $card->forceFill(['steps' => $steps])->save();
            }
        });
    }

    /**
     * @return Collection<int, ReviewQuestionCard>
     */
    private function sentCards(Thread $thread): Collection
    {
        return ReviewQuestionCard::query()->where('thread_id', $thread->id)->whereIn('state', ['open', 'sent'])->orderBy('id')->get();
    }

    private function stillOpen(Thread $thread): int
    {
        $card = $this->open($thread);

        return $card === null ? 0 : count(array_filter($card->currentSteps(), fn (array $step): bool => ($step['sentAt'] ?? null) === null));
    }

    /**
     * @param  list<ReviewQuestionStep>  $steps
     * @return array<string, mixed>
     */
    private function answeredCard(array $steps): array
    {
        return ThreadBuilder::answeredQuestions([
            'questions' => array_map(fn (array $step): array => ['id' => $step['id'], 'header' => $this->label($step), 'question' => $step['question'], 'options' => $step['options']], $steps),
            'answers' => array_column(array_map(fn (array $step): array => ['id' => $step['id'], 'choices' => $step['answer']['choices'] ?? [], 'other' => $step['answer']['other'] ?? null], $steps), null, 'id'),
        ]);
    }

    /**
     * Whether the running turn is an address turn a person started: its agent waits for the answers.
     */
    private function isWaitedFor(Thread $thread): bool
    {
        $run = app(ReviewAddressFlow::class)->runningAddressTurn($thread);

        return $run !== null && ! ReviewLoop::isFixTurn($run);
    }

    /**
     * @param  list<int>|null  $numbers  only these pull requests, or all of them
     * @return list<string>
     */
    private function openPullRequestUrls(Thread $thread, ?array $numbers = null): array
    {
        return array_values(array_map(strval(...), ThreadRepository::query()->where('thread_id', $thread->id)->whereNotNull('pull_request_url')
            ->where('role', '!=', RepositoryRole::Context->value)->where('pull_request_state', 'open')
            ->when($numbers !== null, fn ($rows) => $rows->whereIn('pull_request_number', $numbers ?? []))->pluck('pull_request_url')->all()));
    }

    /**
     * @param  list<string>  $sentIds
     *
     * @throws ThreadActionRefused
     */
    private function deliverAsMessage(Thread $thread, User $person, ReviewQuestionCard $card, array $sentIds): void
    {
        $sent = array_values(array_filter($card->currentSteps(), fn (array $step): bool => in_array($step['id'], $sentIds, true)));
        $open = count(array_filter($card->currentSteps(), fn (array $step): bool => ($step['sentAt'] ?? null) === null));

        app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput(
            $this->textForClaude($sent, $open),
            null,
            null,
            null,
            MessageDelivery::Steer,
            null,
            answeredQuestions: $this->answeredCard($sent),
        ));

        $this->markDelivered($thread, [$card->id => $sentIds]);
    }

    /**
     * Puts steps back to unsent with the person's draft, touching no other step, so a send of another person that ran
     * meanwhile stays.
     *
     * @param  list<string>  $stepIds
     * @param  array<string, ReviewQuestionDraft>  $drafts  the person's drafts before the send
     */
    private function unsend(ReviewQuestionCard $card, User $person, array $stepIds, array $drafts): void
    {
        DB::transaction(function () use ($card, $person, $stepIds, $drafts): void {
            $card = ReviewQuestionCard::query()->lockForUpdate()->findOrFail($card->id);
            $steps = $card->steps;

            foreach ($steps as $index => $step) {
                if (in_array($step['id'], $stepIds, true)) {
                    $steps[$index]['answer'] = null;
                    $steps[$index]['sentAt'] = null;
                }
            }

            $all = $card->drafts ?? [];
            $all[(string) $person->id] = [...($all[(string) $person->id] ?? []), ...array_intersect_key($drafts, array_flip($stepIds))];
            $card->forceFill(['steps' => $steps, 'drafts' => $all, 'state' => 'open', 'sent_at' => null, 'sent_by_user_id' => null])->save();
        });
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
     * @param  list<ReviewQuestionStep>  $steps  the answered steps being sent
     * @param  int  $stillOpen  how many steps wait for an answer
     */
    public function textForClaude(array $steps, int $stillOpen = 0): string
    {
        $lines = ['Answers to your questions about the findings. Act on them now.' . ($stillOpen === 0 ? '' : " {$stillOpen} more " . ($stillOpen === 1 ? 'question stays' : 'questions stay') . ' open; their answers arrive later. Leave those items as they are.')];

        foreach ($steps as $step) {
            $answer = $step['answer'];
            $chosen = $answer === null ? '' : implode('; ', array_filter([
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
                $reason = $step['removedReason'] === null && ($step['sentAt'] ?? null) === null ? $reasonFor($step) : null;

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
     * @param  Collection<string, Artifact>  $files
     * @param  list<string>  $missing
     * @return ReviewQuestionStep
     *
     * @throws ThreadActionRefused
     */
    private function step(array $input, string $id, int $version, Collection $files, array &$missing): array
    {
        $header = trim((string) ($input['header'] ?? ''));
        $questionText = (string) ($input['question'] ?? '');
        $attachments = $this->attachments($questionText, $files, $missing);
        $question = QuestionAttachments::strip($questionText);
        $options = array_values(array_filter((array) ($input['options'] ?? []), is_array(...)));

        if ($header === '' || $question === '' || count($options) < 2 || count($options) > 4) {
            throw self::refused('Each step needs a header, a question and 2 to 4 options.');
        }

        $options = array_map(function (array $option) use ($files, &$missing): array {
            return [
                'label' => Str::limit(trim((string) ($option['label'] ?? '')), 80, ''),
                'example' => Str::limit(trim((string) ($option['example'] ?? '')), 120),
                'description' => Str::limit(trim((string) ($option['description'] ?? '')), 300),
                'recommended' => ($option['recommended'] ?? false) === true,
                'preview' => ($preview = Str::limit(QuestionAttachments::strip((string) ($option['preview'] ?? '')), 600)) === '' ? null : $preview,
                'attachments' => $this->attachments((string) ($option['preview'] ?? ''), $files, $missing),
            ];
        }, $options);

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
            'attachments' => $attachments,
            'addedInVersion' => $version,
            'removedReason' => null,
            'answer' => null,
        ];
    }

    /**
     * The shared files a text references, by the artifact they are now, so a later file of the same name changes
     * nothing. A reference to a file that is not shared is added to `$missing`.
     *
     * @param  Collection<string, Artifact>  $files
     * @param  list<string>  $missing
     * @return list<ReviewQuestionFile>
     */
    private function attachments(string $markdown, Collection $files, array &$missing): array
    {
        $attachments = [];

        foreach (QuestionAttachments::references($markdown) as $reference) {
            $file = $files->get($reference['name']);

            if ($file === null) {
                $missing[] = $reference['name'];

                continue;
            }

            $attachments[] = ['artifactId' => (string) $file->public_id, 'caption' => $reference['alt'] !== '' ? $reference['alt'] : $file->filename];
        }

        return $attachments;
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }
}
