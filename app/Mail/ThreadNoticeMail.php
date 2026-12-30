<?php

namespace App\Mail;

use App\Models\HeldThreadEvent;
use App\Models\Thread;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * Every notice about a thread. The notice of a thread that read a sensitive connection only says that there is
 * something to open, whatever the notice is about.
 */
class ThreadNoticeMail extends NoticeMail
{
    private const string OWNER = 'You get this because you own this thread.';

    /**
     * @param  array<string, string>  $buttons
     * @param  array<string, string|list<array{text: string, detail: string, url?: string|null}>>  $sections
     */
    private function __construct(
        private readonly Thread $thread,
        private readonly string $tone,
        private readonly string $badge,
        private readonly string $sentence,
        private readonly array $buttons,
        private readonly array $sections = [],
        private readonly string $reason = self::OWNER,
        private readonly ?string $subjectStart = null,
    ) {}

    /**
     * @param  list<array{text: string, detail: string, url?: string|null}>  $pullRequests
     * @param  list<array{text: string, detail: string, url?: string|null}>  $withoutPullRequest
     */
    public static function ready(Thread $root, int $openCount, array $pullRequests, array $withoutPullRequest): self
    {
        return new self(
            $root,
            'ok',
            'Ready for review',
            $openCount === 1 ? '1 pull request is open and CI is green.' : "{$openCount} pull requests are open and CI is green.",
            ['Open thread in Yak' => route('threads.show', $root)],
            array_filter(['Pull requests' => $pullRequests, 'Finished without a pull request' => $withoutPullRequest]),
            'You get this because you own this thread or asked for work in it.',
        );
    }

    public static function usageLimit(Thread $root, Thread $subThread): self
    {
        return new self(
            $root,
            'warn',
            'Needs you',
            "The sub-thread \"{$subThread->shortName()}\" hit its Claude usage limit and stopped.",
            ['Open sub-thread' => route('threads.show', $subThread), 'Open main thread' => route('threads.show', $root)],
        );
    }

    public static function usageMark(Thread $root, string $threshold, int $turnCount, int $subThreadCount): self
    {
        $turns = $turnCount . ' ' . Str::plural('turn', $turnCount);
        $subThreads = $subThreadCount . ' ' . Str::plural('sub-thread', $subThreadCount);
        $isTurns = $threshold === 'turns';

        return new self(
            $root,
            'plain',
            'For your information',
            ($isTurns ? "This thread and its sub-threads have run {$turns}." : "This thread has started {$subThreads}.") . " Yak keeps working; you don't have to do anything.",
            ['Open thread in Yak' => route('threads.show', $root)],
            ['So far' => [$isTurns
                ? ['text' => $turns, 'detail' => "In the main thread and {$subThreads}"]
                : ['text' => $subThreads, 'detail' => "{$turns} in total"]]],
            subjectStart: ($isTurns ? $turns : $subThreads) . ' so far',
        );
    }

    public static function heldEvent(Thread $thread, HeldThreadEvent $event): self
    {
        return new self(
            $thread,
            'warn',
            'Waiting on your computer',
            'This thread is on your computer, so Yak did not act on this. Open it there, or teleport it back to Yak.',
            array_filter(['Open thread in Yak' => route('threads.show', $thread), 'Open pull request' => $event->pull_request_url]),
            [$event->title => filled($event->summary) ? $event->summary : 'No details.'],
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->hidesContent()
            ? 'A private thread needs you'
            : ($this->subjectStart ?? $this->badge) . ": {$this->thread->title}");
    }

    private function hidesContent(): bool
    {
        return app(ThreadNotificationGuard::class)->hidesContent($this->thread);
    }

    protected function notice(): array
    {
        if ($this->hidesContent()) {
            return [
                'tone' => 'warn',
                'badge' => 'Needs you',
                'title' => 'A private thread needs you',
                'sentence' => 'Open Yak to see what happened. This thread read sensitive data, so its emails do not show the title or the content.',
                'buttons' => ['Open thread in Yak' => route('threads.show', $this->thread)],
                'footer' => self::OWNER,
            ];
        }

        return [
            'tone' => $this->tone,
            'badge' => $this->badge,
            'title' => $this->thread->title,
            'sentence' => $this->sentence,
            'buttons' => $this->buttons,
            'sections' => $this->sections,
            'footer' => $this->reason,
        ];
    }
}
