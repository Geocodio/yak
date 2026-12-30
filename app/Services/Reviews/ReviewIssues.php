<?php

namespace App\Services\Reviews;

use App\Channels\Linear\LinearIssueClient;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadAccess;

/**
 * The Linear issues a pull request works on: the ones linked to the thread that holds it, the ones Linear has it attached
 * to, and the ones its title, branch or description names.
 */
final class ReviewIssues
{
    private const FRESH_SECONDS = 300;

    /** A description can name many tickets; more tabs than this help nobody. */
    private const MAX_ISSUES = 5;

    public function __construct(private readonly LinearTickets $tickets, private readonly ThreadAccess $access) {}

    /**
     * @param  array{title: string, headBranch: string, body: string, url: string}|null  $pull  null while GitHub has not answered
     * @return array{canLink: bool, state: 'loading'|'ready'|'refreshing'|'unreachable', items: list<array{identifier: string, origin: 'thread'|'text'|'linear', state: string, data: mixed}>}
     */
    public function for(User $viewer, Repository $repository, int $number, ?array $pull, bool $isRetry = false): array
    {
        $connection = LinearOauthConnection::active();

        if ($connection === null || ! $this->tickets->isOpenTo($viewer)) {
            return ['canLink' => false, 'state' => 'ready', 'items' => []];
        }

        if ($pull === null) {
            return ['canLink' => true, 'state' => 'loading', 'items' => []];
        }

        $url = $pull['url'];
        $named = self::named($pull);
        $key = self::key($repository, $number, $named);
        $audience = RemoteAudience::forUser($viewer, ['issues']);
        $fetch = static fn (): array => app(LinearIssueClient::class)->ticketsOfPullRequestOrFail($url, $named);
        $found = RemoteRead::read($key, self::FRESH_SECONDS, $fetch, $audience);

        if ($isRetry && $found['state'] === 'unreachable') {
            RemoteRead::retry($key, $found);
            $found = RemoteRead::read($key, self::FRESH_SECONDS, $fetch, $audience);
        }

        $linked = $this->ofThreads($viewer, $repository, $number);
        $identifiers = array_slice(array_values(array_unique([...$linked, ...$found['data'] ?? []])), 0, self::MAX_ISSUES);
        $items = [];
        $isLoading = false;

        foreach ($identifiers as $identifier) {
            $read = $this->tickets->readForReview($viewer, $identifier, $isRetry);

            // Gone, or of a team this person is not in: the page then shows nothing of it.
            if ($read === null || ($read['data'] === null && $read['state'] === 'ready')) {
                continue;
            }

            // Until Linear says who can see it, only a name that the pull request itself says may show.
            if ($read['data'] !== null || in_array($identifier, $named, true)) {
                // Only a link that Linear alone holds goes away when the pull request is taken off the issue.
                $origin = match (true) {
                    in_array($identifier, $named, true) => 'text',
                    in_array($identifier, $linked, true) => 'thread',
                    default => 'linear',
                };
                $items[] = ['identifier' => $identifier, 'origin' => $origin, 'state' => $read['state'], 'data' => $read['data']];
            } else {
                $isLoading = $isLoading || $read['state'] !== 'unreachable';
            }
        }

        return ['canLink' => true, 'state' => $isLoading ? 'loading' : $found['state'], 'items' => $items];
    }

    /**
     * Makes the next read of the page ask Linear again, after a person linked an issue.
     *
     * @param  array{title: string, headBranch: string, body: string}  $pull
     */
    public static function forget(Repository $repository, int $number, array $pull): void
    {
        RemoteRead::invalidate(self::key($repository, $number, self::named($pull)));
    }

    /**
     * Takes an issue off the page at once, after a person unlinked it. The next read asks Linear again.
     *
     * @param  array{title: string, headBranch: string, body: string}  $pull
     */
    public static function drop(Repository $repository, int $number, array $pull, string $identifier): void
    {
        $key = self::key($repository, $number, self::named($pull));
        $found = RemoteRead::lastGood($key);

        if (is_array($found)) {
            RemoteRead::put($key, array_values(array_diff($found, [$identifier])));
        }

        RemoteRead::invalidate($key);
    }

    /**
     * The issues linked to the threads that hold the pull request. With `$isForQuestion` a private thread adds them only for its owner.
     *
     * @return list<string>
     */
    public function ofThreads(User $viewer, Repository $repository, int $number, bool $isForQuestion = false): array
    {
        $threadIds = ThreadRepository::query()->where('repo', $repository->slug)->where('pull_request_number', $number)->pluck('thread_id');
        $rootIds = Thread::query()->visibleTo($viewer)->whereIn('id', $threadIds)->get()->reject(fn (Thread $thread): bool => $isForQuestion && $thread->isPrivate() && ! $this->access->isOwner($viewer, $thread))->map(fn (Thread $thread): int => $thread->root_thread_id ?? $thread->id);

        return array_values(ThreadLinearIssue::query()->whereIn('thread_id', $rootIds)->orderBy('id')->pluck('identifier')->all());
    }

    /**
     * What looks like the name of a ticket. A branch has it in lower case.
     *
     * @param  array{title: string, headBranch: string, body: string}  $pull
     * @return list<string>
     */
    public static function named(array $pull): array
    {
        preg_match_all('/(?<![A-Z0-9-])[A-Z][A-Z0-9]{1,9}-[1-9]\d{0,8}\b/', implode("\n", [$pull['title'], strtoupper(str_replace('/', "\n", $pull['headBranch'])), $pull['body']]), $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * @param  list<string>  $named
     */
    private static function key(Repository $repository, int $number, array $named): string
    {
        return "review-issues:{$repository->id}:{$number}:" . sha1(implode(',', $named));
    }
}
