<?php

use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\StackListing;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

it('the board has one row for each part in merge order with its state, pull request and messages', function () {
    $parent = planParent();
    proposePlan($parent, [
        planPart('site', ['repo' => 'acme/website', 'merge_after' => ['api'], 'why' => 'The site needs the API first.']),
        planPart('api', ['model' => 'opus']),
    ]);
    $api = Thread::query()->where('name', 'api')->sole();
    ThreadRepository::query()->where('thread_id', $api->id)->update(['pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12, 'pull_request_state' => 'open', 'ci_status' => 'passing', 'additions' => 30, 'deletions' => 4, 'changed_files' => 3]);
    $api->forceFill(['steps' => [['title' => 'Write it', 'state' => 'done']], 'result_summary' => 'Added the export.'])->save();
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $api->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Result, 'text' => 'Done.']);

    $board = ThreadBoardData::for($parent->refresh(), User::factory()->create());

    expect($board['isPlan'])->toBeTrue()
        ->and($board['headline'])->toBe('Add the export')
        ->and($board['totalCount'])->toBe(2)
        ->and($board['readyCount'])->toBe(1)
        ->and(array_column($board['rows'], 'key'))->toBe(['api', 'site'])
        ->and($board['rows'][0]['position'])->toBe(1)
        ->and($board['rows'][0]['state'])->toBe('ready')
        ->and($board['rows'][0]['pullRequest'])->toMatchArray(['number' => 12, 'state' => 'open', 'ciStatus' => 'passing', 'repo' => 'acme/app', 'additions' => 30, 'changedFiles' => 3])
        ->and($board['rows'][0]['steps'])->toBe([['title' => 'Write it', 'state' => 'done']])
        ->and($board['rows'][0]['resultSummary'])->toBe('Added the export.')
        ->and(array_column($board['rows'][0]['messages'], 'kind'))->toBe(['brief', 'result'])
        ->and($board['rows'][0]['messages'][1]['direction'])->toBe('received')
        ->and($board['rows'][1]['why'])->toBe('The site needs the API first.')
        ->and($board['rows'][1]['state'])->toBe('starting');
});

it('a plan that waits shows its parts as planned and lets a person start it', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);

    $board = ThreadBoardData::for($parent->refresh(), $viewer = User::factory()->create());

    expect($board['isWaitingForStart'])->toBeTrue()
        ->and($board['canStart'])->toBeTrue()
        ->and(array_column($board['rows'], 'state'))->toBe(['planned', 'planned'])
        ->and($board['rows'][0]['actions'])->toBe(['canRerun' => false, 'canEdit' => true, 'canLeaveOut' => true, 'canStop' => false])
        ->and($board['jointTest'])->toBeNull();
});

it('sub-threads without a plan get the same board', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'title' => 'Write the docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo]);

    $board = ThreadBoardData::for($parent->refresh(), User::factory()->create());

    expect($board['isPlan'])->toBeFalse()
        ->and($board['headline'])->toBeNull()
        ->and($board['rows'])->toHaveCount(1)
        ->and($board['rows'][0]['name'])->toBe('Docs')
        ->and(ThreadBoardData::for(Thread::factory()->create(), User::factory()->create()))->toBeNull()
        ->and(ThreadBoardData::for($child, User::factory()->create()))->toBeNull();
});

it('a private family leaks nothing to a person who cannot open it', function () {
    $owner = User::factory()->create();
    $parent = planParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    proposePlan($parent, [planPart('api'), planPart('secret', ['title' => 'Rotate the leaked credentials', 'brief' => 'Rotate them.'])]);
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get("/threads/{$parent->public_id}")->assertForbidden();

    expect(ThreadBoardData::for($parent->refresh(), $stranger))->toBeNull();

    $this->actingAs($owner);

    expect(array_column(ThreadBoardData::for($parent->refresh(), $owner)['rows'], 'key'))->toBe(['api', 'secret']);
});

it('the board reaches the thread page and the page keeps a fixed number of queries for any number of parts', function () {
    $countQueries = function (int $parts): int {
        $parent = planParent();
        proposePlan($parent, array_map(fn (int $number): array => planPart("part{$number}"), range(1, $parts)));
        $viewer = User::factory()->create();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/threads/{$parent->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('board.totalCount', $parts)->has('board.rows', $parts));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    expect($countQueries(10))->toBe($countQueries(2));
});

it('an old thread without a plan opens with no board and no checklist', function () {
    $thread = Thread::factory()->create(['steps' => null]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('board', null)->where('checklist', [])->where('steps', []));
});

it('the joint test shows its state on the board', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['needs_joint_test' => true]);

    expect(ThreadBoardData::for($parent->refresh(), User::factory()->create())['jointTest'])->toBe(['state' => 'waiting', 'summary' => null]);

    ThreadPlan::query()->update(['joint_test_state' => 'failed', 'joint_test_summary' => 'The site shows no export.']);

    expect(ThreadBoardData::for($parent->refresh(), User::factory()->create())['jointTest'])->toBe(['state' => 'failed', 'summary' => 'The site shows no export.']);
});

it('the timeline has one working span for each turn and waiting between them', function () {
    $this->travelTo(now()->startOfMinute());
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'created_at' => now()->subMinutes(30), 'result_summary' => null]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo, 'ci_started_at' => now()->subMinutes(15), 'ci_finished_at' => now()->subMinutes(12)]);
    $task = YakTask::factory()->create(['thread_id' => $child->id]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'started_at' => now()->subMinutes(28), 'finished_at' => now()->subMinutes(16), 'turn_state' => TurnState::Completed]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'started_at' => now()->subMinutes(5), 'finished_at' => null, 'turn_state' => TurnState::Running]);

    $row = ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'][0];
    $minutesAgo = fn (?string $at): ?int => $at === null ? null : (int) Carbon::parse($at)->diffInMinutes(now());

    expect($row['state'])->toBe('working')
        ->and(array_map(fn (array $span): array => [$span['kind'], $minutesAgo($span['from']), $minutesAgo($span['to'])], $row['spans']))->toBe([
            ['waiting', 30, 28],
            ['working', 28, 16],
            ['waiting', 16, 5],
            ['working', 5, null],
            ['checks', 15, 12],
        ]);
});

it('a sub-thread that works on its open pull request again is working, not ready', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'result_summary' => null, 'current_step' => 'Running the tests']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12, 'pull_request_state' => 'open', 'ci_status' => 'passing']);
    $task = YakTask::factory()->create(['thread_id' => $child->id]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'finished_at' => null, 'turn_state' => TurnState::Running]);

    $board = ThreadBoardData::for($parent->refresh(), User::factory()->create());

    expect($board['rows'][0])->toMatchArray(['state' => 'working', 'stateText' => 'Running the tests'])
        ->and($board['readyCount'])->toBe(0)
        ->and($board['rows'][0]['finishedAt'])->toBeNull();
});

it('the check times follow the check state', function () {
    $this->travelTo(now()->startOfMinute());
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

it('a sub-thread that failed offers the ways out, and leaves the failed state once it runs again', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Failed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6), 'created_at' => now()->subMinutes(9)]);
    StackThreadMessage::query()->forceCreate(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'The link checker found 3 broken links.', 'created_at' => now()->subMinutes(6)]);
    $row = fn (): array => ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'][0];

    expect($row()['state'])->toBe('failed')
        ->and($row()['actions']['canRerun'])->toBe(Route::has('threads.rerun'));

    Route::post('/threads/{thread}/rerun', fn () => null)->name('threads.rerun');
    Route::getRoutes()->refreshNameLookups();

    expect($row()['actions']['canRerun'])->toBeTrue();

    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinute(), 'finished_at' => null, 'created_at' => now()->subMinute()]);

    expect($row()['state'])->toBe('working')
        ->and($row()['actions']['canRerun'])->toBeFalse()
        ->and(StackListing::state($child->refresh()))->toBe('working');
});

it('a question the main thread left open asks the person, until somebody answers it', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'site']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6)]);
    $message = fn (StackThreadMessageKind $kind, Thread $from, Thread $to, string $text, int $minutesAgo) => StackThreadMessage::query()->forceCreate(['root_thread_id' => $parent->id, 'from_thread_id' => $from->id, 'to_thread_id' => $to->id, 'kind' => $kind, 'text' => $text, 'created_at' => now()->subMinutes($minutesAgo)]);
    $message(StackThreadMessageKind::Question, $child, $parent, 'Which menu link is right?', 6);
    $row = fn (): array => ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'][0];

    // The main thread reads the question and may answer it by itself.
    $reading = TaskRun::factory()->create(['thread_id' => $parent->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinutes(5)]);
    expect($row()['state'])->toBe('waiting')
        ->and($row()['question'])->toBeNull();

    $reading->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()->subMinutes(4)])->save();
    expect($row()['state'])->toBe('needs_you')
        ->and($row()['question']['text'])->toBe('Which menu link is right?');

    $answeredInTheSubThread = TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(3), 'finished_at' => now()->subMinutes(2)]);
    expect($row()['question'])->toBeNull();

    $answeredInTheSubThread->delete();
    $message(StackThreadMessageKind::Answer, $parent, $child, 'The one for teams.', 1);
    expect($row()['question'])->toBeNull();
});
