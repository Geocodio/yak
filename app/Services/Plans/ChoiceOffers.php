<?php

namespace App\Services\Plans;

use App\Enums\DecisionState;
use App\Exceptions\StackRuleViolation;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Services\Devices\ShortLockWait;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Decisions\DecisionText;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\ThreadTurns;

/**
 * Two pages that Yak offers a person to choose from. It uses the variants view of a decision, also for one person:
 * nothing is held and the queue is not paused, the pick comes back as that person's message.
 *
 * @phpstan-import-type ChoiceOptions from ThreadDecision
 */
class ChoiceOffers
{
    public const string OFFERED = 'Offered. The person picks in the thread, and the pick arrives as their message. Say that you offered it and end your turn.';

    public function __construct(
        private readonly ThreadDecisions $decisions,
        private readonly ActiveRequester $requester,
    ) {}

    /**
     * The offered pages that Yak has not collected from the sandbox.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     *
     * @throws StackRuleViolation with the sentence that tells Claude what to change
     */
    public function missingFiles(Thread $thread, array $input): array
    {
        $options = $this->options($input);

        return array_values(array_filter([$options['a']['path'], $options['b']['path']], fn (string $path): bool => ! $this->hasSharedFile($thread, $path)));
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws StackRuleViolation with the sentence that tells Claude what to change
     */
    public function offer(Thread $thread, array $input): ThreadDecision
    {
        $options = $this->options($input);

        $missing = $this->missingFiles($thread, $input);

        if ($missing !== []) {
            throw new StackRuleViolation('Not found in .yak-artifacts/shared/: ' . implode(', ', $missing) . '. Save both pages there, then offer the choice.');
        }

        $requester = $this->requester->for($thread);
        $name = $requester->name ?? 'Yak';
        $first = Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->select('id'))->where('filename', $options['a']['path'])->latest('id')->first();

        $decision = ShortLockWait::threadTransaction(function () use ($thread, $options, $requester, $name, $first): ThreadDecision {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            $open = ThreadDecision::query()->where('thread_id', $locked->id)->where('kind', 'choice')->where('state', DecisionState::Variants)->first();

            if ($open !== null) {
                // The same offer again, as after a restart of the runner, is the offer that stands.
                if ($open->choice_options === $options) {
                    return $open;
                }

                throw new StackRuleViolation('A choice is open already. Wait for the person to pick before you offer another.');
            }

            $decision = ThreadDecision::query()->create([
                'thread_id' => $locked->id,
                'kind' => 'choice',
                'choice_options' => $options,
                'raised_by_user_id' => $requester?->id,
                'raised_by_name' => $name,
                'task_run_id' => ThreadTurns::activeTurn($locked)?->id,
                'first_user_id' => $requester?->id,
                'first_name' => $name,
                'first_text' => $options['a']['title'],
                'second_name' => $name,
                'second_text' => $options['b']['title'],
                'reason' => DecisionText::reasonLine($options['question']),
                'output_kind' => 'shared_file',
                'artifact_id' => $first?->id,
                'state' => DecisionState::Variants,
            ]);

            $this->decisions->record($locked, $decision);

            return $decision;
        });

        $this->decisions->publish();

        return $decision;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return ChoiceOptions
     *
     * @throws StackRuleViolation
     */
    private function options(array $input): array
    {
        $question = trim((string) ($input['question'] ?? ''));
        $sides = [];

        foreach (['first' => 'a', 'second' => 'b'] as $key => $side) {
            $entry = is_array($input[$key] ?? null) ? $input[$key] : [];
            $title = trim((string) ($entry['title'] ?? ''));
            // A shared file is known by its name alone; the folder in front of it is optional.
            $path = basename(trim((string) ($entry['path'] ?? '')));

            if ($title === '' || $path === '') {
                throw new StackRuleViolation("offer_choice needs a question and a title and a path for both pages ({$key} is missing one).");
            }

            $sides[$side] = ['title' => mb_substr($title, 0, 120), 'path' => $path];
        }

        if ($question === '' || $sides['a']['path'] === $sides['b']['path']) {
            throw new StackRuleViolation('offer_choice needs a question and two different pages.');
        }

        return ['question' => $question, 'a' => $sides['a'], 'b' => $sides['b']];
    }

    private function hasSharedFile(Thread $thread, string $path): bool
    {
        return Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->select('id'))->where('filename', $path)->exists();
    }
}
