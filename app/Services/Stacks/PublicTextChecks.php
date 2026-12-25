<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Jobs\DeliverPublicTextsJob;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Teleport\ThreadOwnership;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends the texts for public sub-threads that a worker of the previous release left waiting for a person. Nothing
 * waits for a person any more.
 *
 * shortcut: it lives for one release, remove it with DeliverPublicTextsJob, PublicTextCheck and its table in the next one.
 */
class PublicTextChecks
{
    /**
     * A worker of the previous release starts a public sub-thread only when its brief is stored as sent.
     */
    public function recordSentBrief(Thread $from, Thread $to, string $brief): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $to->title)) . "\n\n" . $brief;

        PublicTextCheck::query()->create([
            'root_thread_id' => $to->rootThread()->id,
            'from_thread_id' => $from->id,
            'to_thread_id' => $to->id,
            'kind' => PublicTextCheckKind::Brief,
            'text' => $text,
            'sent_text' => $text,
            'state' => PublicTextCheckState::Sent,
            'decided_at' => now(),
            'delivered_at' => now(),
        ]);
    }

    /** Queues a delivery for each open sub-thread with a text that did not arrive. */
    public function queuePending(): void
    {
        $this->pending()->distinct()->pluck('to_thread_id')->each(fn (int $childId) => DeliverPublicTextsJob::dispatch($childId));
    }

    /** Delivers the texts of one sub-thread in the order they were written. A text that cannot go now waits for the next sweep. */
    public function deliverPending(int $childId): void
    {
        foreach ($this->pending()->where('to_thread_id', $childId)->orderBy('id')->get() as $check) {
            $child = Thread::query()->withoutGlobalScopes()->findOrFail($childId);

            if (! $this->canTake($child, $check) || ! $this->claim($check)) {
                continue;
            }

            try {
                $isDelivered = $this->deliver($check->refresh(), $child);
            } catch (Throwable $exception) {
                report($exception);
                $isDelivered = false;
            }

            $isDelivered || $check->forceFill(['delivered_at' => null])->save();
        }
    }

    /**
     * A text that a person sent a moment ago is left to the request that sent it.
     *
     * @return Builder<PublicTextCheck>
     */
    private function pending(): Builder
    {
        return PublicTextCheck::query()
            ->whereNull('delivered_at')
            ->where(fn (Builder $query) => $query->where('state', PublicTextCheckState::Waiting)
                ->orWhere(fn (Builder $sent) => $sent->where('state', PublicTextCheckState::Sent)->where('decided_at', '<=', now()->subMinute())))
            ->whereHas('to', fn (Builder $threads) => $threads->where('status', ThreadStatus::Open));
    }

    /** Marks the text as sent and delivered in one write, so neither a second worker nor a late press on the old page sends it again. */
    private function claim(PublicTextCheck $check): bool
    {
        return PublicTextCheck::query()->whereKey($check->id)->where('state', $check->state)->whereNull('delivered_at')
            ->update(['state' => PublicTextCheckState::Sent, 'sent_text' => DB::raw('coalesce(sent_text, text)'), 'decided_at' => $check->decided_at ?? now(), 'delivered_at' => now()]) === 1;
    }

    /** Work that a person stopped after the text was written stays stopped. */
    private function canTake(Thread $child, PublicTextCheck $check): bool
    {
        return ! $this->isStoppedSince($child, $check->decided_at ?? $check->created_at)
            && ! StepHold::gateClosedFor($child->id)
            && app(ThreadOwnership::class)->yakMayRunTurns($child)
            && ($check->kind !== PublicTextCheckKind::Rerun || $child->blocked_reason === null);
    }

    private function isStoppedSince(Thread $child, CarbonInterface $moment): bool
    {
        $lastRun = $child->runs()->latest('id')->first();

        return $child->rootThread()->stack_stopped_at !== null
            || ($child->queue_paused_at !== null && $child->queue_paused_at->gte($moment))
            || ($lastRun !== null && $lastRun->turn_state !== TurnState::Completed && $lastRun->finished_at?->gte($moment) === true);
    }

    /** Whether the text arrived, or has no place to go any more. */
    private function deliver(PublicTextCheck $check, Thread $child): bool
    {
        $person = User::query()->find($check->decided_by_user_id);
        $from = Thread::query()->withoutGlobalScopes()->findOrFail($check->from_thread_id);
        $text = (string) $check->sent_text;

        switch ($check->kind) {
            case PublicTextCheckKind::Brief:
                app(ChildSpawner::class)->requestStart($child);

                return true;
            case PublicTextCheckKind::Message:
                app(StackMessenger::class)->carry($from, $child, $text, StackThreadMessageKind::Message, $person);

                return true;
            case PublicTextCheckKind::Rerun:
                return app(StackActions::class)->rerun($child, null, errorText: $text, speaker: TurnSpeaker::betweenThreads($person));
            case PublicTextCheckKind::Answer:
                $this->answer($check, $child, $text, $person);

                return true;
        }
    }

    /**
     * The sent text takes the place of the first free text of the answer, else of the note. Questions that were
     * answered or expired since take no answer.
     */
    private function answer(PublicTextCheck $check, Thread $child, string $text, ?User $person): void
    {
        $held = $check->answers ?? ['answers' => [], 'note' => null];
        $isPlaced = false;
        $answers = [];

        foreach ($held['answers'] as $id => $answer) {
            if ($answer['other'] !== null) {
                $answer['other'] = $isPlaced ? null : $text;
                $isPlaced = true;
            }

            if ($answer['choices'] !== [] || $answer['other'] !== null) {
                $answers[$id] = $answer;
            }
        }

        $task = $child->headTask();
        $task === null || app(ClarificationAnswerSubmitter::class)->submit($task, $answers, $isPlaced ? null : $text, $person->name ?? 'Yak', PendingSteeringMessage::AGENT_SOURCE, $person);
    }
}
