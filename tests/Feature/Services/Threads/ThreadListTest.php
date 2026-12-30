<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadList;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

function listedIds(array $list): array
{
    return array_merge(array_column($list['needsYou'], 'id'), array_column($list['threads'], 'id'));
}

function runFor(Thread $thread, TurnState $state, array $attributes = []): TaskRun
{
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id]);

    return TaskRun::factory()->create(array_merge([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'turn_state' => $state,
    ], $attributes));
}

test('mine lists threads the user started or took part in, not unattended threads on repos they used', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $created = Thread::factory()->create(['created_by_user_id' => $user->id, 'repo' => 'acme/widgets']);
    $driven = Thread::factory()->create(['created_by_user_id' => $other->id]);
    runFor($driven, TurnState::Completed, ['driver_user_id' => $user->id, 'finished_at' => now()->subDay()]);
    $started = Thread::factory()->create(['created_by_user_id' => $other->id]);
    YakTask::factory()->create(['thread_id' => $started->id, 'started_by_user_id' => $user->id]);
    $unattendedSameRepo = Thread::factory()->create(['created_by_user_id' => null, 'repo' => 'acme/widgets']);
    $foreign = Thread::factory()->create(['created_by_user_id' => $other->id]);

    $ids = listedIds(ThreadList::for($user));

    expect($ids)->toContain($created->public_id, $driven->public_id, $started->public_id)
        ->not->toContain($unattendedSameRepo->public_id, $foreign->public_id);
});

test('everyone filter lists all open team threads', function () {
    $user = User::factory()->create();
    $a = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);
    $b = Thread::factory()->create(['created_by_user_id' => null]);

    expect(listedIds(ThreadList::for($user, ThreadListFilter::Everyone)))->toContain($a->public_id, $b->public_id);
});

test('closed threads are never listed', function () {
    $user = User::factory()->create();
    Thread::factory()->closed()->create(['created_by_user_id' => $user->id]);

    expect(listedIds(ThreadList::for($user, ThreadListFilter::Everyone)))->toBe([]);
});

test('a finished unseen turn marks the row unread and stays out of needsYou', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    runFor($thread, TurnState::Completed, ['finished_at' => now()->subHour()]);

    $list = ThreadList::for($user);
    expect($list['needsYou'])->toBe([])
        ->and($list['needsYouCount'])->toBe(0)
        ->and($list['threads'][0]['isUnread'])->toBeTrue();

    ThreadView::create(['user_id' => $user->id, 'thread_id' => $thread->id, 'last_seen_at' => now()]);

    expect(ThreadList::for($user)['threads'][0]['isUnread'])->toBeFalse();
});

test('a teammate thread the viewer never opened is not unread, the viewer\'s own is', function () {
    $user = User::factory()->create();
    $teammate = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);
    $own = Thread::factory()->create(['created_by_user_id' => $user->id]);
    runFor($teammate, TurnState::Completed, ['finished_at' => now()->subHour()]);
    runFor($own, TurnState::Completed, ['finished_at' => now()->subHour()]);

    $rows = collect(ThreadList::for($user, ThreadListFilter::Everyone)['threads'])->keyBy('id');

    expect($rows[$teammate->public_id]['isUnread'])->toBeFalse()->and($rows[$own->public_id]['isUnread'])->toBeTrue();
});

test('a teammate thread the viewer opened before the turn finished is unread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);
    ThreadView::create(['user_id' => $user->id, 'thread_id' => $thread->id, 'last_seen_at' => now()->subHours(2)]);
    runFor($thread, TurnState::Completed, ['finished_at' => now()->subHour()]);

    expect(ThreadList::for($user, ThreadListFilter::Everyone)['threads'][0]['isUnread'])->toBeTrue();
});

test('a closed thread with an unseen finished run is not unread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->closed()->create(['created_by_user_id' => $user->id]);
    runFor($thread, TurnState::Completed, ['finished_at' => now()->subHour()]);

    expect(ThreadList::for($user, ThreadListFilter::Closed)['threads'][0]['isUnread'])->toBeFalse();
});

test('an unread sub-thread marks its parent unread', function () {
    $user = User::factory()->create();
    $parent = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $child = Thread::factory()->child($parent)->create(['created_by_user_id' => $user->id]);
    runFor($child, TurnState::Completed, ['finished_at' => now()->subHour()]);

    $row = ThreadList::for($user)['threads'][0];

    expect($row['isUnread'])->toBeTrue()->and($row['children'][0]['isUnread'])->toBeTrue();
});

test('repository research threads are never listed', function () {
    $user = User::factory()->create();
    Thread::factory()->create(['created_by_user_id' => $user->id, 'source' => ThreadSource::RepositoryResearch]);

    foreach ([ThreadListFilter::Mine, ThreadListFilter::Everyone, ThreadListFilter::Closed] as $filter) {
        expect(listedIds(ThreadList::for($user, $filter)))->toBe([]);
    }

    expect(ThreadList::for($user)['hasAnyThreads'])->toBeFalse();
});

test('rows carry source and starter', function () {
    $user = User::factory()->create(['avatar_url' => 'https://example.test/a.png']);
    $outsider = Thread::factory()->create(['source' => ThreadSource::Slack, 'created_by_user_id' => null, 'starter_name' => 'Jane Doe']);
    $own = Thread::factory()->create(['created_by_user_id' => $user->id]);

    $byId = collect(ThreadList::for($user, ThreadListFilter::Everyone)['threads'])->keyBy('id');

    expect($byId[$outsider->public_id]['source']['key'])->toBe('slack')
        ->and($byId[$outsider->public_id]['source']['label'])->toBe('Slack')
        ->and($byId[$outsider->public_id]['starter'])->toBe(['key' => 'name:Jane Doe', 'name' => 'Jane Doe', 'avatarUrl' => null])
        ->and($byId[$own->public_id]['starter']['key'])->toBe('user:' . $user->id)
        ->and($byId[$own->public_id]['starter']['avatarUrl'])->toBe('https://example.test/a.png');
});

function seedFacetThreads(User $viewer): void
{
    Thread::factory()->count(2)->create(['source' => ThreadSource::Slack, 'created_by_user_id' => null, 'starter_name' => 'Jane Doe']);
    Thread::factory()->create(['source' => ThreadSource::Linear, 'created_by_user_id' => $viewer->id]);
    Thread::factory()->create(['source' => ThreadSource::Sentry, 'created_by_user_id' => null]);
}

test('facets count the tab before source and starter filters, viewer first and yak last', function () {
    $viewer = User::factory()->create();
    seedFacetThreads($viewer);

    $facets = ThreadList::for($viewer, ThreadListFilter::Everyone, null, ['slack'])['facets'];

    expect($facets['sources'])->toBe([
        ['key' => 'slack', 'label' => 'Slack', 'count' => 2],
        ['key' => 'linear', 'label' => 'Linear', 'count' => 1],
        ['key' => 'sentry', 'label' => 'Sentry', 'count' => 1],
    ])->and(array_column($facets['starters'], 'key'))->toBe(['user:' . $viewer->id, 'name:Jane Doe', 'yak']);
});

test('source and starter filters narrow the rows: or inside a group, and across groups', function () {
    $viewer = User::factory()->create();
    seedFacetThreads($viewer);
    $count = fn (array $sources, array $starters): int => count(ThreadList::for($viewer, ThreadListFilter::Everyone, null, $sources, $starters)['threads']);

    expect($count(['slack', 'linear'], []))->toBe(3)
        ->and($count(['slack'], ['name:Jane Doe']))->toBe(2)
        ->and($count(['slack'], ['yak']))->toBe(0);
});

test('an unknown source or starter key gives an empty list', function () {
    $viewer = User::factory()->create();
    seedFacetThreads($viewer);

    foreach ([[['nope'], []], [[], ['nope']]] as [$sources, $starters]) {
        $list = ThreadList::for($viewer, ThreadListFilter::Everyone, null, $sources, $starters);
        expect($list['starred'])->toBe([])->and($list['needsYou'])->toBe([])->and($list['threads'])->toBe([]);
    }
});

test('needsYouCount ignores source and starter filters', function () {
    $viewer = User::factory()->create();
    Thread::factory()->create(['created_by_user_id' => $viewer->id, 'source' => ThreadSource::Slack, 'blocked_reason' => ThreadBlockReason::UsageLimit]);

    $list = ThreadList::for($viewer, ThreadListFilter::Mine, null, ['linear']);

    expect($list['needsYou'])->toBe([])->and($list['needsYouCount'])->toBe(1);
});

test('facets list a picked source and starter that have no rows, with count 0', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create(['name' => 'Tess Mate']);

    $facets = ThreadList::for($viewer, ThreadListFilter::Closed, null, ['slack', 'nope'], ['user:' . $teammate->id, 'name:Jane Doe', 'yak', 'user:999999'])['facets'];

    expect($facets['sources'])->toBe([['key' => 'slack', 'label' => 'Slack', 'count' => 0]])
        ->and($facets['starters'])->toHaveCount(3)
        ->and($facets['starters'][0])->toMatchArray(['key' => 'user:' . $teammate->id, 'name' => 'Tess Mate', 'count' => 0])
        ->and($facets['starters'][1])->toBe(['key' => 'name:Jane Doe', 'name' => 'Jane Doe', 'avatarUrl' => null, 'count' => 0])
        ->and($facets['starters'][2])->toBe(['key' => 'yak', 'name' => 'Yak', 'avatarUrl' => null, 'count' => 0]);
});

test('facets leave out a private thread the viewer may not see', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    Thread::factory()->private($teammate)->create(['created_by_user_id' => null, 'source' => ThreadSource::Slack, 'starter_name' => 'Secret Person']);
    Thread::factory()->create(['created_by_user_id' => $viewer->id, 'source' => ThreadSource::Slack]);

    $facets = ThreadList::for($viewer, ThreadListFilter::Everyone)['facets'];

    expect(json_encode($facets))->not->toContain('Secret Person')
        ->and($facets['sources'][0]['count'])->toBe(1);
});

test('origin fields add no query per row', function () {
    $viewer = User::factory()->create();

    foreach (User::factory()->count(5)->create() as $teammate) {
        $parent = Thread::factory()->create(['created_by_user_id' => $teammate->id]);
        Thread::factory()->child($parent)->create(['created_by_user_id' => $teammate->id]);
    }

    DB::enableQueryLog();
    ThreadList::for($viewer, ThreadListFilter::Everyone);
    $userQueries = collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], 'from `users`') || str_contains($entry['query'], 'from "users"'));
    DB::disableQueryLog();

    expect($userQueries)->toHaveCount(2);
});

test('a question and a blocked thread land in needsYou with their labels', function () {
    $user = User::factory()->create();
    $asking = Thread::factory()->create(['created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $asking->id, 'status' => TaskStatus::AwaitingClarification]);
    $expired = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::AccountExpired]);
    $limited = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::UsageLimit]);

    $list = ThreadList::for($user);
    $byId = collect($list['needsYou'])->keyBy('id');

    expect($list['needsYouCount'])->toBe(3)
        ->and($byId[$asking->public_id]['needsYouReason'])->toBe('question')
        ->and($byId[$asking->public_id]['needsYouLabel'])->toBe('Asked you a question')
        ->and($byId[$expired->public_id]['needsYouReason'])->toBe('blocked')
        ->and($byId[$expired->public_id]['needsYouLabel'])->toBe('Your token stopped working')
        ->and($byId[$expired->public_id]['status'])->toBe('blocked')
        ->and($byId[$limited->public_id]['needsYouLabel'])->toBe('Blocked');
});

test('rows sort by last activity with null last and bucket into today, this week, older', function () {
    $this->travelTo(now()->startOfWeek()->addDays(3)->setTime(12, 0));
    $user = User::factory()->create();
    $mk = fn (?CarbonInterface $at) => Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => $at])->public_id;

    $older = $mk(now()->subWeeks(2));
    $none = Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => null, 'created_at' => now()->subWeeks(3)])->public_id;
    $today = $mk(now()->startOfDay()->addHour());
    $week = $mk(now()->startOfWeek()->addHour());

    $rows = ThreadList::for($user)['threads'];

    expect(array_column($rows, 'id'))->toBe([$today, $week, $older, $none])
        ->and(array_column($rows, 'group'))->toBe(['today', 'this_week', 'older', 'older'])
        ->and($rows[3]['lastActivityAt'])->toBeNull();
});

test('open threads in the sidebar keep their place when an older one has new activity', function () {
    $user = User::factory()->create();
    $older = Thread::factory()->create(['created_by_user_id' => $user->id, 'created_at' => now()->subDays(2), 'last_activity_at' => now()]);
    $newer = Thread::factory()->create(['created_by_user_id' => $user->id, 'created_at' => now()->subDay(), 'last_activity_at' => now()->subHours(3)]);

    $rows = ThreadList::for($user, withSidebarExtras: true)['threads'];

    expect(array_column($rows, 'id'))->toBe([$newer->public_id, $older->public_id])
        ->and($rows[0]['startedAt'])->toBe($newer->created_at->toIso8601String());
});

test('closed threads in the sidebar keep the order of their last activity', function () {
    $user = User::factory()->create();
    $older = Thread::factory()->create(['created_by_user_id' => $user->id, 'status' => 'closed', 'created_at' => now()->subDays(2), 'last_activity_at' => now()]);
    $newer = Thread::factory()->create(['created_by_user_id' => $user->id, 'status' => 'closed', 'created_at' => now()->subDay(), 'last_activity_at' => now()->subHours(3)]);

    $rows = ThreadList::for($user, ThreadListFilter::Closed, withSidebarExtras: true)['threads'];

    expect(array_column($rows, 'id'))->toBe([$older->public_id, $newer->public_id])
        ->and($rows[0])->not->toHaveKey('startedAt');
});

test('a thread that was just started comes before threads with older activity', function () {
    $user = User::factory()->create();
    $earlier = Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => now()->subHour()]);
    $started = Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => null]);

    expect(array_column(ThreadList::for($user)['threads'], 'id'))->toBe([$started->public_id, $earlier->public_id]);
});

test('a thread with no runs and no activity renders as stopped', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'last_activity_at' => null]);

    expect(ThreadList::for($user)['threads'][0])->toMatchArray([
        'id' => $thread->public_id,
        'title' => $thread->title,
        'repo' => 'acme/widgets',
        'status' => 'stopped',
        'needsYouReason' => null,
        'needsYouLabel' => null,
        'isPrivate' => false,
        'isShared' => false,
        'isUnattended' => false,
        'lastActivityAt' => null,
        'group' => 'today',
        'children' => [],
    ]);
});

test('status follows the latest run, then blocked, then paused', function () {
    $user = User::factory()->create();
    $running = Thread::factory()->create(['created_by_user_id' => $user->id]);
    runFor($running, TurnState::Completed);
    runFor($running, TurnState::WaitingForSandbox);
    $paused = Thread::factory()->paused()->create(['created_by_user_id' => $user->id]);
    $unattended = Thread::factory()->create(['created_by_user_id' => null, 'repo' => 'acme/widgets']);

    $byId = collect(ThreadList::for($user, ThreadListFilter::Everyone)['threads'])->keyBy('id');

    expect($byId[$running->public_id]['status'])->toBe('running')
        ->and($byId[$paused->public_id]['status'])->toBe('paused')
        ->and($byId[$unattended->public_id]['isUnattended'])->toBeTrue();
});

test('owner initials are null for the viewer and set for a teammate', function () {
    $user = User::factory()->create(['name' => 'Vera Viewer']);
    $teammate = User::factory()->create(['name' => 'Tina Teammate']);
    $own = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $theirs = Thread::factory()->create(['created_by_user_id' => $teammate->id]);
    $unattended = Thread::factory()->create(['created_by_user_id' => null]);

    $byId = collect(ThreadList::for($user, ThreadListFilter::Everyone)['threads'])->keyBy('id');

    expect($byId[$own->public_id]['ownerInitials'])->toBeNull()
        ->and($byId[$theirs->public_id]['ownerInitials'])->toBe('TT')
        ->and($byId[$unattended->public_id]['ownerInitials'])->toBeNull();
});

test('owner initials cover nested children', function () {
    $user = User::factory()->create();
    $teammate = User::factory()->create(['name' => 'Tina Teammate']);
    $parent = Thread::factory()->create(['created_by_user_id' => $user->id]);
    Thread::factory()->child($parent)->create(['created_by_user_id' => $teammate->id]);

    expect(ThreadList::for($user)['threads'][0]['children'][0]['ownerInitials'])->toBe('TT');
});

test('owner initials need one user query regardless of row count', function () {
    $user = User::factory()->create();
    $teammates = User::factory()->count(5)->create();

    foreach ($teammates as $teammate) {
        Thread::factory()->create(['created_by_user_id' => $teammate->id]);
    }

    DB::enableQueryLog();
    ThreadList::for($user, ThreadListFilter::Everyone);
    $userQueries = collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], 'from `users`') || str_contains($entry['query'], 'from "users"'));
    DB::disableQueryLog();

    expect($userQueries)->toHaveCount(1);
});

test('a private thread of another user never leaks its owner initials', function () {
    $user = User::factory()->create();
    $secretOwner = User::factory()->create(['name' => 'Zed Zebra']);
    $hidden = Thread::factory()->private($secretOwner)->create(['created_by_user_id' => $secretOwner->id]);
    $visible = Thread::factory()->create(['created_by_user_id' => User::factory()->create(['name' => 'Tina Teammate'])->id]);

    $list = ThreadList::for($user, ThreadListFilter::Everyone);

    expect(listedIds($list))->not->toContain($hidden->public_id)->toContain($visible->public_id)
        ->and(json_encode($list))->not->toContain('ZZ')->not->toContain('Zed')
        ->and(collect($list['threads'])->firstWhere('id', $visible->public_id)['ownerInitials'])->toBe('TT');
});

test('the started by yak filter lists only threads without a human creator', function () {
    $user = User::factory()->create();
    $mine = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $teammate = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);
    $fromChannel = Thread::factory()->create(['created_by_user_id' => null]);

    $ids = listedIds(ThreadList::for($user, ThreadListFilter::StartedByYak));

    expect($ids)->toBe([$fromChannel->public_id])->not->toContain($mine->public_id, $teammate->public_id);
});

test('hasAnyThreads is false when nothing is visible and true once a thread exists under any filter', function () {
    $user = User::factory()->create();
    $secretOwner = User::factory()->create();
    Thread::factory()->private($secretOwner)->create(['created_by_user_id' => $secretOwner->id]);

    foreach (ThreadListFilter::cases() as $filter) {
        expect(ThreadList::for($user, $filter)['hasAnyThreads'])->toBeFalse();
    }

    Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);

    foreach (ThreadListFilter::cases() as $filter) {
        expect(ThreadList::for($user, $filter)['hasAnyThreads'])->toBeTrue();
    }

    expect(ThreadList::for($user, ThreadListFilter::Mine, 'no such thread')['hasAnyThreads'])->toBeTrue();
});

function threadWaitingOn(string $reason, User $viewer): Thread
{
    $requester = User::factory()->create();

    if ($reason === 'co_owner') {
        $task = YakTask::factory()->awaitingCoOwner()->create(['started_by_user_id' => $requester->id]);
        CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$viewer->id], 'status' => CoOwnerRequestStatus::Pending]);
    } elseif ($reason === 'early_warning') {
        $task = YakTask::factory()->create(['started_by_user_id' => $viewer->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    } else {
        $repository = Repository::factory()->create(['is_active' => true]);
        $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => $viewer->id, 'clarification_options' => [$repository->slug]]);
        app(ThreadFactory::class)->forRequestWithoutRepository($task);
    }

    return Thread::query()->findOrFail($task->fresh()->thread_id);
}

test('mine lists a thread that waits for the viewer as co-owner, and counts it', function () {
    $user = User::factory()->create();
    $thread = threadWaitingOn('co_owner', $user);

    $list = ThreadList::for($user, ThreadListFilter::Mine);

    expect(array_column($list['needsYou'], 'id'))->toBe([$thread->public_id])
        ->and($list['needsYouCount'])->toBe(1);
});

test('a thread waiting on a person lands under needs you with the reason', function (string $reason, string $label) {
    $user = User::factory()->create();
    $thread = threadWaitingOn($reason, $user);

    $row = ThreadList::for($user, ThreadListFilter::Everyone)['needsYou'][0];

    expect($row['id'])->toBe($thread->public_id)
        ->and($row['needsYouReason'])->toBe($reason)
        ->and($row['needsYouLabel'])->toBe($label);
})->with([
    ['co_owner', 'Waiting for your co-owner decision'],
    ['early_warning', 'Pick a co-owner or decline'],
    ['repository_question', 'Which repository?'],
]);

test('a parent names the sub-thread that needs the viewer and says why', function (string $reason, string $label) {
    $user = User::factory()->create();
    $child = threadWaitingOn($reason, $user);
    $parent = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $child->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();

    $row = ThreadList::for($user, ThreadListFilter::Everyone)['needsYou'][0];

    expect($row['id'])->toBe($parent->public_id)
        ->and($row['needsYouReason'])->toBe($reason)
        ->and($row['needsYouLabel'])->toBe("{$child->refresh()->shortName()}: {$label}");
})->with([
    ['co_owner', 'Decide as co-owner'],
    ['early_warning', 'Pick a co-owner or decline'],
    ['repository_question', 'Which repository?'],
]);

test('the reasons add at most two queries however many rows there are', function () {
    $user = User::factory()->create();
    threadWaitingOn('co_owner', $user);
    threadWaitingOn('repository_question', $user);

    DB::enableQueryLog();
    ThreadList::for($user, ThreadListFilter::Everyone);
    $baseline = count(DB::getQueryLog());

    foreach (['co_owner', 'early_warning', 'repository_question', 'co_owner', 'early_warning'] as $reason) {
        threadWaitingOn($reason, $user);
    }

    DB::flushQueryLog();
    ThreadList::for($user, ThreadListFilter::Everyone);

    expect(count(DB::getQueryLog()))->toBe($baseline);
});

test('a closed legacy thread and a closed continued thread never land under needs you', function () {
    $user = User::factory()->create();
    $legacy = threadWaitingOn('co_owner', $user);
    $legacy->forceFill(['is_legacy' => true, 'status' => ThreadStatus::Closed])->saveQuietly();
    $continued = threadWaitingOn('early_warning', $user);
    $continued->forceFill(['status' => ThreadStatus::Closed, 'continued_from_thread_id' => $legacy->id])->saveQuietly();

    $closed = ThreadList::for($user, ThreadListFilter::Closed);
    $open = ThreadList::for($user, ThreadListFilter::Everyone);

    expect($closed['needsYou'])->toBe([])->and($closed['needsYouCount'])->toBe(0)
        ->and($open['needsYou'])->toBe([])
        ->and(listedIds($closed))->toContain($legacy->public_id, $continued->public_id);
});

it('labels an awaiting-clarification thread without a repository as asking which repository', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $user->id, 'clarification_options' => ['acme/web']]);
    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);

    $row = collect(ThreadList::for($user, ThreadListFilter::Everyone)['needsYou'])->firstWhere('id', $thread->public_id);

    expect($row['needsYouLabel'])->toBe('Which repository?');
});

it('still applies the source and starter filters to a thread without a repository', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/web', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'source' => 'slack', 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $user->id, 'clarification_options' => ['acme/web']]);
    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);
    $ids = fn (array $sources, array $starters): array => collect(ThreadList::for($user, ThreadListFilter::Everyone, null, $sources, $starters)['needsYou'])->pluck('id')->all();

    expect($ids(['slack'], []))->toContain($thread->public_id)
        ->and($ids(['linear'], []))->not->toContain($thread->public_id)
        ->and($ids([], ['user:' . $user->id]))->toContain($thread->public_id)
        ->and($ids([], ['yak']))->not->toContain($thread->public_id);
});

test('a thread whose latest task failed needs the viewer, with the error as its detail', function () {
    $user = User::factory()->create();
    $failed = Thread::factory()->create(['created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $failed->id, 'status' => TaskStatus::Failed, 'error_log' => 'Sandbox exec failed (exit 1): Error: Instance is frozen']);
    $retried = Thread::factory()->create(['created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $retried->id, 'status' => TaskStatus::Failed]);
    YakTask::factory()->create(['thread_id' => $retried->id, 'status' => TaskStatus::Success]);

    $list = ThreadList::for($user);
    $row = collect($list['needsYou'])->firstWhere('id', $failed->public_id);

    expect($list['needsYouCount'])->toBe(1)
        ->and($row['needsYouReason'])->toBe('blocked')
        ->and($row['needsYouLabel'])->toBe('Failed')
        ->and($row['needsYouDetail'])->toBe('Sandbox exec failed (exit 1): Error: Instance is frozen')
        ->and(array_column($list['threads'], 'id'))->toContain($retried->public_id);
});

it('says why Claude did not answer instead of the raw API error of a failed thread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Failed, 'error_log' => 'API Error: 529 Overloaded', 'stop_summary' => "Claude's API was overloaded for 35 minutes."]);

    expect(ThreadList::rowFor($user, $thread)['needsYouDetail'])->toBe("Claude's API was overloaded for 35 minutes.");
});

test('a row names the step Yak is at, only while it works', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'steps' => [
        ['title' => 'Read the code', 'state' => 'done'],
        ['title' => 'Write the export', 'state' => 'active'],
        ['title' => 'Test it', 'state' => 'pending'],
    ]]);
    $run = runFor($thread, TurnState::Running);

    expect(ThreadList::rowFor($user, $thread)['step'])->toBe('Write the export');

    $run->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);

    expect(ThreadList::rowFor($user, $thread)['step'])->toBeNull();
});

test('a blocked thread says what blocks it, in the words of its page', function (ThreadBlockReason $reason, string $detail) {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => $reason]);

    expect(ThreadList::rowFor($user, $thread))->toMatchArray(['needsYouLabel' => 'Blocked', 'needsYouDetail' => $detail]);
})->with([
    [ThreadBlockReason::UsageLimit, 'Usage limit reached'],
    [ThreadBlockReason::CredentialExposure, 'A credential was exposed'],
    [ThreadBlockReason::RestoreFailed, 'Rebuilding the sandbox stopped'],
    [ThreadBlockReason::RepositoryBecamePublic, 'The repository is public now'],
]);

test('a row says what the thread was started for, and a sub-thread leaves that to its main thread', function () {
    $user = User::factory()->create();
    $start = function (TaskMode $mode, array $attributes = []) use ($user): Thread {
        $thread = Thread::factory()->create(['created_by_user_id' => $user->id, ...$attributes]);
        YakTask::factory()->create(['thread_id' => $thread->id, 'mode' => $mode]);

        return $thread;
    };
    $change = $start(TaskMode::Fix);
    $research = $start(TaskMode::Research);
    $idea = $start(TaskMode::Fix, ['is_idea' => true]);
    $subThread = $start(TaskMode::Research, ['parent_thread_id' => $change->id, 'root_thread_id' => $change->id]);
    $withoutTask = Thread::factory()->create(['created_by_user_id' => $user->id]);

    $list = ThreadList::for($user);
    $rows = collect([...$list['needsYou'], ...$list['threads']])->keyBy('id');

    expect($rows[$change->public_id]['workType'])->toBe('change')
        ->and($rows[$research->public_id]['workType'])->toBe('research')
        ->and($rows[$idea->public_id]['workType'])->toBe('idea')
        ->and($rows[$withoutTask->public_id]['workType'])->toBe('change')
        ->and(ThreadList::rowFor($user, $research)['workType'])->toBe('research')
        ->and(collect($rows[$change->public_id]['children'])->firstWhere('id', $subThread->public_id)['workType'])->toBeNull();
});
