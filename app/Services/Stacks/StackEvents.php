<?php

namespace App\Services\Stacks;

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Services\Threads\ThreadEventPublisher;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores the `stack.message` events of a stack on its main thread: one line for each brief, message, question,
 * answer, result or failure that travels between the main thread and a sub-thread.
 */
class StackEvents
{
    private const TEXT_LIMIT = 300;

    public function __construct(private readonly ThreadEventPublisher $events) {}

    /**
     * @param  array{threadId: string, name: string, direction: 'sent'|'received', kind: 'brief'|'message'|'question'|'answer'|'result'|'failure', text: string, at: string, seconds: ?int}  $event
     */
    public function record(Thread $root, array $event): void
    {
        $sub = Thread::query()->withoutGlobalScopes()->where('public_id', $event['threadId'])->first();

        // A private sub-thread of a team thread would show its text to people who cannot open it.
        if ($sub !== null && $sub->visibility === ThreadVisibility::Private && $root->visibility !== ThreadVisibility::Private) {
            return;
        }

        $event['text'] = Str::limit(SecretRedactor::redact($event['text']), self::TEXT_LIMIT, '...');

        try {
            $this->events->append($root->id, 'stack.message', $event);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Records the line for a row that moved between `$from` and `$to`, as the main thread sees it.
     *
     * @param  'brief'|'message'|'question'|'answer'|'result'|'failure'  $kind
     */
    public function recordBetween(Thread $from, Thread $to, string $kind, string $text, ?int $seconds = null): void
    {
        $root = $from->rootThread();
        $sentByRoot = $from->id === $root->id;
        $sub = $sentByRoot ? $to : $from;

        $this->record($root, [
            'threadId' => $sub->public_id,
            'name' => $sub->name,
            'direction' => $sentByRoot ? 'sent' : 'received',
            'kind' => $kind,
            // A line between two sub-threads names the one it went to.
            'text' => $sentByRoot || $to->id === $root->id ? $text : "To {$to->name}: {$text}",
            'at' => now()->toIso8601String(),
            'seconds' => $seconds,
        ]);
    }
}
