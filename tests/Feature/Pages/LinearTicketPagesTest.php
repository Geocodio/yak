<?php

use App\Channels\Linear\LinearIssueClient;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use Tests\Support\SavedPage;

/*
 * The start screen with Linear tickets, saved for the page tests in tests/Pages/new-thread/linear-tickets.test.ts.
 * UPDATE_PAGE_FIXTURES=1 saves it again.
 */
it('saves the new-thread page with Linear tickets', function (): void {
    SavedPage::start();
    $jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/site']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $jane->id, 'name' => 'Main', 'validated_at' => now()]);
    linearConnection();

    $threadFor = fn (string $publicId, string $identifier, User $owner): ThreadLinearIssue => ThreadLinearIssue::factory()->create([
        'thread_id' => Thread::factory()->create(['public_id' => $publicId, 'title' => "Work on {$identifier}", 'repo' => 'acme/app', 'created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id, 'last_activity_at' => now()->subHour()])->id,
        'linear_issue_id' => "id-{$identifier}",
        'identifier' => $identifier,
        'linked_by_user_id' => $owner->id,
    ]);
    $threadFor('ticket01', 'ENG-231', $jane);
    $threadFor('ticket02', 'ENG-240', $jane);
    $threadFor('ticket03', 'ENG-236', $priya);

    $ticket = fn (string $identifier, string $title, array $change = []): array => ['id' => "id-{$identifier}", 'identifier' => $identifier, 'title' => $title, 'url' => "https://linear.app/acme/issue/{$identifier}", 'priority' => 3, 'estimate' => null, 'teamKey' => 'ENG', 'stateName' => 'Todo', 'stateType' => 'unstarted', 'stateColor' => '#8b93a0', 'statePosition' => 1, 'stateProgress' => 0, 'createdAt' => '2026-02-20T09:00:00Z', 'updatedAt' => '2026-03-01T09:00:00Z', 'parentIdentifier' => null, 'labels' => [], 'pullRequests' => [], 'cycleSpan' => ['label' => 'Cycle 9', 'startsAt' => '2026-02-19T12:00:00Z', 'endsAt' => '2026-03-05T12:00:00Z'], 'projectName' => null, 'cycle' => 'active', 'isMine' => true, 'isTeamPrivate' => false, ...$change];
    $started = ['stateName' => 'In Progress', 'stateType' => 'started', 'stateColor' => '#d9a100', 'statePosition' => 2, 'stateProgress' => 0.33];
    $done = ['stateName' => 'Done', 'stateType' => 'completed', 'stateColor' => '#7a5fd0', 'statePosition' => 4, 'stateProgress' => 1];
    $bug = ['name' => 'Bug', 'color' => '#eb5757'];
    $pull = fn (int $number, string $title, ?string $state): array => ['number' => $number, 'title' => $title, 'url' => "https://github.com/acme/app/pull/{$number}", 'state' => $state];
    $related = fn (string $identifier, string $title, array $change = []): array => ['identifier' => $identifier, 'title' => $title, 'url' => "https://linear.app/acme/issue/{$identifier}", 'teamKey' => 'ENG', 'isTeamPrivate' => false, 'stateName' => 'Todo', 'stateType' => 'unstarted', 'stateColor' => '#8b93a0', 'stateProgress' => 0, ...$change];
    $this->mock(LinearIssueClient::class, function ($client) use ($ticket, $started, $done, $bug, $pull, $related): void {
        $client->shouldReceive('ticketsOrFail')->andReturn([
            'person' => 'Jane Cooper',
            'urlKey' => 'acme',
            'hasMore' => false,
            'teams' => [
                ['key' => 'ENG', 'name' => 'Engineering', 'hasCycles' => true, 'active' => ['label' => 'Cycle 9', 'endsAt' => '2026-03-05T12:00:00Z'], 'next' => ['label' => 'Cycle 10', 'startsAt' => '2026-03-05T12:00:00Z']],
                ['key' => 'WEB', 'name' => 'Website', 'hasCycles' => true, 'active' => ['label' => 'Cycle 9', 'endsAt' => '2026-03-05T12:00:00Z'], 'next' => null],
            ],
            'tickets' => [
                $ticket('ENG-231', 'Invoice totals are one cent off when a line has three decimals', $started),
                $ticket('ENG-240', 'Import addresses from Excel files with more than one sheet', $started),
                $ticket('ENG-226', 'Move the nightly export to the new storage bucket', $started),
                $ticket('ENG-217', 'Speed up the customer search', ['stateName' => 'In Review', 'stateType' => 'started', 'stateColor' => '#2f9e5a', 'statePosition' => 3, 'stateProgress' => 0.67, 'priority' => 2, 'pullRequests' => [$pull(415, 'Add an index for the customer search', 'open')]]),
                $ticket('ENG-244', 'Password reset link opens the sign-in page when two-factor is required but not set up', ['priority' => 1, 'estimate' => 2, 'labels' => [$bug, ['name' => 'Customer', 'color' => '#f2994a']], 'projectName' => 'Account security']),
                $ticket('ENG-245', 'Say in the email what the link does', ['parentIdentifier' => 'ENG-244', 'priority' => 4]),
                $ticket('WEB-87', 'Settings menu closes when you scroll on a small screen', ['teamKey' => 'WEB', 'estimate' => 1, 'labels' => [$bug]]),
                $ticket('ENG-205', 'Enum values in the OpenAPI file contain literal quotes', ['priority' => 4]),
                $ticket('ENG-198', 'Send a receipt when a card payment succeeds', $done),
                $ticket('WEB-80', 'Fix the broken links in the footer', ['teamKey' => 'WEB', ...$done]),
                $ticket('ENG-247', 'Search returns nothing when the query ends with a space', ['priority' => 2, 'isMine' => false]),
                $ticket('WEB-91', 'The comparison table is cut off on a tablet', ['teamKey' => 'WEB', 'isMine' => false]),
                $ticket('ENG-236', 'Clean up the feature flags that are on for everyone', ['isMine' => false]),
                $ticket('ENG-251', 'Move the first customers to the new billing', ['cycle' => 'next', 'cycleSpan' => ['label' => 'Cycle 10', 'startsAt' => '2026-03-05T12:00:00Z', 'endsAt' => '2026-03-19T12:00:00Z'], 'projectName' => 'Billing rewrite']),
                $ticket('ENG-172', 'Group the audit log by day', ['cycle' => null, 'cycleSpan' => null, 'priority' => 0, 'stateName' => 'Backlog', 'stateType' => 'backlog']),
            ],
        ]);
        $client->shouldReceive('ticketTextOrFail')->with('ENG-244')->andReturn([
            'identifier' => 'ENG-244', 'title' => 'Password reset', 'url' => 'https://linear.app/acme/issue/ENG-244', 'assigneeName' => 'Jane Cooper', 'assigneeEmail' => 'jane@example.com', 'parent' => [...$related('ENG-190', 'Make two-factor work for every team', ['stateName' => 'In Progress', 'stateType' => 'started', 'stateColor' => '#d9a100', 'stateProgress' => 0.5]), 'childCount' => 3, 'doneCount' => 1],
            'children' => [$related('ENG-245', 'Say in the email what the link does')],
            'relations' => [['kind' => 'blocking', 'ticket' => $related('ENG-251', 'Move the first customers to the new billing')], ['kind' => 'related', 'ticket' => $related('ENG-300', 'Two-factor for the API')]],
            'mentions' => [$related('ENG-251', 'Move the first customers to the new billing')],
            'description' => "A person whose team requires two-factor cannot reset their password.\n\n![The sign-in page](https://uploads.linear.app/a/sign-in)\n\n> [!NOTE]\n> This only happens when `require_two_factor` is on.\n\n## What should happen\n\n- [x] Find out which check stops the link\n- [ ] The link opens the form for a new password\n\nDo this before [ENG-251](https://linear.app/acme/issue/ENG-251/move).",
            'comments' => [['author' => 'Sam Reyes', 'body' => 'Two customers wrote in about this today.', 'createdAt' => '2026-03-02T06:30:00Z']],
        ]);
    });
    $this->actingAs($jane);

    // The first read of each queues a job, which runs at once here.
    $this->get(route('threads.new'));
    $this->getJson(route('threads.linear-tickets.show', 'ENG-244'));

    SavedPage::matches('new-thread/linear', $this->get(route('threads.new')), [route('threads.linear-tickets.show', 'ENG-244')]);
});
