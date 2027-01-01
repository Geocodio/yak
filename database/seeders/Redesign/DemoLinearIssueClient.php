<?php

namespace Database\Seeders\Redesign;

use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\LinearIssueLookup;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Linear for a demo: sample tickets in place of every call to linear.app, so the list never goes stale or fails. Every
 * person gets the same tickets, and a change is accepted and forgotten. Bound when `YAK_LINEAR_DEMO` is on in a local app.
 *
 * @phpstan-import-type RawList from LinearTickets
 * @phpstan-import-type RawTicket from LinearTickets
 * @phpstan-import-type LinearTicketText from LinearTickets
 * @phpstan-import-type RelatedTicket from LinearTickets
 */
class DemoLinearIssueClient extends LinearIssueClient
{
    private const array TODO = ['stateName' => 'Todo', 'stateType' => 'unstarted', 'stateColor' => '#8b93a0', 'statePosition' => 1, 'stateProgress' => 0];

    private const array STARTED = ['stateName' => 'In Progress', 'stateType' => 'started', 'stateColor' => '#d9a100', 'statePosition' => 2, 'stateProgress' => 0.33];

    private const array IN_REVIEW = ['stateName' => 'In Review', 'stateType' => 'started', 'stateColor' => '#2f9e5a', 'statePosition' => 3, 'stateProgress' => 0.67];

    private const array DONE = ['stateName' => 'Done', 'stateType' => 'completed', 'stateColor' => '#7a5fd0', 'statePosition' => 4, 'stateProgress' => 1];

    private const array BACKLOG = ['stateName' => 'Backlog', 'stateType' => 'backlog', 'stateColor' => '#8b93a0', 'statePosition' => 0, 'stateProgress' => 0];

    private const array BUG = ['name' => 'Bug', 'color' => '#eb5757'];

    private const array CUSTOMER = ['name' => 'Customer', 'color' => '#f2994a'];

    private const array FEATURE = ['name' => 'Feature', 'color' => '#5e6ad2'];

    public function ticketsOrFail(string $email, bool $isPublicOnly): array
    {
        $cycleEnd = self::day(6);

        return [
            'person' => $this->personName($email),
            'urlKey' => 'acme',
            'cutOff' => [],
            'teams' => [
                ['key' => 'ENG', 'name' => 'Engineering', 'hasCycles' => true, 'active' => ['label' => 'Cycle 9', 'endsAt' => $cycleEnd], 'next' => ['label' => 'Cycle 10', 'startsAt' => $cycleEnd]],
                ['key' => 'WEB', 'name' => 'Website', 'hasCycles' => true, 'active' => ['label' => 'Cycle 9', 'endsAt' => $cycleEnd], 'next' => null],
            ],
            'tickets' => $this->tickets(),
        ];
    }

    public function ticketTextOrFail(string $identifier): ?array
    {
        $ticket = $this->ticket($identifier);

        if ($ticket === null) {
            return null;
        }

        $parent = $ticket['parentIdentifier'] === null ? null : $this->ticket($ticket['parentIdentifier']);
        $assignee = $ticket['isMine'] ? User::query()->orderBy('id')->first() : null;
        $isResetLink = $identifier === 'ENG-244';

        return [
            'identifier' => $identifier,
            'title' => $ticket['title'],
            'url' => $ticket['url'],
            'description' => $this->description($ticket),
            'assigneeName' => $assignee?->name,
            'assigneeEmail' => $assignee?->linearEmail(),
            'ticket' => [...self::related($ticket), 'priority' => $ticket['priority'], 'estimate' => $ticket['estimate'], 'labels' => $ticket['labels']],
            'parent' => $parent === null ? null : [...self::related($parent), 'childCount' => count($this->children($parent['identifier'])), 'doneCount' => 0],
            'children' => $this->children($identifier),
            'relations' => $isResetLink ? [
                ['kind' => 'blocking', 'ticket' => self::related($this->ticketOrFail('ENG-251'))],
                ['kind' => 'related', 'ticket' => self::related($this->ticketOrFail('ENG-247'))],
            ] : [],
            'mentions' => $isResetLink ? [self::related($this->ticketOrFail('ENG-251'))] : [],
            'comments' => $isResetLink ? [
                ['author' => 'Sam Lee', 'body' => 'Two customers wrote in about this today.', 'createdAt' => self::day(-1)],
                ['author' => 'Priya Shah', 'body' => 'I can see it too, with a **new** account on the staging site.', 'createdAt' => self::day(0)],
            ] : [],
        ];
    }

    public function peopleOrFail(): array
    {
        return array_values(User::query()->orderBy('name')->get()->map(fn (User $person): array => ['name' => $person->name, 'email' => (string) $person->email])->all());
    }

    public function find(string $reference): ?LinearIssueSnapshot
    {
        return $this->lookup($reference)->snapshot;
    }

    public function lookup(string $reference): LinearIssueLookup
    {
        $ticket = array_find($this->tickets(), fn (array $ticket): bool => $ticket['id'] === $reference || Str::contains($reference, $ticket['identifier'], ignoreCase: true));

        return $ticket === null ? LinearIssueLookup::gone() : LinearIssueLookup::found($this->snapshot($ticket));
    }

    public function searchOrFail(string $text, int $limit = 8): array
    {
        $found = array_values(array_filter($this->tickets(), fn (array $ticket): bool => Str::contains($ticket['title'], trim($text), ignoreCase: true)));

        return array_map($this->snapshot(...), array_slice($found, 0, $limit));
    }

    public function ticketNamesOrFail(): array
    {
        return ['urlKey' => 'acme', 'teamKeys' => ['ENG', 'WEB']];
    }

    public function ticketsOfPullRequestOrFail(string $url, array $named): array
    {
        $attached = array_filter($this->tickets(), fn (array $ticket): bool => in_array($url, array_column($ticket['pullRequests'], 'url'), true));

        return array_values(array_unique([...array_column($attached, 'identifier'), ...array_filter($named, fn (string $identifier): bool => $this->ticket($identifier) !== null)]));
    }

    public function detailsOrFail(string $identifier): ?array
    {
        $ticket = $this->ticket($identifier);

        return $ticket === null ? null : [
            ...$ticket,
            'description' => $this->description($ticket),
            'priorityLabel' => ['No priority', 'Urgent', 'High', 'Medium', 'Low'][$ticket['priority']],
            'state' => ['name' => $ticket['stateName'], 'type' => $ticket['stateType']],
            'labels' => ['nodes' => $ticket['labels']],
        ];
    }

    public function projectOfIssueOrFail(string $issueId): ?array
    {
        return ['project' => null, 'movedByEmail' => null];
    }

    public function projectsOfIssuesOrFail(array $issueIds): array
    {
        return array_fill_keys($issueIds, null);
    }

    public function projectsOrFail(?array $ids = null): array
    {
        return [];
    }

    public function addThreadAttachment(string $issueId, string $title, string $url): ?string
    {
        return "demo-{$issueId}";
    }

    public function removeAttachment(string $attachmentId): bool
    {
        return true;
    }

    public function detachPullRequest(string $url, string $issueId): bool
    {
        return true;
    }

    public function setState(string $issueId, string $stateId): bool
    {
        return true;
    }

    public function setAssignee(string $issueId, string $userEmail): bool
    {
        return true;
    }

    public function openAgentSession(string $issueId): ?string
    {
        return null;
    }

    /**
     * @return list<RawTicket>
     */
    private function tickets(): array
    {
        $free = ['isMine' => false];
        $web = ['teamKey' => 'WEB'];

        return [
            self::sample('ENG-231', 'Round the totals on the invoice', [...self::STARTED, 'labels' => [self::BUG], 'estimate' => 2]),
            self::sample('ENG-240', 'Add a CSV preview to the importer', [...self::STARTED, 'labels' => [self::FEATURE], 'estimate' => 3]),
            self::sample('ENG-226', 'Move the nightly export to the new storage bucket', self::STARTED),
            self::sample('ENG-217', 'Speed up the customer search', [...self::IN_REVIEW, 'priority' => 2, 'pullRequests' => [['number' => 415, 'title' => 'Add an index for the customer search', 'url' => 'https://github.com/acme/app/pull/415', 'state' => 'open']]]),
            self::sample('ENG-244', 'Password reset link opens the sign-in page when two-factor is required but not set up', ['priority' => 1, 'estimate' => 2, 'labels' => [self::BUG, self::CUSTOMER], 'projectName' => 'Account security']),
            self::sample('ENG-245', 'Say in the email what the link does', ['parentIdentifier' => 'ENG-244', 'priority' => 4]),
            self::sample('WEB-87', 'Settings menu closes when you scroll on a small screen', [...$web, 'estimate' => 1, 'labels' => [self::BUG]]),
            self::sample('ENG-205', 'Enum values in the OpenAPI file contain literal quotes', ['priority' => 4]),
            self::sample('ENG-198', 'Send a receipt when a card payment succeeds', self::DONE),
            self::sample('WEB-80', 'Fix the broken links in the footer', [...$web, ...self::DONE]),
            self::sample('ENG-247', 'Search returns nothing when the query ends with a space', [...$free, 'priority' => 2, 'labels' => [self::BUG]]),
            self::sample('WEB-91', 'The comparison table is cut off on a tablet', [...$web, ...$free]),
            self::sample('ENG-236', 'Paginate the audit log', $free),
            self::sample('ENG-251', 'Move the first customers to the new billing', ['cycle' => 'next', 'cycleSpan' => ['label' => 'Cycle 10', 'startsAt' => self::day(6), 'endsAt' => self::day(20)], 'projectName' => 'Billing rewrite']),
            self::sample('ENG-172', 'Group the audit log by day', [...self::BACKLOG, 'cycle' => null, 'cycleSpan' => null, 'priority' => 0]),
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     * @return RawTicket
     */
    private static function sample(string $identifier, string $title, array $change): array
    {
        /** @var RawTicket */
        return [
            'id' => "demo-{$identifier}", 'identifier' => $identifier, 'title' => $title, 'url' => "https://linear.app/acme/issue/{$identifier}",
            'priority' => 3, 'estimate' => null, 'teamKey' => 'ENG', ...self::TODO,
            'createdAt' => self::day(-9), 'updatedAt' => self::day(-1), 'parentIdentifier' => null, 'labels' => [], 'pullRequests' => [],
            'cycleSpan' => ['label' => 'Cycle 9', 'startsAt' => self::day(-8), 'endsAt' => self::day(6)], 'projectName' => null, 'cycle' => 'active',
            'isMine' => true, 'isTeamPrivate' => false, ...$change,
        ];
    }

    /**
     * @return RawTicket|null
     */
    private function ticket(string $identifier): ?array
    {
        return array_find($this->tickets(), fn (array $ticket): bool => $ticket['identifier'] === $identifier);
    }

    /**
     * @return RawTicket
     */
    private function ticketOrFail(string $identifier): array
    {
        return $this->ticket($identifier) ?? throw new RuntimeException("There is no demo ticket {$identifier}.");
    }

    /**
     * @return list<RelatedTicket>
     */
    private function children(string $identifier): array
    {
        return array_map(self::related(...), array_values(array_filter($this->tickets(), fn (array $ticket): bool => $ticket['parentIdentifier'] === $identifier)));
    }

    /**
     * @param  RawTicket  $ticket
     * @return RelatedTicket
     */
    private static function related(array $ticket): array
    {
        return [
            'identifier' => $ticket['identifier'], 'title' => $ticket['title'], 'url' => $ticket['url'], 'teamKey' => $ticket['teamKey'], 'isTeamPrivate' => false,
            'stateName' => $ticket['stateName'], 'stateType' => $ticket['stateType'], 'stateColor' => $ticket['stateColor'], 'stateProgress' => $ticket['stateProgress'],
        ];
    }

    /**
     * @param  RawTicket  $ticket
     */
    private function snapshot(array $ticket): LinearIssueSnapshot
    {
        return new LinearIssueSnapshot(
            id: $ticket['id'],
            identifier: $ticket['identifier'],
            title: $ticket['title'],
            url: $ticket['url'],
            stateName: $ticket['stateName'],
            stateType: $ticket['stateType'],
            createdAt: CarbonImmutable::parse($ticket['createdAt']),
            teamKey: $ticket['teamKey'],
            isTeamPrivate: false,
        );
    }

    /**
     * @param  RawTicket  $ticket
     */
    private function description(array $ticket): string
    {
        return $ticket['identifier'] === 'ENG-244'
            ? "A person whose team requires two-factor cannot reset their password.\n\n> [!NOTE]\n> This only happens when `require_two_factor` is on.\n\n## What should happen\n\n- [x] Find out which check stops the link\n- [ ] The link opens the form for a new password\n- [ ] The person sets up two-factor after that\n\nDo this before [ENG-251](https://linear.app/acme/issue/ENG-251)."
            : "{$ticket['title']}.\n\n## Done when\n\n- [ ] It works on a phone and on a computer\n- [ ] A test covers it";
    }

    private function personName(string $email): string
    {
        return User::query()->where('linear_email', $email)->orWhere('email', $email)->first()->name ?? $email;
    }

    /** Counted from the start of today, so that a refresh changes nothing on the page. */
    private static function day(int $days): string
    {
        return CarbonImmutable::today()->addDays($days)->addHours(9)->toIso8601ZuluString();
    }
}
