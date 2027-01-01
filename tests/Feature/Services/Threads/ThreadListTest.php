<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Http\Resources\AppThreadListData;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    // A Thursday, so today, this week and older are three different days.
    $this->travelTo('2026-11-19 12:00:00');
    $this->user = User::factory()->create(['name' => 'Vera Viewer']);
});

function listedIds(array $list): array
{
    return array_merge(array_column($list['needsYou'], 'id'), array_column($list['threads'], 'id'));
}

/** @return array<string, array<string, mixed>> */
function listedRows(array $list): array
{
    return array_column([...$list['needsYou'], ...$list['threads']], null, 'id');
}

function runFor(Thread $thread, TurnState $state, array $attributes = []): TaskRun
{
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state, ...$attributes]);
}

function listThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['created_by_user_id' => test()->user->id, ...$attributes]);
}

function threadWaitingOn(string $reason, User $viewer): Thread
{
    if ($reason === 'co_owner') {
        $task = YakTask::factory()->awaitingCoOwner()->create(['started_by_user_id' => User::factory()->create()->id]);
        CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$viewer->id], 'status' => CoOwnerRequestStatus::Pending]);
    } elseif ($reason === 'early_warning') {
        $task = YakTask::factory()->create(['started_by_user_id' => $viewer->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    } else {
        $repository = Repository::factory()->create(['is_active' => true]);
        $task = YakTask::factory()->create(['repo' => 'unknown', 'source' => 'slack', 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $viewer->id, 'clarification_options' => [$repository->slug]]);
        app(ThreadFactory::class)->forRequestWithoutRepository($task);
    }

    return Thread::query()->findOrFail($task->fresh()->thread_id);
}

it('lists under each filter the open threads that belong to it', function () {
    $other = User::factory()->create();
    $created = listThread();
    $driven = Thread::factory()->create(['created_by_user_id' => $other->id]);
    runFor($driven, TurnState::Completed, ['driver_user_id' => $this->user->id, 'finished_at' => now()->subDay()]);
    $started = Thread::factory()->create(['created_by_user_id' => $other->id]);
    YakTask::factory()->create(['thread_id' => $started->id, 'started_by_user_id' => $this->user->id]);
    $unattended = Thread::factory()->create(['created_by_user_id' => null]);
    $foreign = Thread::factory()->create(['created_by_user_id' => $other->id]);
    $closed = Thread::factory()->closed()->create(['created_by_user_id' => $this->user->id]);
    $ids = fn (ThreadListFilter $filter): array => collect(listedIds(ThreadList::for($this->user, $filter)))->sort()->values()->all();
    $expected = fn (Thread ...$threads): array => collect($threads)->pluck('public_id')->sort()->values()->all();

    expect($ids(ThreadListFilter::Mine))->toBe($expected($created, $driven, $started))
        ->and($ids(ThreadListFilter::Everyone))->toBe($expected($created, $driven, $started, $unattended, $foreign))
        ->and($ids(ThreadListFilter::StartedByYak))->toBe($expected($unattended))
        ->and($ids(ThreadListFilter::Closed))->toBe($expected($closed));
});

it('marks a row unread when a turn finished that the viewer has not seen', function () {
    $teammate = User::factory()->create();
    $own = listThread();
    $neverOpened = Thread::factory()->create(['created_by_user_id' => $teammate->id]);
    $openedBefore = Thread::factory()->create(['created_by_user_id' => $teammate->id]);
    ThreadView::create(['user_id' => $this->user->id, 'thread_id' => $openedBefore->id, 'last_seen_at' => now()->subHours(2)]);
    $parent = listThread();
    $child = Thread::factory()->child($parent)->create(['created_by_user_id' => $this->user->id]);
    $closed = Thread::factory()->closed()->create(['created_by_user_id' => $this->user->id]);
    foreach ([$own, $neverOpened, $openedBefore, $child, $closed] as $thread) {
        runFor($thread, TurnState::Completed, ['finished_at' => now()->subHour()]);
    }

    $list = ThreadList::for($this->user, ThreadListFilter::Everyone);
    $rows = listedRows($list);

    expect($list['needsYou'])->toBe([])
        ->and($list['needsYouCount'])->toBe(0)
        ->and($rows[$own->public_id]['isUnread'])->toBeTrue()
        ->and($rows[$neverOpened->public_id]['isUnread'])->toBeFalse()
        ->and($rows[$openedBefore->public_id]['isUnread'])->toBeTrue()
        ->and($rows[$parent->public_id]['isUnread'])->toBeTrue()
        ->and($rows[$parent->public_id]['children'][0]['isUnread'])->toBeTrue()
        ->and(ThreadList::for($this->user, ThreadListFilter::Closed)['threads'][0]['isUnread'])->toBeFalse();

    ThreadView::create(['user_id' => $this->user->id, 'thread_id' => $own->id, 'last_seen_at' => now()]);

    expect(listedRows(ThreadList::for($this->user))[$own->public_id]['isUnread'])->toBeFalse();
});

it('says there are no threads until one exists that the viewer may browse', function () {
    $owner = User::factory()->create();
    Thread::factory()->private($owner)->create(['created_by_user_id' => $owner->id]);
    listThread(['source' => ThreadSource::RepositoryResearch]);

    foreach (ThreadListFilter::cases() as $filter) {
        $list = ThreadList::for($this->user, $filter);

        expect($list['hasAnyThreads'])->toBeFalse()->and(listedIds($list))->toBe([]);
    }

    Thread::factory()->create(['created_by_user_id' => $owner->id]);

    foreach (ThreadListFilter::cases() as $filter) {
        expect(ThreadList::for($this->user, $filter)['hasAnyThreads'])->toBeTrue();
    }

    expect(ThreadList::for($this->user, ThreadListFilter::Mine, 'no such thread')['hasAnyThreads'])->toBeTrue();
});

it('lists a private thread and its sub-threads for its owner only', function () {
    $owner = User::factory()->create(['name' => 'Zed Zebra']);
    $guest = User::factory()->create();
    $alone = Thread::factory()->private($owner)->create(['created_by_user_id' => $owner->id, 'source' => ThreadSource::Slack]);
    $shared = Thread::factory()->private($owner)->create(['created_by_user_id' => $owner->id]);
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $guest->id]);
    $child = Thread::factory()->child($alone)->create();
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::AwaitingClarification]);
    $visible = Thread::factory()->create(['created_by_user_id' => User::factory()->create(['name' => 'Tina Teammate'])->id]);

    foreach ([ThreadListFilter::Mine, ThreadListFilter::Everyone] as $filter) {
        $list = ThreadList::for($this->user, $filter);

        expect(listedIds($list))->toBe($filter === ThreadListFilter::Everyone ? [$visible->public_id] : [])
            ->and($list['needsYouCount'])->toBe(0);
    }

    $everyone = ThreadList::for($this->user, ThreadListFilter::Everyone);
    expect(json_encode($everyone))->not->toContain('ZZ')
        ->and(json_encode($everyone))->not->toContain('Zed')
        ->and($everyone['facets']['sources'])->toHaveCount(1)
        ->and(ThreadList::rowFor($this->user, $alone))->toBeNull();

    $own = ThreadList::for($owner);
    $rows = listedRows($own);
    expect($own['needsYouCount'])->toBe(1)
        ->and($rows[$alone->public_id]['isPrivate'])->toBeTrue()
        ->and($rows[$alone->public_id]['isShared'])->toBeFalse()
        ->and($rows[$shared->public_id]['isShared'])->toBeTrue()
        ->and(array_column($rows[$alone->public_id]['children'], 'id'))->toBe([$child->public_id])
        ->and($rows[$alone->public_id]['children'][0]['isPrivate'])->toBeTrue();
});

it('leaves out a thread in a repository the viewer cannot open on GitHub, and does not count it', function () {
    $web = Repository::factory()->create(['slug' => 'acme/web']);
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    askGitHubWhoOpensRepositories();
    letOpen($web, RepositoryPermission::Write, $this->user);
    letOpen($secret, RepositoryPermission::Write, User::factory()->create());
    $withPullRequest = function (string $repo, string $title): Thread {
        $thread = listThread(['repo' => $repo, 'title' => $title]);
        $thread->repositories()->updateOrCreate(['repo' => $repo], ['role' => 'primary', 'sandbox_path' => '/workspace', 'pull_request_state' => 'open', 'pull_request_number' => 7, 'pull_request_url' => "https://github.com/{$repo}/pull/7", 'pull_request_opened_at' => now()->subDay()]);

        return $thread;
    };
    $hidden = $withPullRequest('acme/secret', 'Rotate the signing keys');

    foreach ([ThreadListFilter::Mine, ThreadListFilter::Everyone, ThreadListFilter::Review] as $filter) {
        $list = ThreadList::for($this->user, $filter);

        expect(json_encode($list))->not->toContain('Rotate the signing keys')
            ->and($list['hasAnyThreads'])->toBeFalse()
            ->and($list['reviewCount'])->toBe(0);
    }
    expect(ThreadList::rowFor($this->user, $hidden))->toBeNull();

    $open = $withPullRequest('acme/web', 'Retry failed uploads');
    $list = ThreadList::for($this->user);

    expect(listedIds($list))->toBe([$open->public_id])
        ->and($list['reviewCount'])->toBe(1)
        ->and(array_column(ThreadList::for($this->user, ThreadListFilter::Review)['review']['notReviewed'], 'id'))->toBe([$open->public_id]);
});

it('drops a closing thread from the sidebar until its close fails or goes stale, while the apps show it as closing', function () {
    $closing = listThread(['owner_user_id' => $this->user->id]);
    $other = listThread(['owner_user_id' => $this->user->id]);
    $sidebar = fn (): array => collect(listedIds(ThreadList::for($this->user, withSidebarExtras: true)))->sort()->values()->all();
    $both = collect([$closing->public_id, $other->public_id])->sort()->values()->all();

    $run = ActionRuns::start($closing, 'thread.close', $this->user);

    expect($sidebar())->toBe([$other->public_id])
        ->and(listedRows(AppThreadListData::for($this->user, ThreadListFilter::Mine, null))[$closing->public_id]['status'])->toBe('closing');

    $run->fail('Yak could not save the work.');
    expect($sidebar())->toBe($both);

    $run = ActionRuns::start($closing, 'thread.close', $this->user);
    $run->forceFill(['heartbeat_at' => now()->subSeconds(ActionRun::staleAfterSeconds('thread.close') + 5)])->save();
    expect($sidebar())->toBe($both);
});

it('fills a row with its source, starter, status and owner initials', function () {
    $this->user->update(['avatar_url' => 'https://example.test/a.png']);
    $teammate = User::factory()->create(['name' => 'Tina Teammate']);
    $slack = Thread::factory()->create(['source' => ThreadSource::Slack, 'created_by_user_id' => null, 'starter_name' => 'Jane Doe']);
    $own = listThread(['last_activity_at' => null]);
    $running = listThread();
    runFor($running, TurnState::Completed);
    runFor($running, TurnState::WaitingForSandbox);
    $paused = Thread::factory()->paused()->create(['created_by_user_id' => $this->user->id]);
    $parent = listThread();
    Thread::factory()->child($parent)->create(['created_by_user_id' => $teammate->id]);
    $theirs = Thread::factory()->create(['created_by_user_id' => $teammate->id]);

    $rows = listedRows(ThreadList::for($this->user, ThreadListFilter::Everyone));

    expect($rows[$own->public_id])->toMatchArray([
        'id' => $own->public_id, 'title' => $own->title, 'repo' => 'acme/widgets', 'status' => 'stopped', 'needsYouReason' => null, 'needsYouLabel' => null,
        'isPrivate' => false, 'isShared' => false, 'isUnattended' => false, 'lastActivityAt' => null, 'group' => 'today', 'children' => [], 'ownerInitials' => null,
    ])
        ->and($rows[$own->public_id]['starter']['key'])->toBe('user:' . $this->user->id)
        ->and($rows[$own->public_id]['starter']['avatarUrl'])->toBe('https://example.test/a.png')
        ->and($rows[$slack->public_id]['source']['key'])->toBe('slack')
        ->and($rows[$slack->public_id]['source']['label'])->toBe('Slack')
        ->and($rows[$slack->public_id]['starter'])->toBe(['key' => 'name:Jane Doe', 'name' => 'Jane Doe', 'avatarUrl' => null])
        ->and($rows[$slack->public_id]['isUnattended'])->toBeTrue()
        ->and($rows[$slack->public_id]['ownerInitials'])->toBeNull()
        ->and($rows[$running->public_id]['status'])->toBe('running')
        ->and($rows[$paused->public_id]['status'])->toBe('paused')
        ->and($rows[$theirs->public_id]['ownerInitials'])->toBe('TT')
        ->and($rows[$parent->public_id]['children'][0]['ownerInitials'])->toBe('TT');
});

it('reads all the people of the rows in two queries', function () {
    foreach (User::factory()->count(5)->create() as $teammate) {
        $parent = Thread::factory()->create(['created_by_user_id' => $teammate->id]);
        Thread::factory()->child($parent)->create(['created_by_user_id' => $teammate->id]);
    }

    DB::enableQueryLog();
    ThreadList::for($this->user, ThreadListFilter::Everyone);
    $userQueries = collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], 'from `users`') || str_contains($entry['query'], 'from "users"'));
    DB::disableQueryLog();

    expect($userQueries)->toHaveCount(2);
});

it('narrows by source and starter, with facets and a badge that ignore those filters', function () {
    $teammate = User::factory()->create(['name' => 'Tess Mate']);
    Thread::factory()->count(2)->create(['source' => ThreadSource::Slack, 'created_by_user_id' => null, 'starter_name' => 'Jane Doe']);
    listThread(['source' => ThreadSource::Linear, 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    Thread::factory()->create(['source' => ThreadSource::Sentry, 'created_by_user_id' => null]);
    $list = fn (array $sources, array $starters = []): array => ThreadList::for($this->user, ThreadListFilter::Everyone, null, $sources, $starters);
    $count = fn (array $sources, array $starters = []): int => count(listedIds($list($sources, $starters)));

    expect($count(['slack', 'linear']))->toBe(3)
        ->and($count(['slack'], ['name:Jane Doe']))->toBe(2)
        ->and($count(['slack'], ['yak']))->toBe(0)
        ->and($count(['nope']))->toBe(0)
        ->and($count([], ['nope']))->toBe(0);

    $slack = $list(['slack']);
    expect($slack['needsYou'])->toBe([])
        ->and($slack['needsYouCount'])->toBe(1)
        ->and($slack['facets']['sources'])->toBe([
            ['key' => 'slack', 'label' => 'Slack', 'count' => 2],
            ['key' => 'linear', 'label' => 'Linear', 'count' => 1],
            ['key' => 'sentry', 'label' => 'Sentry', 'count' => 1],
        ])
        ->and(array_column($slack['facets']['starters'], 'key'))->toBe(['user:' . $this->user->id, 'name:Jane Doe', 'yak']);

    // A picked key without a row stays in the facets, so it can be unpicked.
    $facets = ThreadList::for($this->user, ThreadListFilter::Closed, null, ['slack', 'nope'], ['user:' . $teammate->id, 'name:Jane Doe', 'yak', 'user:999999'])['facets'];
    expect($facets['sources'])->toBe([['key' => 'slack', 'label' => 'Slack', 'count' => 0]])
        ->and($facets['starters'])->toHaveCount(3)
        ->and($facets['starters'][0])->toMatchArray(['key' => 'user:' . $teammate->id, 'name' => 'Tess Mate', 'count' => 0])
        ->and($facets['starters'][1])->toBe(['key' => 'name:Jane Doe', 'name' => 'Jane Doe', 'avatarUrl' => null, 'count' => 0])
        ->and($facets['starters'][2])->toBe(['key' => 'yak', 'name' => 'Yak', 'avatarUrl' => null, 'count' => 0]);
});

it('puts blocked and failed threads under needs you, in the words of their page', function () {
    $task = fn (Thread $thread, array $attributes) => YakTask::factory()->create(['thread_id' => $thread->id, ...$attributes]);
    $asking = listThread();
    $task($asking, ['status' => TaskStatus::AwaitingClarification]);
    $expired = listThread(['blocked_reason' => ThreadBlockReason::AccountExpired]);
    $blocked = [
        'Usage limit reached' => listThread(['blocked_reason' => ThreadBlockReason::UsageLimit]),
        'A credential was exposed' => listThread(['blocked_reason' => ThreadBlockReason::CredentialExposure]),
        'Rebuilding the sandbox stopped' => listThread(['blocked_reason' => ThreadBlockReason::RestoreFailed]),
        'The repository is public now' => listThread(['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic]),
    ];
    $failed = listThread();
    $task($failed, ['status' => TaskStatus::Failed, 'error_log' => 'Sandbox exec failed (exit 1): Error: Instance is frozen']);
    $overloaded = listThread();
    $task($overloaded, ['status' => TaskStatus::Failed, 'error_log' => 'API Error: 529 Overloaded', 'stop_summary' => "Claude's API was overloaded for 35 minutes."]);
    $retried = listThread();
    $task($retried, ['status' => TaskStatus::Failed]);
    $task($retried, ['status' => TaskStatus::Success]);

    $list = ThreadList::for($this->user);
    $rows = array_column($list['needsYou'], null, 'id');

    expect($list['needsYouCount'])->toBe(8)
        ->and($rows[$asking->public_id])->toMatchArray(['needsYouReason' => 'question', 'needsYouLabel' => 'Asked you a question'])
        ->and($rows[$expired->public_id])->toMatchArray(['needsYouReason' => 'blocked', 'needsYouLabel' => 'Your token stopped working', 'status' => 'blocked'])
        ->and($rows[$failed->public_id])->toMatchArray(['needsYouReason' => 'blocked', 'needsYouLabel' => 'Failed', 'needsYouDetail' => 'Sandbox exec failed (exit 1): Error: Instance is frozen'])
        ->and($rows[$overloaded->public_id]['needsYouDetail'])->toBe("Claude's API was overloaded for 35 minutes.")
        ->and(array_column($list['threads'], 'id'))->toBe([$retried->public_id]);

    expect(ThreadList::rowFor($this->user, $overloaded)['needsYouDetail'])->toBe("Claude's API was overloaded for 35 minutes.");

    foreach ($blocked as $detail => $thread) {
        expect($rows[$thread->public_id])->toMatchArray(['needsYouLabel' => 'Blocked', 'needsYouDetail' => $detail]);
    }
});

it('names what a thread waits on a person for, on its row and on the row of its parent', function () {
    $waiting = [
        'co_owner' => ['Waiting for your co-owner decision', 'Decide as co-owner'],
        'early_warning' => ['Pick a co-owner or decline', 'Pick a co-owner or decline'],
        'repository_question' => ['Which repository?', 'Which repository?'],
    ];
    $threads = array_map(fn (string $reason): Thread => threadWaitingOn($reason, $this->user), array_combine(array_keys($waiting), array_keys($waiting)));

    $mine = ThreadList::for($this->user);
    $rows = array_column($mine['needsYou'], null, 'id');

    expect($mine['needsYouCount'])->toBe(3);
    foreach ($waiting as $reason => [$label]) {
        expect($rows[$threads[$reason]->public_id])->toMatchArray(['needsYouReason' => $reason, 'needsYouLabel' => $label]);
    }

    // A thread without a repository still answers to the source and starter filters.
    $question = $threads['repository_question']->public_id;
    $ids = fn (array $sources, array $starters): array => listedIds(ThreadList::for($this->user, ThreadListFilter::Everyone, null, $sources, $starters));
    expect($ids(['slack'], []))->toContain($question)
        ->and($ids(['linear'], []))->not->toContain($question)
        ->and($ids([], ['user:' . $this->user->id]))->toContain($question)
        ->and($ids([], ['yak']))->not->toContain($question);

    $parents = [];
    foreach ($threads as $reason => $child) {
        $parents[$reason] = listThread();
        $child->forceFill(['parent_thread_id' => $parents[$reason]->id, 'root_thread_id' => $parents[$reason]->id])->save();
    }
    $rows = array_column(ThreadList::for($this->user, ThreadListFilter::Everyone)['needsYou'], null, 'id');

    foreach ($waiting as $reason => [, $label]) {
        expect($rows[$parents[$reason]->public_id])->toMatchArray(['needsYouReason' => $reason, 'needsYouLabel' => "{$threads[$reason]->refresh()->shortName()}: {$label}"]);
    }
});

it('runs no further query for more threads that wait on a person', function () {
    threadWaitingOn('co_owner', $this->user);
    threadWaitingOn('repository_question', $this->user);

    DB::enableQueryLog();
    ThreadList::for($this->user, ThreadListFilter::Everyone);
    $baseline = count(DB::getQueryLog());

    foreach (['co_owner', 'early_warning', 'repository_question'] as $reason) {
        threadWaitingOn($reason, $this->user);
    }

    DB::flushQueryLog();
    ThreadList::for($this->user, ThreadListFilter::Everyone);

    expect(count(DB::getQueryLog()))->toBe($baseline);
    DB::disableQueryLog();
});

it('never asks for a person on a closed thread', function () {
    $legacy = threadWaitingOn('co_owner', $this->user);
    $legacy->forceFill(['is_legacy' => true, 'status' => ThreadStatus::Closed])->saveQuietly();
    $continued = threadWaitingOn('early_warning', $this->user);
    $continued->forceFill(['status' => ThreadStatus::Closed, 'continued_from_thread_id' => $legacy->id])->saveQuietly();

    $closed = ThreadList::for($this->user, ThreadListFilter::Closed);

    expect($closed['needsYou'])->toBe([])
        ->and($closed['needsYouCount'])->toBe(0)
        ->and(ThreadList::for($this->user, ThreadListFilter::Everyone)['needsYou'])->toBe([])
        ->and(listedIds($closed))->toContain($legacy->public_id, $continued->public_id);
});

it('nests the open sub-threads under their parent and counts the ones that need you', function () {
    $parent = listThread();
    $asking = Thread::factory()->count(2)->child($parent)->create();
    foreach ($asking as $child) {
        YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::AwaitingClarification]);
    }
    Thread::factory()->child($parent)->closed()->create();
    $closedParent = Thread::factory()->closed()->create(['created_by_user_id' => $this->user->id]);
    Thread::factory()->child($closedParent)->create(['created_by_user_id' => $this->user->id]);

    $list = ThreadList::for($this->user);

    expect(listedIds($list))->toBe([$parent->public_id])
        ->and($list['needsYouCount'])->toBe(1)
        ->and($list['needsYou'][0]['needsYouLabel'])->toBe('2 sub-threads need you')
        ->and(collect($list['needsYou'][0]['children'])->pluck('id')->sort()->values()->all())->toBe($asking->pluck('public_id')->sort()->values()->all())
        ->and($list['needsYou'][0]['children'][0]['needsYouReason'])->toBe('question')
        ->and(listedIds(ThreadList::for($this->user, ThreadListFilter::Everyone)))->toBe([$parent->public_id]);
});

it('sorts by last activity, a thread just started first, and groups by today, this week and older', function () {
    $at = fn (?string $lastActivity, array $attributes = []): string => listThread(['last_activity_at' => $lastActivity, ...$attributes])->public_id;
    $older = $at('2026-11-05 12:00:00');
    $none = $at(null, ['created_at' => '2026-10-29 12:00:00']);
    $today = $at('2026-11-19 01:00:00');
    $week = $at('2026-11-16 01:00:00');
    $started = $at(null);

    $rows = ThreadList::for($this->user)['threads'];

    expect(array_column($rows, 'id'))->toBe([$started, $today, $week, $older, $none])
        ->and(array_column($rows, 'group'))->toBe(['today', 'today', 'this_week', 'older', 'older'])
        ->and($rows[4]['lastActivityAt'])->toBeNull();
});

it('keeps open threads of the sidebar in the order they started, and closed ones in the order of their activity', function (string $status, ThreadListFilter $filter) {
    $older = listThread(['status' => $status, 'created_at' => now()->subDays(2), 'last_activity_at' => now()]);
    $newer = listThread(['status' => $status, 'created_at' => now()->subDay(), 'last_activity_at' => now()->subHours(3)]);

    $rows = ThreadList::for($this->user, $filter, withSidebarExtras: true)['threads'];

    if ($status === 'open') {
        expect(array_column($rows, 'id'))->toBe([$newer->public_id, $older->public_id])
            ->and($rows[0]['startedAt'])->toBe($newer->created_at->toIso8601String());
    } else {
        expect(array_column($rows, 'id'))->toBe([$older->public_id, $newer->public_id])
            ->and($rows[0])->not->toHaveKey('startedAt');
    }
})->with([
    'open' => ['open', ThreadListFilter::Mine],
    'closed' => ['closed', ThreadListFilter::Closed],
]);

it('names the step Yak is at only while it works', function () {
    $thread = listThread(['steps' => [['title' => 'Read the code', 'state' => 'done'], ['title' => 'Write the export', 'state' => 'active']]]);
    $run = runFor($thread, TurnState::Running);

    expect(ThreadList::rowFor($this->user, $thread)['step'])->toBe('Write the export');

    $run->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);

    expect(ThreadList::rowFor($this->user, $thread)['step'])->toBeNull();
});

it('says what a thread was started for, and leaves that to the main thread for a sub-thread', function () {
    $start = function (TaskMode $mode, array $attributes = []): Thread {
        $thread = listThread($attributes);
        YakTask::factory()->create(['thread_id' => $thread->id, 'mode' => $mode]);

        return $thread;
    };
    $change = $start(TaskMode::Fix);
    $research = $start(TaskMode::Research);
    $idea = $start(TaskMode::Fix, ['is_idea' => true]);
    $subThread = $start(TaskMode::Research, ['parent_thread_id' => $change->id, 'root_thread_id' => $change->id]);
    $withoutTask = listThread();

    $rows = listedRows(ThreadList::for($this->user));

    expect(ThreadList::rowFor($this->user, $research)['workType'])->toBe('research');
    expect($rows[$change->public_id]['workType'])->toBe('change')
        ->and($rows[$research->public_id]['workType'])->toBe('research')
        ->and($rows[$idea->public_id]['workType'])->toBe('idea')
        ->and($rows[$withoutTask->public_id]['workType'])->toBe('change')
        ->and(collect($rows[$change->public_id]['children'])->firstWhere('id', $subThread->public_id)['workType'])->toBeNull();
});
