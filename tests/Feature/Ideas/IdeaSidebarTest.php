<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSnooze;
use App\Models\ThreadStar;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;

/* A build stands under its idea in the sidebar, and the row of the idea speaks for it. */
beforeEach(function (): void {
    $this->jane = User::factory()->create();
    $this->idea = Thread::factory()->idea($this->jane)->create(['title' => 'Offline maps', 'created_at' => now()->subDay(), 'last_activity_at' => now()->subHours(5)]);
    $this->build = fn (string $title = 'Tile cache', array $attributes = []): Thread => Thread::factory()->private($this->jane)->create(['title' => $title, 'repo' => 'acme/app', 'idea_thread_id' => $this->idea->id, 'last_activity_at' => now()->subHour(), ...$attributes]);
    $this->list = fn (ThreadListFilter $filter = ThreadListFilter::Mine, ?string $search = null, bool $withSidebarExtras = true): array => ThreadList::for($this->jane, $filter, $search, withSidebarExtras: $withSidebarExtras);
    $this->rows = fn (array $list): array => array_column([...$list['starred'], ...$list['needsYou'], ...$list['threads'], ...($list['snoozed'] ?? [])], null, 'title');
});

it('lists the builds under their idea, oldest first, and only there', function (): void {
    ($this->build)('Tile cache', ['created_at' => now()->subHours(3)]);
    $newest = ($this->build)('Download screen', ['created_at' => now()->subHour()]);
    ThreadRepository::factory()->for($newest)->withPullRequest(412)->create(['repo' => 'acme/app']);

    $rows = ($this->rows)(($this->list)());

    expect(array_keys($rows))->toBe(['Offline maps'])
        ->and(array_column($rows['Offline maps']['builds'], 'title'))->toBe(['Tile cache', 'Download screen'])
        ->and(array_column($rows['Offline maps']['pullRequests'], 'number'))->toBe([412])
        ->and($rows['Offline maps']['lastActivityAt'])->toBe($newest->last_activity_at->toIso8601String())
        ->and($rows['Offline maps']['builds'][0])->not->toHaveKey('repoWork')
        ->not->toHaveKey('newReplyAt');
});

it('moves the idea to what its build asks, and counts them once on every tab', function (): void {
    ($this->build)('Tile cache', ['blocked_reason' => ThreadBlockReason::AccountExpired]);

    $list = ($this->list)();
    $idea = ($this->rows)($list)['Offline maps'];

    expect($idea['viewerState'])->toBe('needs_you')
        ->and($idea['stateLine'])->toBe('Tile cache: ' . $idea['builds'][0]['needsYouLabel'])
        ->and($list['needsYouCount'])->toBe(1)
        ->and($list['attentionCount'])->toBe(1)
        ->and(($this->list)(ThreadListFilter::Everyone)['attentionCount'])->toBe(1)
        ->and(($this->list)(ThreadListFilter::Closed)['attentionCount'])->toBe(1);
});

it('says what the builds do, and first which of them waits for the person', function (): void {
    $build = ($this->build)();
    TaskRun::factory()->create(['thread_id' => $build->id, 'yak_task_id' => YakTask::factory()->running()->create(['thread_id' => $build->id])->id, 'turn_state' => TurnState::Running]);

    expect(($this->rows)(($this->list)())['Offline maps'])->toMatchArray(['viewerState' => 'working', 'stateLine' => '1 of 1 builds · working']);

    ($this->build)('Storage limits');

    expect(($this->rows)(($this->list)())['Offline maps'])->toMatchArray(['viewerState' => 'your_turn', 'stateLine' => '1 of 2 builds · your turn']);
});

it('keeps CI in capitals when it runs on a build', function (): void {
    $build = ($this->build)();
    ThreadRepository::factory()->for($build)->withPullRequest(412)->create(['repo' => 'acme/app', 'ci_status' => 'pending']);

    expect(($this->rows)(($this->list)())['Offline maps'])->toMatchArray(['viewerState' => 'checks_running', 'stateLine' => '1 of 1 builds · CI is running']);
});

it('keeps the row of a build that has no idea to stand under, or a place of its own', function (Closure $arrange): void {
    $arrange->call($this, ($this->build)());
    $rows = ($this->rows)(($this->list)());

    expect($rows)->toHaveKey('Tile cache')
        ->and($rows['Offline maps'] ?? [])->not->toHaveKey('builds');
})->with([
    'the idea was let go' => [fn () => $this->idea->forceFill(['idea_let_go_at' => now()])->save()],
    'the idea closed' => [fn () => $this->idea->forceFill(['status' => 'closed', 'closed_at' => now()])->save()],
    'the idea is private to somebody else' => [fn () => $this->idea->forceFill(['owner_user_id' => ($priya = User::factory()->create())->id, 'created_by_user_id' => $priya->id, 'visibility' => 'private'])->save()],
    'the build is starred' => [fn (Thread $build) => ThreadStar::query()->create(['user_id' => $this->jane->id, 'thread_id' => $build->id])],
    'the build is snoozed' => [fn (Thread $build) => ThreadSnooze::query()->create(['user_id' => $this->jane->id, 'thread_id' => $build->id, 'snoozed_until' => now()->addDay()])],
]);

it('shows a build as its own row in a search and outside the web sidebar', function (): void {
    ($this->build)();

    expect(array_keys(($this->rows)(($this->list)(search: 'Tile'))))->toBe(['Tile cache'])
        ->and(($this->rows)(($this->list)(withSidebarExtras: false)))->toHaveKeys(['Tile cache', 'Offline maps']);
});

it('finds a build by its own starter, source and repository, and counts it there', function (): void {
    $priya = User::factory()->create();
    $this->idea->forceFill(['visibility' => 'team'])->save();
    ($this->build)('Tile cache', ['visibility' => 'team', 'source' => 'slack', 'owner_user_id' => $priya->id, 'created_by_user_id' => $priya->id]);
    ($this->build)('Storage limits', ['visibility' => 'team', 'created_by_user_id' => $this->jane->id]);
    $everyone = fn (array $filters = []): array => ThreadList::for($this->jane, ThreadListFilter::Everyone, ...$filters, withSidebarExtras: true);
    $counts = fn (string $facet): array => array_column($everyone()['facets'][$facet], 'count', 'key');

    expect(array_keys(($this->rows)($everyone(['starters' => ["user:{$priya->id}"]]))))->toBe(['Tile cache'])
        ->and(array_keys(($this->rows)($everyone(['sources' => ['slack']]))))->toBe(['Tile cache'])
        ->and(array_keys(($this->rows)($everyone(['repos' => ['acme/app']]))))->toEqualCanonicalizing(['Tile cache', 'Storage limits'])
        ->and($counts('starters'))->toMatchArray(["user:{$priya->id}" => 1, "user:{$this->jane->id}" => 2])
        ->and($counts('repos'))->toMatchArray(['acme/app' => 2]);

    $rows = ($this->rows)($everyone(['starters' => ["user:{$this->jane->id}"]]));

    expect(array_keys($rows))->toBe(['Offline maps'])
        ->and(array_column($rows['Offline maps']['builds'], 'title'))->toBe(['Storage limits'])
        ->and(array_column(($this->rows)($everyone())['Offline maps']['builds'], 'title'))->toBe(['Tile cache', 'Storage limits']);
});

it('shows a teammate no private build of a shared idea', function (): void {
    $this->idea->update(['visibility' => 'team']);
    ($this->build)('Secret tile cache');

    $list = ThreadList::for(User::factory()->create(), ThreadListFilter::Everyone, withSidebarExtras: true);
    $rows = ($this->rows)($list);

    expect(array_keys($rows))->toBe(['Offline maps'])
        ->and($rows['Offline maps'])->not->toHaveKey('builds')
        ->and(json_encode($list))->not->toContain('Secret tile cache');
});
