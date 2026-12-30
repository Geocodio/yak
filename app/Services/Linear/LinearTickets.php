<?php

namespace App\Services\Linear;

use App\Channels\Linear\IssueImages;
use App\Channels\Linear\LinearIssueClient;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\Enums\ConnectionKind;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadList;
use App\Support\LinearTicketListOptions;
use App\Support\Markdown;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Linear tickets a person can start a thread from: their own and the ones nobody has in their teams, each with the
 * thread that already works on it. The array shapes are the source of truth for resources/js/types/linear.ts.
 *
 * What Linear says comes from {@see RemoteRead}, so no request waits on it. The threads depend on who looks, so they
 * are added on every request.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 *
 * @phpstan-type LinearTeam array{key: string, name: string, hasCycles: bool, active: ?array{label: string, endsAt: string}, next: ?array{label: string, startsAt: string}}
 * @phpstan-type RawTicket array{id: string, identifier: string, title: string, url: string, priority: int, estimate: int|float|null, teamKey: string, stateName: string, stateType: string, stateColor: string, statePosition: float, stateProgress: float, createdAt: string, updatedAt: string, parentIdentifier: ?string, labels: list<array{name: string, color: string}>, pullRequests: list<array{number: int, title: string, url: string, state: 'open'|'draft'|'merged'|'closed'|null}>, cycleSpan: ?array{label: string, startsAt: string, endsAt: string}, projectName: ?string, cycle: 'active'|'next'|null, isMine: bool, isTeamPrivate: bool}
 * @phpstan-type RawList array{person: ?string, urlKey: string, teams: list<LinearTeam>, tickets: list<RawTicket>, cutOff: list<'mine'|'done'|'free'|'rest'>}
 * @phpstan-type TicketThread array{id: string, state: string, stateLine: ?string, ownerName: ?string}
 * @phpstan-type RelatedTicket array{identifier: string, title: string, url: string, teamKey: string, isTeamPrivate: bool, stateName: string, stateType: string, stateColor: string, stateProgress: float}
 * @phpstan-type ParentTicket array{identifier: string, title: string, url: string, teamKey: string, isTeamPrivate: bool, stateName: string, stateType: string, stateColor: string, stateProgress: float, childCount: int, doneCount: int}
 * @phpstan-type ReviewedTicket array{identifier: string, title: string, url: string, teamKey: string, isTeamPrivate: bool, stateName: string, stateType: string, stateColor: string, stateProgress: float, priority: int, estimate: int|float|null, labels: list<array{name: string, color: string}>}
 * @phpstan-type LinearTicketText array{identifier: string, title: string, url: string, description: string, assigneeName: ?string, assigneeEmail: ?string, ticket: ReviewedTicket, parent: ?ParentTicket, children: list<RelatedTicket>, relations: list<array{kind: 'blocking'|'blockedBy'|'related', ticket: RelatedTicket}>, mentions: list<RelatedTicket>, comments: list<array{author: string, body: string, createdAt: string}>}
 */
class LinearTickets
{
    /** The callout icons that Yak knows, by the name Linear writes. */
    private const array CALLOUT_ICONS = [
        'scales' => '⚖️', 'bulb' => '💡', 'warning' => '⚠️', 'information_source' => 'ℹ️', 'rocket' => '🚀', 'fire' => '🔥',
        'white_check_mark' => '✅', 'x' => '❌', 'memo' => '📝', 'pushpin' => '📌', 'question' => '❓', 'exclamation' => '❗',
        'star' => '⭐', 'eyes' => '👀', 'lock' => '🔒', 'tada' => '🎉', 'construction' => '🚧', 'bug' => '🐛',
        'rotating_light' => '🚨', 'hourglass' => '⏳', 'dart' => '🎯', 'sparkles' => '✨', 'point_right' => '👉',
        'no_entry' => '⛔', 'zap' => '⚡', 'mag' => '🔍', 'link' => '🔗', 'calendar' => '📅', 'moneybag' => '💰',
    ];

    private const LIST_FRESH_SECONDS = 120;

    private const TEXT_FRESH_SECONDS = 60;

    private const PEOPLE_FRESH_SECONDS = 600;

    /** How long a person can still start from a ticket that left their list after they picked it. */
    private const LISTED_SECONDS = 3600;

    /** How long a reviewer may load the images of the ticket their pull request works on. */
    private const REVIEW_IMAGES_SECONDS = 86_400;

    private const IMAGE_FRESH_SECONDS = 86_400;

    private const MAX_IMAGE_BYTES = 3_000_000;

    private const SHOWN_COMMENTS = 5;

    /** The description of a task is a TEXT column of 64 KB, which also holds up to 10,000 characters of the person. */
    private const MAX_QUOTE_BYTES = 20_000;

    /** Whether this person has a list of tickets at all, or the way to connect one. Calls nothing outside. */
    public function isOffered(User $viewer): bool
    {
        return LinearOauthConnection::query()->exists() || self::canConnect($viewer);
    }

    private static function canConnect(User $viewer): bool
    {
        return $viewer->is_admin && filled(config('yak.channels.linear.oauth_client_id'));
    }

    /**
     * The tickets for the start screen; null when Linear is not connected and this person cannot connect it.
     *
     * @return array{connection: 'connected'|'expired'|'none', canConnect: bool, movesTickets: bool, isPersonPicked: bool, email: string, arrangement: object, fetched: FetchedData}|null
     */
    public function read(User $viewer, bool $isRetry = false): ?array
    {
        $connection = LinearOauthConnection::active();
        $isExpired = $connection === null && LinearOauthConnection::query()->exists();
        $canConnect = self::canConnect($viewer);

        if (! $this->isOffered($viewer)) {
            return null;
        }

        $fetched = $connection === null ? ['state' => 'ready', 'data' => null, 'updatedAt' => null, 'error' => null] : $this->readList($viewer, $connection, $isRetry);

        return [
            'connection' => match (true) {
                $connection !== null => 'connected',
                $isExpired => 'expired',
                default => 'none',
            },
            'canConnect' => $canConnect,
            'movesTickets' => $connection?->move_issues_to_started_state === true,
            'isPersonPicked' => $viewer->linear_email !== null,
            'email' => $viewer->linearEmail(),
            'arrangement' => (object) ($viewer->list_arrangements[LinearTicketListOptions::LIST] ?? []),
            'fetched' => [...$fetched, 'data' => $fetched['data'] === null ? null : $this->withThreads($viewer, $fetched['data'], (string) $fetched['updatedAt'])],
        ];
    }

    /**
     * One ticket with its text, for a person whose list has it or just had it; null for any other ticket.
     *
     * @return FetchedData|null
     */
    public function readTicket(User $viewer, string $identifier, bool $isRetry = false): ?array
    {
        $connection = LinearOauthConnection::active();

        return $connection === null || ! $this->isListed($viewer, $connection, $identifier) ? null : $this->text($viewer, $connection, $identifier, $isRetry);
    }

    /**
     * The ticket a pull request works on, for its reviewer, who does not have it on their own list. A ticket of a team that
     * is not public answers like one that does not exist, unless the reviewer is in that team. While it is not known who is in the
     * team, the answer has no data and the state of that question.
     *
     * @return FetchedData|null null without Linear, and for a ticket that this person cannot see
     */
    public function readForReview(User $viewer, string $identifier, bool $isRetry = false): ?array
    {
        $connection = LinearOauthConnection::active();

        if ($connection === null) {
            return null;
        }

        $fetched = $this->text($viewer, $connection, $identifier, $isRetry, isInReview: true);
        $ticket = $fetched['data']['ticket'] ?? null;

        if ($ticket === null) {
            return [...$fetched, 'data' => null];
        }

        if ($ticket['isTeamPrivate']) {
            $list = $this->readList($viewer, $connection, $isRetry);

            if ($list['data'] === null) {
                return $list;
            }

            if (! in_array($ticket['teamKey'], array_column($list['data']['teams'], 'key'), true)) {
                return null;
            }
        }

        Cache::put(self::reviewKey($viewer, $identifier), true, self::REVIEW_IMAGES_SECONDS);

        return $fetched;
    }

    /**
     * Whether the rule of the Linear connection lets this person use it. A review reads Linear with the sign-in of Yak,
     * so the rule is checked here. Null stands for work that everybody reads: then the connection has to be open to all.
     */
    public function isOpenTo(?User $viewer): bool
    {
        return Connection::query()->where('kind', ConnectionKind::Linear)->get()->every(fn (Connection $linear): bool => app(ConnectionAccess::class)->mayUse($viewer, $linear));
    }

    /**
     * Whether this person can see an issue in Linear: every public team, and the private teams they are in. Only a job
     * calls it: it asks Linear for the teams when Yak does not have them yet.
     */
    public function canSee(User $viewer, LinearIssueSnapshot $issue): bool
    {
        $connection = LinearOauthConnection::active();

        if (! $issue->isTeamPrivate || $connection === null) {
            return ! $issue->isTeamPrivate;
        }

        $list = $this->readList($viewer, $connection)['data'] ?? rescue(fn (): array => $this->fetchListNow($viewer, $connection));

        return in_array($issue->teamKey, array_column($list['teams'] ?? [], 'key'), true);
    }

    /**
     * Whether everybody in the organization may read this issue: its team is public, as far as Yak read it, and the
     * Linear connection is open to all. False when the team is not known.
     */
    public static function isOfPublicTeam(string $identifier): bool
    {
        $connection = LinearOauthConnection::active();

        return $connection !== null && app(self::class)->isOpenTo(null) && (RemoteRead::lastGood(self::textKey($connection, $identifier))['ticket']['isTeamPrivate'] ?? true) === false;
    }

    /**
     * @return list<string>
     */
    private function ownTeams(User $viewer, LinearOauthConnection $connection): array
    {
        return array_column($this->readList($viewer, $connection)['data']['teams'] ?? [], 'key');
    }

    /**
     * @return RawList
     */
    private function fetchListNow(User $viewer, LinearOauthConnection $connection): array
    {
        $list = app(LinearIssueClient::class)->ticketsOrFail($viewer->linearEmail(), self::seesPublicTeamsOnly($viewer));
        RemoteRead::put('linear-tickets-3:' . self::listScope($viewer, $connection), $list);

        return $list;
    }

    private static function reviewKey(User $viewer, string $identifier): string
    {
        return "linear-ticket-in-review:{$viewer->id}:{$identifier}";
    }

    /**
     * @param  bool  $isInReview  adds what the ticket is, and to each block of its text the line it starts on
     * @return FetchedData
     */
    private function text(User $viewer, LinearOauthConnection $connection, string $identifier, bool $isRetry, bool $isInReview = false): array
    {
        $fetched = $this->remote(
            self::textKey($connection, $identifier),
            self::TEXT_FRESH_SECONDS,
            static fn (): ?array => app(LinearIssueClient::class)->ticketTextOrFail($identifier),
            RemoteAudience::forUser($viewer, ['linearTicket', 'issues']),
            $isRetry,
        );
        /** @var LinearTicketText|null $text */
        $text = $fetched['data'];

        if ($text === null) {
            return $fetched;
        }

        // Another person can be in a team this one is not in, and the text of a ticket is cached for both.
        $ownTeams = $this->ownTeams($viewer, $connection);
        $isVisible = fn (array $ticket): bool => ! $ticket['isTeamPrivate'] || in_array($ticket['teamKey'], $ownTeams, true);
        $mentions = array_column(array_filter($text['mentions'], $isVisible), null, 'identifier');

        return [...$fetched, 'data' => [
            'identifier' => $text['identifier'],
            ...($isInReview ? ['ticket' => $text['ticket']] : []),
            'bodyHtml' => self::html($identifier, $text['description'], $mentions, $isInReview),
            'assigneeName' => $text['assigneeName'],
            // Somebody else who has the ticket by now, also when the list still shows it as free.
            'takenBy' => $text['assigneeEmail'] !== null && ! $viewer->isInLinearAs($text['assigneeEmail']) ? $text['assigneeName'] : null,
            'parent' => $text['parent'] !== null && $isVisible($text['parent']) ? $text['parent'] : null,
            'children' => array_values(array_filter($text['children'], $isVisible)),
            'relations' => array_values(array_filter($text['relations'], fn (array $relation): bool => $isVisible($relation['ticket']))),
            'comments' => array_map(
                fn (array $comment): array => ['author' => $comment['author'], 'html' => self::html($identifier, $comment['body'], $mentions), 'createdAt' => $comment['createdAt']],
                array_slice($text['comments'], -self::SHOWN_COMMENTS),
            ),
        ]];
    }

    /**
     * An image in the text or a comment of a ticket on the list, by the name {@see html()} gave it; null for any other image.
     * The first request queues the download.
     *
     * @return FetchedData|null its data is `{base64: string, mime: string}`
     */
    public function readImage(User $viewer, string $identifier, string $name, bool $isRetry = false): ?array
    {
        $connection = LinearOauthConnection::active();

        if ($connection === null || (! Cache::has(self::reviewKey($viewer, $identifier)) && ! $this->isListed($viewer, $connection, $identifier))) {
            return null;
        }

        /** @var LinearTicketText|null $text */
        $text = RemoteRead::lastGood(self::textKey($connection, $identifier));
        $images = $text === null ? [] : app(IssueImages::class)->extract(implode("\n\n", [$text['description'], ...array_column($text['comments'], 'body')]))['images'];
        $url = collect($images)->pluck('url')->first(fn (string $url): bool => self::imageName($url) === $name);

        return $url === null ? null : $this->remote(
            "linear-ticket-image:{$connection->workspace_id}:{$name}",
            self::IMAGE_FRESH_SECONDS,
            static function () use ($url): array {
                $image = app(IssueImages::class)->download($url);

                // The cache holds the bytes as base64, because the database store takes no raw ones.
                return $image !== null && strlen($image['contents']) <= self::MAX_IMAGE_BYTES
                    ? ['base64' => base64_encode($image['contents']), 'mime' => $image['mime']]
                    : throw new RuntimeException('Linear did not send the image, or it is too large.');
            },
            RemoteAudience::forUser($viewer, ['linearTicketImage']),
            $isRetry,
        );
    }

    /**
     * The first message of a thread that starts from a ticket: which ticket it is, what the person adds, and the title
     * and text of the ticket as a quote. Other people write tickets, so every line of theirs is quoted: none of it can
     * pass for a request of the person who starts the thread. The title comes apart too, to name the thread.
     *
     * Null while the text of the ticket was never read.
     *
     * @param  int  $attachedImages  the highest number among the images the person attached, which keep their labels
     * @return array{title: string, text: string, images: list<array{reference: string, url: string, name: string}>}|null
     */
    public function startingText(User $viewer, string $identifier, string $note, int $attachedImages): ?array
    {
        $connection = LinearOauthConnection::active();

        if ($connection === null || ! $this->isListed($viewer, $connection, $identifier)) {
            return null;
        }

        /** @var LinearTicketText|null $ticket */
        $ticket = RemoteRead::lastGood(self::textKey($connection, $identifier));

        if ($ticket === null) {
            return null;
        }

        $title = Str::squish($ticket['title']);
        $quoted = trim(implode("\n\n", [
            "**{$title}**",
            ...($ticket['description'] === '' ? [] : [$ticket['description']]),
            ...array_map(fn (array $comment): string => "**{$comment['author']} commented:**\n\n{$comment['body']}", $ticket['comments']),
        ]));
        $extracted = app(IssueImages::class)->extract($quoted, $attachedImages);
        $quote = (string) preg_replace('/^/m', '> ', str_replace(["\r\n", "\r"], "\n", trim($extracted['text'])));
        $shown = mb_strcut($quote, 0, self::MAX_QUOTE_BYTES);

        return [
            'title' => $title,
            'text' => implode("\n\n", array_filter([
                "Work on Linear ticket [{$ticket['identifier']}]({$ticket['url']}).",
                trim($note),
                'The ticket says:',
                $shown,
                $shown === $quote ? '' : 'The ticket is longer. Read the rest in Linear.',
            ], fn (string $part): bool => $part !== '')),
            'images' => $extracted['images'],
        ];
    }

    /**
     * Everybody in Linear, for a person to say who they are there.
     *
     * @return FetchedData|null null when Linear is not connected
     */
    public function readPeople(User $viewer, bool $isRetry = false): ?array
    {
        $connection = LinearOauthConnection::active();

        return $connection === null ? null : $this->remote(
            "linear-people:{$connection->workspace_id}",
            self::PEOPLE_FRESH_SECONDS,
            static fn (): array => app(LinearIssueClient::class)->peopleOrFail(),
            RemoteAudience::forUser($viewer, ['linearPeople']),
            $isRetry,
        );
    }

    /**
     * @return FetchedData
     */
    private function readList(User $viewer, LinearOauthConnection $connection, bool $isRetry = false): array
    {
        $email = $viewer->linearEmail();
        $isPublicOnly = self::seesPublicTeamsOnly($viewer);

        return $this->remote(
            'linear-tickets-3:' . self::listScope($viewer, $connection),
            self::LIST_FRESH_SECONDS,
            static fn (): array => app(LinearIssueClient::class)->ticketsOrFail($email, $isPublicOnly),
            RemoteAudience::forUser($viewer, ['linearTickets', 'issues']),
            $isRetry,
        );
    }

    /**
     * Anybody can say they are anybody in Linear, or type another sign-in address on their profile. Only an address that
     * is proven to be theirs opens a team that is not public.
     */
    private static function seesPublicTeamsOnly(User $viewer): bool
    {
        return $viewer->email_verified_at === null || strcasecmp($viewer->linearEmail(), (string) $viewer->email) !== 0;
    }

    /**
     * Whose list it is and what it may hold: nothing remembered for one Linear person or one level of access counts for another.
     */
    private static function listScope(User $viewer, LinearOauthConnection $connection): string
    {
        return "{$viewer->id}:{$connection->workspace_id}:" . sha1(mb_strtolower($viewer->linearEmail())) . (self::seesPublicTeamsOnly($viewer) ? ':public' : '');
    }

    /**
     * Whether the list of this person has the ticket, or had it a moment ago: a ticket that somebody else takes leaves
     * the list while the person still writes their note. A person who left the team since then has lost the ticket.
     */
    private function isListed(User $viewer, LinearOauthConnection $connection, string $identifier): bool
    {
        $list = $this->readList($viewer, $connection)['data'];
        $listedKey = 'linear-ticket-listed:' . self::listScope($viewer, $connection) . ":{$identifier}";

        if ($list === null) {
            return false;
        }

        if (in_array($identifier, array_column($list['tickets'], 'identifier'), true)) {
            Cache::put($listedKey, true, self::LISTED_SECONDS);

            return true;
        }

        return in_array(Str::beforeLast($identifier, '-'), array_column($list['teams'], 'key'), true) && Cache::has($listedKey);
    }

    /**
     * @param  RawList  $list
     * @param  string  $listedAt  when Linear gave the list
     * @return array<string, mixed>
     */
    private function withThreads(User $viewer, array $list, string $listedAt): array
    {
        $links = ThreadLinearIssue::query()->whereIn('linear_issue_id', array_column($list['tickets'], 'id'))->get(['thread_id', 'linear_issue_id', 'assignee_email', 'updated_at']);
        // A thread the person may not see leaves no trace, not even that somebody works on the ticket.
        $threads = Thread::query()->withoutVisibilityScope()->visibleTo($viewer)
            ->whereKey($links->pluck('thread_id')->unique())
            ->with('owner:id,name')
            ->get()
            ->sortByDesc(fn (Thread $thread): array => [$thread->isOpen(), $thread->owner_user_id === $viewer->id, $thread->last_activity_at?->getTimestamp() ?? 0, $thread->id]);
        $linksByTicket = $links->groupBy('linear_issue_id');
        // Starting a thread assigns the ticket, which the list hears of with its next read. An older link knows less than the list.
        $newlyAssigned = $links->filter(fn (ThreadLinearIssue $link): bool => $link->updated_at?->gte($listedAt) === true && $viewer->isInLinearAs($link->assignee_email))->pluck('linear_issue_id')->all();
        $chosen = [];

        foreach ($list['tickets'] as $ticket) {
            $threadIds = $linksByTicket->get($ticket['id'], collect())->pluck('thread_id');
            $thread = $threads->first(fn (Thread $thread): bool => $threadIds->contains($thread->id));

            // The closed thread of an open ticket is no reason to keep the person from starting a new one.
            if ($thread !== null && ($thread->isOpen() || $ticket['stateType'] === 'completed')) {
                $chosen[$ticket['id']] = $thread;
            }
        }

        $openIds = array_map(fn (Thread $thread): int => $thread->id, array_filter($chosen, fn (Thread $thread): bool => $thread->isOpen()));
        $rows = collect(ThreadList::rowsFor($viewer, array_values(array_unique($openIds)), 'open'))->keyBy('id');

        return [
            ...$list,
            'tickets' => array_map(function (array $ticket) use ($viewer, $chosen, $rows, $newlyAssigned): array {
                $thread = $chosen[$ticket['id']] ?? null;
                $row = $thread === null ? null : $rows->get($thread->public_id);

                return [
                    ...$ticket,
                    'isMine' => $ticket['isMine'] || in_array($ticket['id'], $newlyAssigned, true),
                    'thread' => $thread === null ? null : [
                        'id' => $thread->public_id,
                        'state' => $row['viewerState'] ?? 'closed',
                        'stateLine' => $row['stateLine'] ?? null,
                        'ownerName' => $thread->owner_user_id === $viewer->id ? null : $thread->owner?->name,
                    ],
                ];
            }, $list['tickets']),
            'repositoryByTeam' => (object) $this->repositoryByTeam($viewer),
        ];
    }

    /**
     * The repository of the last thread this person started or linked for a ticket of each team.
     *
     * @return array<string, string>
     */
    private function repositoryByTeam(User $viewer): array
    {
        return ThreadLinearIssue::query()
            ->join('threads', 'threads.id', '=', 'thread_linear_issues.thread_id')
            ->where('thread_linear_issues.linked_by_user_id', $viewer->id)
            ->latest('thread_linear_issues.id')
            ->limit(100)
            ->toBase()
            ->get(['thread_linear_issues.identifier', 'threads.repo'])
            ->mapToGroups(fn (object $link): array => [Str::beforeLast($link->identifier, '-') => $link->repo])
            ->map(fn (Collection $repositories): string => (string) $repositories->first())
            ->all();
    }

    /**
     * A read whose last attempt failed waits a minute before the next one, unless a person pressed Try again.
     *
     * @param  Closure(): mixed  $fetch
     * @return FetchedData
     */
    private function remote(string $key, int $freshSeconds, Closure $fetch, RemoteAudience $audience, bool $isRetry): array
    {
        $fetched = RemoteRead::read($key, $freshSeconds, $fetch, $audience);

        if ($isRetry && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, $freshSeconds, $fetch, $audience);
        }

        return $fetched;
    }

    private static function textKey(LinearOauthConnection $connection, string $identifier): string
    {
        return "linear-ticket-text-3:{$connection->workspace_id}:{$identifier}";
    }

    private static function imageName(string $url): string
    {
        return substr(sha1($url), 0, 20);
    }

    /**
     * Linear names the icon of a callout in a comment before the quote, which the Markdown would strip. A known name moves
     * into the marker of the quote. The comment leaves its line empty, so every block keeps its line number.
     */
    private static function markCalloutIcons(string $markdown): string
    {
        return (string) preg_replace_callback(
            '/^<!--[ \t]*linear:callout[ \t]+icon=:([\w+-]+):[ \t]*-->[ \t]*((?:\r?\n[ \t]*)*\r?\n)([ \t]*>[ \t]*\[!(?:NOTE|TIP|IMPORTANT|WARNING|CAUTION))\]/mi',
            fn (array $match): string => $match[2] . $match[3] . (isset(self::CALLOUT_ICONS[$match[1]]) ? ':' . self::CALLOUT_ICONS[$match[1]] : '') . ']',
            $markdown,
        );
    }

    /**
     * The text of a ticket the way Linear shows it: with its images, its callouts, and the state and title of each ticket
     * it links to.
     *
     * @param  array<string, RelatedTicket>  $mentions  by identifier
     * @param  bool  $hasLines  whether each block says its line, for a comment on it
     */
    private static function html(string $identifier, string $markdown, array $mentions, bool $hasLines = false): string
    {
        $extracted = app(IssueImages::class)->extract($markdown);
        $images = [];

        foreach ($extracted['images'] as $image) {
            $url = route('threads.linear-tickets.image', [$identifier, self::imageName($image['url'])], absolute: false);
            $images["[{$image['reference']}]"] = '![' . (string) preg_replace('/[\[\]\\\\`*_<>]/', '', $image['name']) . "]({$url})";
        }

        $html = Markdown::toHtml(self::markCalloutIcons(strtr($extracted['text'], $images)), $hasLines);

        // The browser asks for an image itself, because the first request only queues its download.
        $html = (string) preg_replace('#<img src="(/threads/new/linear-tickets/[^"]+)"#', '<img data-linear-image="$1"', $html);
        // The quote and its paragraphs keep their `data-line`. A marker on a paragraph of its own takes that paragraph away.
        $html = (string) preg_replace_callback(
            '#<blockquote([^>]*)>\s*<p([^>]*)>\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)(?::([^\]<]+))?\]\s*(?:<br\s*/?>\s*|(</p>)\s*)?#i',
            function (array $match): string {
                $icon = in_array($match[4] ?? '', self::CALLOUT_ICONS, true) ? ' data-icon="' . $match[4] . '"' : '';
                $quote = "<blockquote{$match[1]} data-callout=\"" . strtolower($match[3]) . "\"{$icon}>";

                return $quote . (($match[5] ?? '') === '' ? "<p{$match[2]}>" : '');
            },
            $html,
        );

        return (string) preg_replace_callback('#<a href="(https://linear\.app/[^/"]+/issue/([A-Z][A-Z0-9]*-\d+)[^"]*)">.*?</a>#s', function (array $match) use ($mentions): string {
            $ticket = $mentions[$match[2]] ?? null;
            $state = $ticket === null ? '' : sprintf(
                '<span class="linear-state" role="img" aria-label="%s" data-type="%s" style="--state-color:%s;--state-progress:%s"></span>',
                e($ticket['stateName']), e($ticket['stateType']), $ticket['stateColor'], $ticket['stateProgress'],
            );
            $title = $ticket === null ? '' : '<span>' . e($ticket['title']) . '</span>';

            return "<a href=\"{$match[1]}\" class=\"linear-mention\" data-linear-ticket=\"{$match[2]}\" target=\"_blank\" rel=\"noopener noreferrer\">{$state}<b>{$match[2]}</b>{$title}</a>";
        }, $html);
    }
}
