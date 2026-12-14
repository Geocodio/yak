<?php

namespace App\Services\Teleport;

use App\Models\HeldThreadEvent;
use App\Models\Thread;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackResultBatcher;
use Illuminate\Database\Eloquent\Collection;

/**
 * Turns the events held while a device owned a thread into the first message after teleport up.
 */
class HeldEventDelivery
{
    /**
     * The text of the first message, or null when nothing was held.
     */
    public function firstMessageFor(Thread $thread): ?string
    {
        $events = $this->undelivered($thread);

        if ($events->isEmpty()) {
            return null;
        }

        $lines = $events->map(fn (HeldThreadEvent $event): string => trim("- {$event->kind->value}: {$event->title}. {$this->summaryOf($event, $thread)} {$event->pull_request_url}"));

        return "While you were away on your computer, these events arrived:\n" . $lines->implode("\n");
    }

    /**
     * A question held for the root comes from a child agent; it is framed as such, and marked when the child has limits and the root has none. A child that is gone counts as limited.
     */
    private function summaryOf(HeldThreadEvent $event, Thread $thread): string
    {
        if (! isset($event->payload['child_thread_id'])) {
            return (string) $event->summary;
        }

        $child = Thread::query()->withoutGlobalScopes()->find((int) $event->payload['child_thread_id']);
        $text = (string) $event->summary;

        if ($child === null) {
            $text .= $thread->hasPublicRepoLimits() ? '' : "\n\n" . StackResultBatcher::PUBLIC_RESULT_SENTENCE;
        } else {
            $text = StackResultBatcher::marked($child, $thread, $text);
        }

        return StackMessenger::frame($child, $text);
    }

    public function markDelivered(Thread $thread): int
    {
        return HeldThreadEvent::query()->where('thread_id', $thread->id)->whereNull('delivered_at')->update(['delivered_at' => now()]);
    }

    /**
     * @return Collection<int, HeldThreadEvent>
     */
    private function undelivered(Thread $thread): Collection
    {
        return HeldThreadEvent::query()->where('thread_id', $thread->id)->whereNull('delivered_at')->orderBy('id')->get();
    }
}
