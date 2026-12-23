<?php

use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildOverrides;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackListing;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
        ->and($board['rows'][0]['actions'])->toBe(['canRerun' => false, 'canEdit' => true, 'canLeaveOut' => true, 'canStop' => false, 'canOverride' => false])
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
        ->and($board['rows'][0]['name'])->toBe('Write the docs')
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
    $countQueries = function (int $parts, bool $hasAnswers = true): int {
        // Somebody owns it, so the sidebar of the viewer does not count.
        $parent = planParent(['owner_user_id' => User::factory()->create()->id]);
        proposePlan($parent, array_map(fn (int $number): array => planPart("part{$number}"), range(1, $parts)));
        $hasAnswers || ThreadRepository::query()->whereIn('thread_id', Thread::query()->where('parent_thread_id', $parent->id)->select('id'))->update(['pull_request_url' => "https://github.com/acme/app/pull/{$parent->id}", 'pull_request_number' => $parent->id, 'pull_request_state' => 'open', 'ci_status' => null, 'ci_finished_at' => now()]);
        $viewer = User::factory()->create();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/threads/{$parent->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('board.totalCount', $parts)->has('board.rows', $parts));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    expect($countQueries(10))->toBe($countQueries(2))
        ->and($countQueries(10, hasAnswers: false))->toBe($countQueries(2, hasAnswers: false));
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

it('the board offers a way out only where the server takes it', function (string $failure, bool $isTaken) {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'result_summary' => $failure === 'reported' ? null : 'Written.', 'blocked_reason' => $failure === 'setup' ? ThreadBlockReason::RepositorySetupFailed : null]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo, ...($failure === 'checks' ? ['pull_request_url' => 'https://github.com/acme/docs/pull/19', 'pull_request_number' => 19, 'pull_request_state' => 'open', 'ci_status' => 'failing'] : [])]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6)]);

    if ($failure === 'reported') {
        StackThreadMessage::query()->forceCreate(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'The link checker found 3 broken links.', 'created_at' => now()->subMinutes(6)]);
    }

    $jane = User::factory()->create();
    $row = ThreadBoardData::for($parent->refresh(), $jane)['rows'][0];

    expect($row['state'])->toBe('failed')
        ->and($row['actions']['canOverride'])->toBe($isTaken);
    $this->actingAs($jane)->post(route('threads.stack.take-over', $child))->{$isTaken ? 'assertSessionHasNoErrors' : 'assertSessionHasErrors'}('stack');
    expect(ThreadBoardData::for($parent->refresh(), $jane)['rows'][0]['actions']['canOverride'])->toBeFalse();
})->with([
    'a reported failure' => ['reported', true],
    'red checks' => ['checks', false],
    'a failed repository setup' => ['setup', false],
]);

it('a merged sub-thread asks nobody for anything', function () {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = planParent();
    $parent->update(['created_by_user_id' => $jane->id]);
    $child = Thread::factory()->child($parent)->create(['name' => 'website', 'title' => 'Website', 'created_by_user_id' => $jane->id, 'result_summary' => 'Written.', 'open_questions' => [['id' => 'q1', 'userId' => $jane->id, 'runId' => null, 'questions' => [['text' => 'Show the form on every plan?', 'options' => ['Yes', 'No']]]]]]);
    $repository = ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo, 'pull_request_url' => 'https://github.com/acme/website/pull/77', 'pull_request_number' => 77, 'pull_request_state' => 'open', 'ci_status' => 'passing']);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6)]);
    $said = function () use ($parent, $child, $jane): array {
        $listed = ThreadList::rowFor($jane, $parent->fresh());

        return [
            'board' => ThreadBoardData::for($parent->fresh(), $jane)['rows'][0]['state'],
            'family' => $listed['needsYouLabel'],
            'sub-thread' => $listed['children'][0]['needsYouLabel'],
            'cards' => count(ThreadOpenQuestionsData::for($parent->fresh(), $jane)),
            'own page' => count(ThreadOpenQuestionsData::for($child->fresh(), $jane)),
        ];
    };
    expect($said())->toBe(['board' => 'needs_you', 'family' => 'Website asks you', 'sub-thread' => 'Asked you a question', 'cards' => 1, 'own page' => 1]);

    app(ThreadPullRequestSync::class)->recordOutcome($repository, merged: true);

    expect($said())->toBe(['board' => 'merged', 'family' => null, 'sub-thread' => null, 'cards' => 0, 'own page' => 0]);
});

it('a stopped family offers no new start', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'result_summary' => 'Written.']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(6)]);
    $jane = User::factory()->create();
    expect(ThreadBoardData::for($parent->refresh(), $jane)['rows'][0]['actions']['canRerun'])->toBeTrue();

    $parent->update(['stack_stopped_at' => now()]);

    expect(ThreadBoardData::for($parent->refresh(), $jane)['rows'][0]['actions']['canRerun'])->toBeFalse()
        ->and(fn () => app(StackActions::class)->rerun($child, $jane, isPersonRequest: true))->toThrow(ThreadActionRefused::class, 'This stack is stopped.');
});

it('a sub-thread whose pushed work waits for its checks says so before there is a pull request', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs', 'result_summary' => 'Written.', 'opens_pull_request' => true]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo]);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::AwaitingCi]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);

    expect(ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'][0])->toMatchArray(['state' => 'checks', 'stateText' => 'Checks are running']);
});

it('a pull request whose checks never answered is not ready anywhere, and one without checks is', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website'])]);
    $viewer = User::factory()->create();
    [$api, $site] = array_map(fn (string $name): Thread => Thread::query()->where('name', $name)->sole(), ['api', 'site']);
    Repository::query()->where('slug', 'acme/website')->update(['ci_system' => 'none']);

    foreach ([[$api, 'running'], [$site, null]] as $index => [$child, $checks]) {
        $child->tasks()->update(['status' => TaskStatus::Success]);
        $child->forceFill(['result_summary' => 'Added the export.'])->save();
        $child->primaryRepository->forceFill(['pull_request_url' => "https://github.com/{$child->repo}/pull/{$index}", 'pull_request_number' => $index + 1, 'pull_request_state' => 'open', 'last_pushed_sha' => 'aaa', 'ci_status' => $checks])->save();
    }

    $rowsOf = fn (): array => ThreadBoardData::for($parent->refresh(), $viewer)['rows'];
    expect(array_column($rowsOf(), 'stateText'))->toBe(['Checks are running', 'Ready to merge']);

    app(RepositoryCiRetry::class)->handleNoResult($api->primaryRepository->fresh(), 30);
    $board = ThreadBoardData::for($parent->refresh(), $viewer);
    $sidebarRow = ThreadList::rowFor($viewer, $parent->fresh());

    expect($board['readyCount'])->toBe(1)
        ->and(array_column($board['rows'], 'state'))->toBe(['failed', 'ready'])
        ->and(array_column($board['rows'], 'stateText'))->toBe(['No answer from CI', 'Ready to merge'])
        ->and(array_column(array_column($board['rows'], 'pullRequest'), 'ciStatus'))->toBe(['no_answer', 'none'])
        ->and($board['rows'][0]['actions']['canRerun'])->toBeTrue()
        ->and(array_column($sidebarRow['children'], 'stateText'))->toBe(['No answer from CI', 'Ready to merge'])
        ->and(array_column($sidebarRow['pullRequests'], 'ciStatus'))->toBe(['no_answer', 'none'])
        ->and(array_column(PullRequestLinkData::forFamily($parent, $viewer), 'ciStatus'))->toBe(['no_answer', 'none']);

    $api->primaryRepository->fresh()->recordChecks('passing');
    expect(array_column($rowsOf(), 'stateText'))->toBe(['Ready to merge', 'Ready to merge']);
});

it('a sub-thread names the person who took it over, on the board and on its own page', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create(['name' => 'docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $parent->repo]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Completed]);
    [$jane, $priya] = [User::factory()->create(['name' => 'Jane Cooper']), User::factory()->create(['name' => 'Priya Shah'])];
    $row = fn (User $viewer): array => ThreadBoardData::for($parent->refresh(), $viewer)['rows'][0];
    expect($row($jane)['takenOver'])->toBeNull();

    app(ChildOverrides::class)->takeOver($child, $jane);
    app(ChildOverrides::class)->takeOver($child->fresh(), $priya);

    expect($row($jane)['takenOver'])->toBe('You drive this now')
        ->and($row($priya)['takenOver'])->toBe('Jane drives this now')
        ->and($row($priya)['stateText'])->toBe('Jane drives this now');
    $this->actingAs($priya)->getJson(route('threads.stack.show', $child))->assertJsonPath("boardStates.{$child->public_id}.takenOver", 'Jane drives this now');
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

it('the row of a public part shows the text that waits for a person, oldest first, and the viewer who cannot drive sees who decides', function () {
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = planParent(['owner_user_id' => $owner->id]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/open']), planPart('api')]);
    $cli = Thread::query()->where('name', 'cli')->sole();
    $brief = PublicTextCheck::query()->where('to_thread_id', $cli->id)->sole();
    $message = app(PublicTextChecks::class)->ask($parent, $cli, PublicTextCheckKind::Message, 'Please also retry on 503.');
    $message->forceFill(['reason' => 'The sub-thread was busy. Send it again.'])->save();

    $rows = collect(ThreadBoardData::for($parent->refresh(), $owner)['rows'])->keyBy('key');

    expect($rows['api']['repoIsPublic'])->toBeFalse()
        ->and($rows['api']['publicTextChecks'])->toBe([])
        ->and($rows['cli']['repoIsPublic'])->toBeTrue()
        ->and($rows['cli']['state'])->toBe('needs_you')
        ->and($rows['cli']['stateText'])->toBe('Waits for you')
        ->and($rows['cli']['actions']['canStop'])->toBeFalse()
        ->and($rows['cli']['publicTextChecks'])->toBe([
            ['id' => $brief->public_id, 'kind' => 'brief', 'text' => $brief->text, 'repo' => 'acme/open', 'reason' => null, 'revision' => $brief->revision],
            ['id' => $message->public_id, 'kind' => 'message', 'text' => 'Please also retry on 503.', 'repo' => 'acme/open', 'reason' => 'The sub-thread was busy. Send it again.', 'revision' => 1],
        ])
        ->and($rows['cli']['publicTextDecider'])->toBeNull();

    Gate::before(fn (User $user, string $ability) => $ability === 'drive' ? false : null);
    $asViewer = collect(ThreadBoardData::for($parent->refresh(), $owner)['rows'])->keyBy('key');

    expect($asViewer['cli']['publicTextDecider'])->toBe('Jane Cooper');
});

it('marks a row whose sent text has not arrived yet', function () {
    $owner = User::factory()->create();
    $parent = planParent(['owner_user_id' => $owner->id]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/open'])]);
    $cli = Thread::query()->where('name', 'cli')->sole();
    $check = app(PublicTextChecks::class)->ask($parent, $cli, PublicTextCheckKind::Message, 'Note.');
    $check->forceFill(['state' => PublicTextCheckState::Sent, 'sent_text' => 'Note.'])->save();

    $row = ThreadBoardData::for($parent->refresh(), $owner)['rows'][0];

    expect(array_column($row['publicTextChecks'], 'kind'))->toBe(['brief'])
        ->and($row['publicTextIsSentAndWaits'])->toBeTrue();
});

it('keeps the own state of a row whose message waits, and lets only a waiting brief make the row wait', function () {
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = planParent(['owner_user_id' => $owner->id]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/open'])]);
    $cli = Thread::query()->where('name', 'cli')->sole();
    $brief = PublicTextCheck::query()->where('to_thread_id', $cli->id)->sole();

    $waiting = ThreadBoardData::for($parent->refresh(), $owner)['rows'][0];

    expect($waiting['state'])->toBe('needs_you')->and($waiting['stateText'])->toBe('Waits for you');

    $brief->forceFill(['state' => PublicTextCheckState::Sent, 'sent_text' => 'x', 'delivered_at' => now()])->save();
    TaskRun::factory()->create(['thread_id' => $cli->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinute()]);
    app(PublicTextChecks::class)->ask($parent, $cli, PublicTextCheckKind::Message, 'A note.');

    $row = ThreadBoardData::for($parent->refresh(), $owner)['rows'][0];

    expect($row['state'])->toBe('working')
        ->and($row['actions']['canStop'])->toBeTrue()
        ->and(array_column($row['publicTextChecks'], 'kind'))->toBe(['message']);

    $list = ThreadList::for($owner, ThreadListFilter::Everyone);

    expect($list['needsYouCount'])->toBe(1)
        ->and($list['needsYou'][0]['needsYouReason'])->toBe('public_text');
});

it('keeps a failed row failed while a rerun text waits', function () {
    $owner = User::factory()->create();
    $parent = planParent(['owner_user_id' => $owner->id]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/open'])]);
    $cli = Thread::query()->where('name', 'cli')->sole();
    PublicTextCheck::query()->where('to_thread_id', $cli->id)->update(['state' => PublicTextCheckState::Sent, 'sent_text' => 'x', 'delivered_at' => now()]);
    $cli->tasks()->update(['status' => TaskStatus::Failed]);
    app(PublicTextChecks::class)->ask($parent, $cli, PublicTextCheckKind::Rerun, 'It failed.');

    $row = ThreadBoardData::for($parent->refresh(), $owner)['rows'][0];

    expect($row['state'])->toBe('failed')
        ->and(array_column($row['publicTextChecks'], 'kind'))->toBe(['rerun']);
});

it('names who decides to a viewer who cannot drive and still lists the row', function () {
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = planParent(['owner_user_id' => $owner->id]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/open'])]);
    Gate::before(fn (User $user, string $ability) => $ability === 'drive' ? false : null);

    $rows = ThreadBoardData::for($parent->refresh(), User::factory()->create())['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['publicTextDecider'])->toBe('Jane Cooper')
        ->and($rows[0]['state'])->not->toBe('needs_you');
});
