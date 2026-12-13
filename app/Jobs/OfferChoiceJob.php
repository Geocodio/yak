<?php

namespace App\Jobs;

use App\DataTransferObjects\YakToolResult;
use App\Exceptions\StackRuleViolation;
use App\Models\Thread;
use App\Services\Plans\ChoiceOffers;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolAnswers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Answers an offer_choice call whose pages Yak has not collected yet: Claude may offer two files in the moment it has
 * written them. It pulls both from the sandbox, then offers them or says which one is missing.
 */
class OfferChoiceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Stays inside the two minutes that the runner waits for an answer. */
    public int $timeout = 90;

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $files
     */
    public function __construct(
        public readonly int $threadId,
        public readonly string $callId,
        public readonly array $input,
        public readonly array $files,
    ) {}

    public function handle(ChoiceOffers $choices, ThreadArtifacts $artifacts, YakToolAnswers $answers): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $isWaiting = DB::table('thread_tool_calls')->where('thread_id', $this->threadId)->where('call_id', $this->callId)->whereNull('answered_at')->where('generation', $thread?->runner_generation)->exists();

        if ($thread === null || ! $isWaiting) {
            return;
        }

        rescue(fn () => $artifacts->collectShared($thread, $this->files, ThreadTurns::activeTurn($thread)));

        try {
            $choices->offer($thread, $this->input);
            $result = new YakToolResult(false, ChoiceOffers::OFFERED);
        } catch (StackRuleViolation $violation) {
            $result = new YakToolResult(true, $violation->getMessage());
        }

        $answers->answer($thread, $this->callId, $result);
    }
}
