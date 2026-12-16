<?php

namespace App\Services\Push;

use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\Threads\ThreadNotificationGuard;

/**
 * Builds what a push may say. Thread payloads go through the guard so a
 * private thread never leaks its title or body.
 */
class PushPayloadFactory
{
    public function __construct(private readonly ThreadNotificationGuard $guard) {}

    /**
     * `$fragment` is the element id the thread page scrolls to (`card-question`); it rides on the url, so the browser
     * and the app read it the same way. A `$title` that names the event itself replaces the thread's title, which a
     * private thread would hide.
     *
     * @return array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string}
     */
    public function forThread(PushEvent $event, Thread $thread, string $body, ?string $tag = null, ?string $fragment = null, ?string $title = null): array
    {
        $payload = $this->guard->pushPayload($thread, $body);

        return [
            'title' => $title ?? $payload['title'],
            'body' => $payload['body'],
            'url' => route('threads.show', $thread, false) . ($fragment === null ? '' : "#{$fragment}"),
            'tag' => $tag ?? "thread-{$thread->id}-{$event->value}",
            'event' => $event->value,
            'kind' => 'thread',
            'id' => $thread->public_id,
        ];
    }

    /**
     * An account notice carries the account name and the problem, never a thread.
     *
     * @return array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string}
     */
    public function forAccount(ClaudeAccount $account, string $problem): array
    {
        return [
            'title' => $account->name,
            'body' => $problem,
            'url' => '/settings/claude-accounts',
            'tag' => "account-{$account->id}",
            'event' => 'account',
            'kind' => 'account',
            'id' => null,
        ];
    }

    /**
     * A request to connect a repository carries the asker's name and the repository, never a thread title; its link
     * opens the form that adds the repository.
     *
     * @return array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string}
     */
    public function forRepositoryRequest(string $askerName, string $repository, string $url): array
    {
        return [
            'title' => 'Connect a repository',
            'body' => "{$askerName} asked for {$repository} to be connected to Yak.",
            'url' => $url,
            'tag' => 'repository-request-' . md5(mb_strtolower($repository)),
            'event' => 'repository_request',
            'kind' => 'account',
            'id' => null,
        ];
    }
}
