<?php

use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\ThreadWalkthrough;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\ThreadPlans;
use App\Services\Stacks\ChildOverrides;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackListing;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/PlanFamilyHelpers.php';

/** A sub-thread named `docs` whose one turn ended, made from rows alone. */
function endedSubThread(Thread $parent, array $attributes = [], array $repository = []): Thread
{
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo, ...$repository]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6), 'created_at' => now()->subMinutes(9)]);

    return $child;
}

/** @return array<string, mixed> */
function firstBoardRow(Thread $parent, ?User $viewer = null): array
{
    return ThreadBoardData::for($parent->refresh(), $viewer ?? User::factory()->create())['rows'][0];
}

function familyMessage(Thread $parent, StackThreadMessageKind $kind, Thread $from, Thread $to, string $text, int $minutesAgo = 6): StackThreadMessage
{
    return StackThreadMessage::query()->forceCreate(['root_thread_id' => $parent->id, 'from_thread_id' => $from->id, 'to_thread_id' => $to->id, 'kind' => $kind, 'text' => $text, 'created_at' => now()->subMinutes($minutesAgo)]);
}

it('shows one row for each part in merge order with its state, pull request and messages', function () {
    ['parent' => $parent, 'plan' => $plan, 'children' => ['api' => $api, 'site' => $site]] = builtPlan(['site', 'api']);
    // The site was written first and merges second.
    $plan->parts()->where('key', 'api')->update(['position' => 1]);
    $plan->parts()->where('key', 'site')->update(['position' => 2]);
    $plan->parts()->where('key', 'site')->update(['why' => 'The site needs the API first.', 'model' => 'opus', 'effort' => 'high', 'files' => ['mockup.html']]);
    ThreadRepository::query()->where('thread_id', $api->id)->update(['ci_status' => 'passing', 'additions' => 30, 'deletions' => 4, 'changed_files' => 3]);
    ThreadRepository::query()->where('thread_id', $site->id)->update(['pull_request_url' => null, 'pull_request_number' => null, 'pull_request_state' => null]);
    $api->forceFill(['steps' => [['title' => 'Write it', 'state' => 'done']], 'result_summary' => 'Added the export.', 'brief' => str_repeat('b', 400), 'model' => 'sonnet'])->save();
    familyMessage($parent, StackThreadMessageKind::Result, $api, $parent, 'Done.');
    familyMessage($parent, StackThreadMessageKind::Answer, $parent, $api, str_repeat('a', 400));
    $event = ThreadEvent::factory()->create(['thread_id' => $parent->id, 'sequence' => 41, 'created_at' => now()->subMinute()]);

    $board = ThreadBoardData::for($parent->refresh(), User::factory()->create());
    [$first, $second] = $board['rows'];

    expect($board)->toMatchArray(['isPlan' => true, 'headline' => 'Add the export', 'isWaitingForStart' => false, 'canStart' => false, 'totalCount' => 2, 'readyCount' => 1, 'anchorSequence' => $event->sequence, 'jointTest' => null])
        ->and($first)->toMatchArray(['key' => 'api', 'name' => 'Api', 'threadId' => $api->public_id, 'position' => 1, 'state' => 'ready', 'resultSummary' => 'Added the export.', 'repoIsPublic' => false, 'files' => [], 'steps' => [['title' => 'Write it', 'state' => 'done']], 'model' => 'sonnet'])
        ->and($first['pullRequest'])->toMatchArray(['number' => 2, 'state' => 'open', 'ciStatus' => 'passing', 'repo' => 'acme/app', 'additions' => 30, 'changedFiles' => 3])
        ->and($first['modelLabel'])->not->toBeNull()->not->toBe('sonnet')
        ->and(array_column($first['messages'], 'kind'))->toBe(['brief', 'result', 'answer'])
        ->and(array_column($first['messages'], 'direction'))->toBe(['sent', 'received', 'sent'])
        ->and($first['messages'][0]['text'])->toBe(str_repeat('b', 300) . '...')
        ->and($first['messages'][2]['text'])->toBe(str_repeat('a', 300) . '...')
        ->and($first['actions'])->toBe(['canRerun' => true, 'canEdit' => false, 'canLeaveOut' => false, 'canStop' => false, 'canOverride' => false])
        ->and($second)->toMatchArray(['key' => 'site', 'position' => 2, 'why' => 'The site needs the API first.', 'effort' => 'high', 'files' => ['mockup.html'], 'pullRequest' => null]);

    // Its first turn has not begun.
    $site->runs()->delete();

    expect(ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'][1]['state'])->toBe('starting');
});

it('keeps the board at its own place in each thread, also when it is read again', function () {
    $this->freezeSecond();
    $viewer = User::factory()->create();
    [$first, $second] = [Thread::factory()->create(), Thread::factory()->create()];
    $children = [];

    foreach ([[$first, 7], [$second, 12]] as [$parent, $sequence]) {
        $children[] = endedSubThread($parent, ['created_at' => now()->subMinutes(10)]);
        ThreadEvent::factory()->create(['thread_id' => $parent->id, 'sequence' => $sequence, 'created_at' => now()->subMinutes(11)]);
        ThreadEvent::factory()->create(['thread_id' => $parent->id, 'sequence' => $sequence + 1, 'created_at' => now()->subMinutes(5)]);
    }

    $place = fn (Thread $parent): ?int => ThreadBoardData::for($parent->refresh(), $viewer)['anchorSequence'];

    expect([$place($first), $place($second)])->toBe([7, 12])
        ->and([$place($first), $place($second)])->toBe([7, 12]);

    $children[0]->forceFill(['created_at' => now()->subMinutes(4)])->save();

    expect($place($first))->toBe(8);
});

it('shows a waiting plan as planned parts that a person can change and start', function () {
    $parent = planParent();
    $plan = ThreadPlan::factory()->create(['thread_id' => $parent->id, 'headline' => '']);
    foreach (['api', 'site'] as $index => $key) {
        $plan->parts()->create(['key' => $key, 'name' => ucfirst($key), 'title' => "Build {$key}", 'repo' => 'acme/app', 'brief' => "Do {$key}.", 'model' => 'opus', 'position' => $index + 1, 'merge_after' => []]);
    }

    $board = ThreadBoardData::for($parent->refresh(), User::factory()->create());

    expect($board)->toMatchArray(['headline' => null, 'isWaitingForStart' => true, 'canStart' => true, 'readyCount' => 0, 'jointTest' => null])
        ->and($board['rows'][0])->toMatchArray(['threadId' => null, 'state' => 'planned', 'stateText' => 'Not started', 'brief' => 'Do api.', 'model' => 'opus', 'messages' => [], 'spans' => [], 'startedAt' => null, 'seconds' => null])
        ->and($board['rows'][0]['actions'])->toBe(['canRerun' => false, 'canEdit' => true, 'canLeaveOut' => true, 'canStop' => false, 'canOverride' => false])
        ->and(array_column($board['rows'], 'state'))->toBe(['planned', 'planned']);

    $plan->update(['started_at' => now()]);
    $plan->parts()->where('key', 'site')->update(['start_error' => 'Install the app.']);
    $rows = ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'];

    expect(array_column($rows, 'state'))->toBe(['starting', 'failed'])
        ->and(array_column($rows, 'stateText'))->toBe(['Starting', 'Install the app.']);
});

it('gives sub-threads without a plan the same board, and no board to a plain thread or a sub-thread', function () {
    $parent = planParent();
    $child = endedSubThread($parent, ['title' => 'Write the docs'], ['merge_position' => 2, 'merge_reason' => 'Last.']);
    $viewer = User::factory()->create();

    $board = ThreadBoardData::for($parent->refresh(), $viewer);

    expect($board)->toMatchArray(['isPlan' => false, 'headline' => null, 'isWaitingForStart' => false, 'jointTest' => null, 'totalCount' => 1])
        ->and($board['rows'][0])->toMatchArray(['key' => 'docs', 'name' => 'Write the docs', 'position' => 2, 'why' => 'Last.', 'repo' => 'acme/app'])
        ->and($board['rows'][0]['actions']['canEdit'])->toBeFalse()
        ->and(ThreadBoardData::for(Thread::factory()->create(), $viewer))->toBeNull()
        ->and(ThreadBoardData::for($child, $viewer))->toBeNull();
});

it('leaks nothing of a private family to a person who cannot open it', function () {
    $owner = User::factory()->create();
    $parent = planParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    endedSubThread($parent, ['name' => 'secret']);
    // A part that has not started has no sub-thread that could hide it.
    ThreadPlan::factory()->create(['thread_id' => $parent->id])->parts()->create(['key' => 'rotate', 'name' => 'Rotate', 'title' => 'Rotate the leaked credentials', 'repo' => 'acme/app', 'brief' => 'Rotate them.', 'position' => 1, 'merge_after' => []]);
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get(route('threads.show', $parent))->assertForbidden();

    expect(ThreadBoardData::for($parent->refresh(), $stranger))->toBeNull();

    $this->actingAs($owner);

    expect(ThreadBoardData::for($parent->refresh(), $owner)['totalCount'])->toBe(2);
});

it('puts the board on the thread page with a fixed number of queries for any number of parts', function (bool $hasAnswers) {
    $countQueries = function (int $parts) use ($hasAnswers): int {
        ['parent' => $parent] = builtPlan(array_map(fn (int $number): string => "part{$number}", range(1, $parts)), hasPullRequests: false, parentAttributes: ['owner_user_id' => User::factory()->create()->id]);
        // One pull request that all parts share, whose checks have not answered. The review sections of the page read
        // each distinct pull request on its own, which this test does not cover.
        $hasAnswers || ThreadRepository::query()->whereIn('thread_id', Thread::query()->where('parent_thread_id', $parent->id)->select('id'))->update(['pull_request_url' => "https://github.com/acme/app/pull/{$parent->id}", 'pull_request_number' => $parent->id, 'pull_request_state' => 'open', 'ci_status' => null, 'ci_finished_at' => now()]);
        $this->actingAs(User::factory()->create());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('threads.show', $parent))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('board.totalCount', $parts)
            ->has('board.rows', $parts)
            // A tab of the previous release still reads these.
            ->where('publicReview', null)
            ->where('board.rows.0.publicTextChecks', [])
            ->where('board.rows.0.publicTextIsSentAndWaits', false)
            ->where('board.rows.0.publicTextDecider', null)
            ->etc());
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    expect($countQueries(6))->toBe($countQueries(2));
})->with(['checks answered' => true, 'no answer yet' => false]);

it('opens an old thread without a plan with no board and no checklist', function () {
    $thread = Thread::factory()->create(['steps' => null]);

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('board', null)->where('checklist', [])->where('steps', []));
});

it('shows the state of the joint test on the board', function () {
    ['parent' => $parent, 'plan' => $plan] = builtPlan(plan: ['needs_joint_test' => true]);
    $jointTest = fn (): ?array => ThreadBoardData::for($parent->refresh(), User::factory()->create())['jointTest'];

    expect($jointTest())->toBe(['state' => 'waiting', 'summary' => null]);

    $plan->update(['joint_test_state' => 'failed', 'joint_test_summary' => 'The site shows no export.']);

    expect($jointTest())->toBe(['state' => 'failed', 'summary' => 'The site shows no export.']);
});

it('draws a working span for each turn, waiting between them, the checks and the recording', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'created_at' => now()->subMinutes(30), 'result_summary' => null]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo, 'ci_started_at' => now()->subMinutes(15), 'ci_finished_at' => now()->subMinutes(12)]);
    $task = YakTask::factory()->create(['thread_id' => $child->id]);
    $turn = fn (int $from, ?int $to) => TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'started_at' => now()->subMinutes($from), 'finished_at' => $to === null ? null : now()->subMinutes($to), 'turn_state' => $to === null ? TurnState::Running : TurnState::Completed]);
    $turn(28, 16);
    $turn(5, null);
    $walkthrough = ThreadWalkthrough::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'duration_seconds' => null, 'created_at' => now()->subMinutes(10)]);
    $spans = fn (): array => array_map(fn (array $span): array => [$span['kind'], $span['from'], $span['to']], firstBoardRow($parent)['spans']);
    $at = fn (int $minutesAgo): string => now()->subMinutes($minutesAgo)->toIso8601String();
    $turns = [
        ['waiting', $at(30), $at(28)],
        ['working', $at(28), $at(16)],
        ['waiting', $at(16), $at(5)],
        ['working', $at(5), null],
        ['checks', $at(15), $at(12)],
    ];

    expect(firstBoardRow($parent)['state'])->toBe('working')
        ->and($spans())->toBe([...$turns, ['recording', $at(10), null]]);

    $walkthrough->forceFill(['duration_seconds' => 90, 'updated_at' => now()->subMinutes(8)])->save();
    expect($spans())->toBe([...$turns, ['recording', $at(10), $walkthrough->updated_at->toIso8601String()]]);

    // A recording without a video for an hour has failed.
    $walkthrough->forceFill(['duration_seconds' => null, 'created_at' => now()->subMinutes(60)])->save();
    expect($spans())->toBe($turns);
});

it('keeps the start and end times of the checks', function () {
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'role' => RepositoryRole::Primary, 'ci_status' => null]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $sync = app(ThreadPullRequestSync::class);

    $sync->recordPrimaryCiStatus($task, 'running');

    expect($row->refresh()->ci_started_at->equalTo(now()))->toBeTrue()
        ->and($row->ci_finished_at)->toBeNull();

    $this->travel(4)->minutes();
    $sync->recordPrimaryCiStatus($task, 'passing');
    $this->travel(1)->minutes();
    $sync->recordPrimaryCiStatus($task, 'passing');

    expect((int) $row->refresh()->ci_started_at->diffInMinutes($row->ci_finished_at))->toBe(4);

    $sync->recordPrimaryCiStatus($task, 'running');

    expect($row->refresh()->ci_started_at->equalTo(now()))->toBeTrue()
        ->and($row->ci_finished_at)->toBeNull();
});

it('shows a sub-thread that works on its open pull request again as working, not ready', function () {
    $parent = planParent();
    $child = endedSubThread($parent, ['result_summary' => null, 'current_step' => 'Running the tests'], ['pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12, 'pull_request_state' => 'open', 'ci_status' => 'passing']);
    $board = fn (): array => ThreadBoardData::for($parent->refresh(), User::factory()->create());

    expect($board()['rows'][0])->toMatchArray(['state' => 'ready', 'startedAt' => now()->subMinutes(9)->toIso8601String(), 'finishedAt' => now()->subMinutes(6)->toIso8601String(), 'seconds' => 180]);

    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinute(), 'finished_at' => null]);

    expect($board()['rows'][0])->toMatchArray(['state' => 'working', 'stateText' => 'Running the tests', 'finishedAt' => null, 'seconds' => null])
        ->and($board()['rows'][0]['actions']['canStop'])->toBeTrue()
        ->and($board()['readyCount'])->toBe(0);
});

it('offers to run a failed sub-thread again until it runs', function () {
    $parent = planParent();
    $child = endedSubThread($parent);
    TaskRun::query()->where('thread_id', $child->id)->update(['turn_state' => TurnState::Failed]);
    familyMessage($parent, StackThreadMessageKind::Failure, $child, $parent, 'The link checker found 3 broken links.');

    expect(firstBoardRow($parent)['state'])->toBe('failed')
        ->and(firstBoardRow($parent)['actions']['canRerun'])->toBeTrue()
        ->and(firstBoardRow($parent)['messages'][1]['kind'])->toBe('failure');

    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinute(), 'finished_at' => null]);

    expect(firstBoardRow($parent)['state'])->toBe('working')
        ->and(firstBoardRow($parent)['actions']['canRerun'])->toBeFalse()
        ->and(StackListing::state($child->refresh()))->toBe('working');
});

it('offers to take over only where the server takes it', function (string $failure, bool $isTaken) {
    $parent = planParent();
    $child = endedSubThread($parent,
        ['result_summary' => $failure === 'reported' ? null : 'Written.', 'blocked_reason' => $failure === 'setup' ? ThreadBlockReason::RepositorySetupFailed : null],
        $failure === 'checks' ? ['pull_request_url' => 'https://github.com/acme/docs/pull/19', 'pull_request_number' => 19, 'pull_request_state' => 'open', 'ci_status' => 'failing'] : [],
    );
    $failure === 'reported' && familyMessage($parent, StackThreadMessageKind::Failure, $child, $parent, 'The link checker found 3 broken links.');
    $jane = User::factory()->create();

    expect(firstBoardRow($parent, $jane)['state'])->toBe('failed')
        ->and(firstBoardRow($parent, $jane)['actions']['canOverride'])->toBe($isTaken);

    $this->actingAs($jane)->post(route('threads.stack.take-over', $child))->{$isTaken ? 'assertSessionHasNoErrors' : 'assertSessionHasErrors'}('stack');

    expect(firstBoardRow($parent, $jane)['actions']['canOverride'])->toBeFalse();
})->with([
    'a reported failure' => ['reported', true],
    'red checks' => ['checks', false],
    'a failed repository setup' => ['setup', false],
]);

it('asks nobody for anything once a sub-thread is merged', function () {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = planParent();
    $parent->update(['created_by_user_id' => $jane->id]);
    $child = endedSubThread($parent,
        ['name' => 'website', 'title' => 'Website', 'created_by_user_id' => $jane->id, 'result_summary' => 'Written.', 'open_questions' => [['id' => 'q1', 'userId' => $jane->id, 'runId' => null, 'questions' => [['text' => 'Show the form on every plan?', 'options' => ['Yes', 'No']]]]]],
        ['pull_request_url' => 'https://github.com/acme/website/pull/77', 'pull_request_number' => 77, 'pull_request_state' => 'open', 'ci_status' => 'passing'],
    );
    $said = function () use ($parent, $child, $jane): array {
        $listed = ThreadList::rowFor($jane, $parent->fresh());

        return [
            'board' => firstBoardRow($parent->fresh(), $jane)['state'],
            'family' => $listed['needsYouLabel'],
            'sub-thread' => $listed['children'][0]['needsYouLabel'],
            'cards' => count(ThreadOpenQuestionsData::for($parent->fresh(), $jane)),
            'own page' => count(ThreadOpenQuestionsData::for($child->fresh(), $jane)),
        ];
    };

    expect($said())->toBe(['board' => 'needs_you', 'family' => 'Website asks you', 'sub-thread' => 'Asked you a question', 'cards' => 1, 'own page' => 1]);

    app(ThreadPullRequestSync::class)->recordOutcome($child->primaryRepository, merged: true);

    expect($said())->toBe(['board' => 'merged', 'family' => null, 'sub-thread' => null, 'cards' => 0, 'own page' => 0]);
});

it('offers no new start in a stopped family', function () {
    $parent = planParent();
    $child = endedSubThread($parent, ['result_summary' => 'Written.']);
    $jane = User::factory()->create();

    expect(firstBoardRow($parent, $jane)['actions']['canRerun'])->toBeTrue();

    $parent->update(['stack_stopped_at' => now()]);

    expect(firstBoardRow($parent, $jane)['actions']['canRerun'])->toBeFalse()
        ->and(fn () => app(StackActions::class)->rerun($child, $jane, isPersonRequest: true))->toThrow(ThreadActionRefused::class, 'This stack is stopped.');
});

it('says that pushed work waits for its checks before there is a pull request', function () {
    $parent = planParent();
    $child = endedSubThread($parent, ['result_summary' => 'Written.', 'opens_pull_request' => true]);
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::AwaitingCi]);

    expect(firstBoardRow($parent))->toMatchArray(['state' => 'checks', 'stateText' => 'Checks are running']);
});

it('calls a pull request whose checks never answered not ready anywhere, and one without checks ready', function () {
    ['parent' => $parent, 'children' => ['api' => $api, 'site' => $site]] = builtPlan();
    $viewer = User::factory()->create();
    Repository::query()->where('slug', 'acme/website')->update(['ci_system' => 'none']);
    $site->repositories()->update(['repo' => 'acme/website']);
    foreach ([[$api, 'running'], [$site, null]] as [$child, $checks]) {
        $child->tasks()->update(['status' => TaskStatus::Success]);
        $child->runs()->delete();
        $child->forceFill(['result_summary' => 'Added the export.'])->save();
        $child->primaryRepository()->update(['last_pushed_sha' => 'aaa', 'ci_status' => $checks]);
    }
    $board = fn (): array => ThreadBoardData::for($parent->refresh(), $viewer);

    expect(array_column($board()['rows'], 'stateText'))->toBe(['Checks are running', 'Ready to merge']);

    app(RepositoryCiRetry::class)->handleNoResult($api->primaryRepository()->first(), 30);
    $sidebarRow = ThreadList::rowFor($viewer, $parent->fresh());

    expect($board()['readyCount'])->toBe(1)
        ->and(array_column($board()['rows'], 'state'))->toBe(['failed', 'ready'])
        ->and(array_column($board()['rows'], 'stateText'))->toBe(['No answer from CI', 'Ready to merge'])
        ->and(array_column(array_column($board()['rows'], 'pullRequest'), 'ciStatus'))->toBe(['no_answer', 'none'])
        ->and($board()['rows'][0]['actions']['canRerun'])->toBeTrue()
        ->and(array_column($sidebarRow['children'], 'stateText'))->toBe(['No answer from CI', 'Ready to merge'])
        ->and(array_column($sidebarRow['pullRequests'], 'ciStatus'))->toBe(['no_answer', 'none'])
        ->and(array_column(PullRequestLinkData::forFamily($parent, $viewer), 'ciStatus'))->toBe(['no_answer', 'none']);

    $api->primaryRepository()->first()->recordChecks('passing');

    expect(array_column($board()['rows'], 'stateText'))->toBe(['Ready to merge', 'Ready to merge']);
});

it('names the person who took a sub-thread over, on the board and on its own page', function () {
    $parent = planParent();
    $child = endedSubThread($parent);
    [$jane, $priya] = [User::factory()->create(['name' => 'Jane Cooper']), User::factory()->create(['name' => 'Priya Shah'])];

    expect(firstBoardRow($parent, $jane)['takenOver'])->toBeNull();

    app(ChildOverrides::class)->takeOver($child, $jane);
    app(ChildOverrides::class)->takeOver($child->fresh(), $priya);

    expect(firstBoardRow($parent, $jane)['takenOver'])->toBe('You drive this now')
        ->and(firstBoardRow($parent, $priya))->toMatchArray(['takenOver' => 'Jane drives this now', 'stateText' => 'Jane drives this now']);
    $this->actingAs($priya)->getJson(route('threads.stack.show', $child))->assertJsonPath("boardStates.{$child->public_id}.takenOver", 'Jane drives this now');
});

it('asks the person a question that the main thread left open, until somebody answers it', function () {
    $parent = planParent();
    $child = endedSubThread($parent, ['name' => 'site']);
    familyMessage($parent, StackThreadMessageKind::Question, $child, $parent, 'Which menu link is right?');

    // The main thread reads the question and may answer it by itself.
    $reading = TaskRun::factory()->create(['thread_id' => $parent->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinutes(5)]);
    expect(firstBoardRow($parent))->toMatchArray(['state' => 'waiting', 'question' => null]);

    $reading->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()->subMinutes(4)])->save();
    expect(firstBoardRow($parent)['state'])->toBe('needs_you')
        ->and(firstBoardRow($parent)['question']['text'])->toBe('Which menu link is right?');

    $answeredInTheSubThread = TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(3), 'finished_at' => now()->subMinutes(2)]);
    expect(firstBoardRow($parent)['question'])->toBeNull();

    $answeredInTheSubThread->delete();
    familyMessage($parent, StackThreadMessageKind::Answer, $parent, $child, 'The one for teams.', 1);
    expect(firstBoardRow($parent)['question'])->toBeNull();
});

it('marks the row of a public part, before and after it starts', function () {
    $parent = planParent();
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/open']), planPart('api')], ['wait_for_approval' => true]);
    $rows = fn (): array => collect(ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'])->keyBy('key')->all();

    expect(array_map(fn (array $row): bool => $row['repoIsPublic'], $rows()))->toBe(['cli' => true, 'api' => false]);

    app(ThreadPlans::class)->start(ThreadPlan::query()->sole(), null);

    expect(array_map(fn (array $row): bool => $row['repoIsPublic'], $rows()))->toBe(['cli' => true, 'api' => false])
        ->and($rows()['cli']['state'])->toBe($rows()['api']['state'])
        ->and($rows()['cli']['actions']['canStop'])->toBeTrue();
});
