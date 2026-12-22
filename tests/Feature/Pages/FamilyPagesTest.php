<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\MessageDelivery;
use App\Enums\PublicTextCheckKind;
use App\Enums\RepositorySetupStatus;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\CoOwnerRequest;
use App\Models\LinearOauthConnection;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\ChoiceOffers;
use App\Services\Plans\PlanChecklist;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\InMemoryThreadEventWindow;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/RecapHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/InMemoryThreadEventWindow.php';
require_once __DIR__ . '/../../Support/App/AppEmbedHelpers.php';

/*
 * The pages of a main thread with sub-threads, and of a thread with several repositories, that the page tests in
 * tests/Pages/families open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

/**
 * Saves a thread page; the factories draw the origin of a task at random, so it is fixed first.
 *
 * @param  list<string>  $alsoFetches
 */
function savePage(string $name, Thread $thread, array $alsoFetches = []): void
{
    YakTask::query()->update(['source' => 'manual', 'external_id' => 'TASK-1', 'external_url' => 'https://example.com/task']);
    SavedPage::thread($name, $thread->refresh(), $alsoFetches);
}

/** Gives a thread a fixed public id, so that the saved page does not change from run to run. */
function named(Thread $thread, string $publicId): Thread
{
    $thread->forceFill(['public_id' => $publicId])->save();

    return $thread->refresh();
}

/** A main thread with a plan: a part that is ready, one that works, one that failed; the person owns it. */
function familyBoardWorld(User $owner): Thread
{
    Storage::fake('artifacts');
    $parent = named(planParent(['title' => 'Add the export', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]), 'thread01');
    proposePlan($parent, [planPart('api', ['why' => 'The website calls the new route.']), planPart('website', ['repo' => 'acme/website']), planPart('docs')], ['needs_joint_test' => true]);
    [$api, $website, $docs] = array_map(fn (string $name): Thread => Thread::query()->where('name', $name)->sole(), ['api', 'website', 'docs']);
    [$api, $website, $docs] = [named($api, 'ape00001'), named($website, 'web00001'), named($docs, 'dcs00001')];

    ThreadRepository::query()->where('thread_id', $api->id)->where('repo', 'acme/app')->sole()->forceFill(['pull_request_number' => 12, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_state' => 'open', 'ci_status' => 'passing', 'additions' => 30, 'deletions' => 4, 'changed_files' => 3])->save();
    $api->forceFill(['result_summary' => 'The export route pages by cursor.'])->save();
    $website->forceFill(['steps' => [['title' => 'Add the button', 'state' => 'done'], ['title' => 'Run the tests', 'state' => 'active'], ['title' => 'Open the pull request', 'state' => 'pending']], 'current_step' => 'Running the tests'])->save();

    $run = fn (Thread $child, TurnState $state, int $from, ?int $to) => TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => $state, 'started_at' => now()->subMinutes($from), 'finished_at' => $to === null ? null : now()->subMinutes($to), 'created_at' => now()->subMinutes($from)]);
    $run($api, TurnState::Completed, 20, 8);
    $run($website, TurnState::Running, 20, null);
    $run($docs, TurnState::Failed, 20, 12);

    foreach ([[$api, StackThreadMessageKind::Result, 'The export route pages by cursor.', 8], [$docs, StackThreadMessageKind::Failure, 'The link checker found 3 broken links.', 12]] as [$child, $kind, $text, $minutes]) {
        StackThreadMessage::query()->forceCreate(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => $kind, 'text' => $text, 'delivered_at' => now(), 'created_at' => now()->subMinutes($minutes)]);
    }

    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the diff', 'target' => 'files'], ['text' => 'Try the export', 'target' => 'preview']]]);

    return $parent;
}

it('saves a main thread with a plan: a part that is ready, one that works, one that failed', function (): void {
    $parent = familyBoardWorld(test()->jane);

    savePage('thread/families/board', $parent);
});

it('saves a main thread with a plan whose public part waits for a person to check its brief and a message', function (): void {
    Storage::fake('artifacts');
    Repository::factory()->public()->create(['slug' => 'acme/cli', 'is_active' => true]);
    $parent = named(planParent(['title' => 'Retry failed list uploads', 'owner_user_id' => test()->jane->id, 'created_by_user_id' => test()->jane->id]), 'thread01');
    $parent->tasks()->update(['description' => 'Retry failed list uploads in the API and the CLI.']);
    proposePlan($parent, [planPart('api'), planPart('cli', ['repo' => 'acme/cli', 'title' => 'Retry list uploads'])]);
    named(Thread::query()->where('name', 'api')->sole(), 'api00001');
    $cli = named(Thread::query()->where('name', 'cli')->sole(), 'cli00001');
    $brief = PublicTextCheck::query()->where('to_thread_id', $cli->id)->sole();
    $brief->forceFill(['public_id' => 'chk00001', 'text' => 'Retry a list upload up to three times when the API answers with status 503. Wait one second longer before each try.'])->save();
    $message = app(PublicTextChecks::class)->ask($parent, $cli, PublicTextCheckKind::Message, 'Also keep the retry count in the settings file.');
    $message->forceFill(['public_id' => 'chk00002'])->save();

    savePage('thread/families/public-text-check', $parent);
});

it('saves the page of a public sub-thread whose brief waits for a person to check it', function (): void {
    Storage::fake('artifacts');
    Repository::factory()->public()->create(['slug' => 'acme/cli', 'is_active' => true]);
    $parent = named(planParent(['title' => 'Retry failed list uploads', 'owner_user_id' => test()->jane->id, 'created_by_user_id' => test()->jane->id]), 'thread01');
    $parent->tasks()->update(['description' => 'Retry failed list uploads in the API and the CLI.']);
    proposePlan($parent, [planPart('cli', ['repo' => 'acme/cli', 'title' => 'Retry list uploads'])]);
    $cli = named(Thread::query()->where('name', 'cli')->sole(), 'pbr00001');
    PublicTextCheck::query()->where('to_thread_id', $cli->id)->sole()->forceFill(['public_id' => 'chk00001', 'text' => 'Retry a list upload up to three times when the API answers with status 503. Wait one second longer before each try.'])->save();

    savePage('thread/families/public-brief-review', $cli);
});

it('saves a main thread that offers two pages to compare', function (): void {
    Storage::fake('artifacts');
    $parent = named(planParent(['title' => 'Add the invite page']), 'thread01');

    foreach (['one-page.html', 'steps.html'] as $file) {
        Storage::disk('artifacts')->put("demo/{$file}", "<h1>{$file}</h1>");
        Artifact::factory()->create(['yak_task_id' => $parent->tasks()->sole()->id, 'role' => Artifact::SHARED_ROLE, 'filename' => $file, 'disk_path' => "demo/{$file}"]);
    }

    app(ChoiceOffers::class)->offer($parent, ['question' => 'Which invite page do you like more?', 'first' => ['title' => 'One long page', 'path' => 'one-page.html'], 'second' => ['title' => 'Three short steps', 'path' => 'steps.html']]);

    savePage('thread/families/variants', $parent);
});

it('saves a main thread whose sub-threads wait, work, ask, fail and finish', function (): void {
    $parent = named(Thread::factory()->create(['title' => 'Ship the importer', 'name' => 'importer', 'repo' => 'acme/app', 'child_awake_limit' => 1, 'owner_user_id' => test()->jane->id, 'created_by_user_id' => test()->jane->id]), 'thread01');
    YakTask::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app']);
    $working = named(Thread::factory()->child($parent)->create(['name' => 'scout', 'title' => 'Scout the API', 'sandbox_state' => ThreadSandboxState::Running]), 'sct00001');
    $task = YakTask::factory()->create(['thread_id' => $working->id]);
    TaskRun::factory()->create(['thread_id' => $working->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    $waiting = named(Thread::factory()->child($parent)->create(['name' => 'settings', 'title' => 'Update the settings page', 'queued_for_slot_at' => now()]), 'set00001');
    $failed = named(Thread::factory()->child($parent)->create(['name' => 'builder', 'title' => 'Build the client']), 'bdr00001');
    $asking = named(Thread::factory()->child($parent)->create(['name' => 'asker', 'title' => 'Ask about the table']), 'ask00001');
    $merged = named(Thread::factory()->child($parent)->create(['name' => 'merger', 'title' => 'Page the client', 'result_summary' => 'Paged the client.']), 'mrg00001');
    $research = named(Thread::factory()->child($parent)->create(['name' => 'reader', 'title' => 'Read the website README', 'kind' => ThreadKind::Research]), 'rdr00001');

    TaskRun::factory()->create(['thread_id' => $failed->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinute()]);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $failed->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'Sub-thread builder failed before finishing.', 'delivered_at' => now()]);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $asking->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Question, 'text' => 'Which table should hold it?', 'delivered_at' => now()]);
    StackThreadMessage::factory()->count(4)->create(['root_thread_id' => $parent->id, 'from_thread_id' => $research->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Result, 'text' => 'The README is short.']);

    $card = fn (Thread $child, string $state, array $extra = []): array => [
        'childThreadId' => $child->public_id, 'name' => $child->name, 'kind' => 'implement', 'model' => 'sonnet', 'state' => $state,
        'step' => null, 'resultSummary' => null, 'branch' => null, 'messagesPaused' => false,
        'mergedAt' => null, 'question' => null, 'filesChanged' => null, 'additions' => null, 'deletions' => null,
        'conflictResolved' => false, 'decision' => null, ...$extra,
    ];
    $events = app(ThreadEventPublisher::class);
    $events->append($parent->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'I started a research sub-thread.']]]);
    $events->append($parent->id, 'child', $card($waiting, 'queued'));
    $events->append($parent->id, 'child', $card($asking, 'waiting', ['question' => 'Which table should hold it?']));
    $events->append($parent->id, 'child', $card($merged, 'done', ['mergedAt' => now()->toIso8601String(), 'filesChanged' => 3, 'additions' => 12, 'deletions' => 4, 'conflictResolved' => true, 'decision' => 'Kept the cursor paging.']));
    $events->append($parent->id, 'child.result', ['id' => 1, 'childThreadId' => $research->public_id, 'title' => 'Read the website README', 'kind' => 'research', 'state' => 'done', 'reason' => null, 'text' => 'The README', 'html' => '<p>The first <code>README.md</code> lines</p>']);
    $events->append($parent->id, 'child.result', ['id' => 2, 'childThreadId' => $failed->public_id, 'title' => 'Build the client', 'kind' => 'implement', 'state' => 'failed', 'reason' => 'Sub-thread builder failed before finishing.', 'text' => 'Sub-thread builder failed before finishing.', 'html' => '<p>Sub-thread builder failed before finishing.</p>']);

    savePage('thread/families/stack', $parent);
});

it('saves the page of a sub-thread, and of its main thread, with two pull requests', function (): void {
    $root = named(Thread::factory()->create(['title' => 'Launch the widget', 'repo' => 'acme/app', 'created_by_user_id' => test()->jane->id, 'status' => 'open']), 'thread01');
    $first = named(Thread::factory()->child($root)->create(['title' => 'Widget API', 'repo' => 'acme/app', 'created_by_user_id' => test()->jane->id, 'owner_user_id' => test()->jane->id]), 'cd000001');
    $second = named(Thread::factory()->child($root)->create(['title' => 'Widget page', 'repo' => 'acme/website', 'name' => 'widget-page-x1y2z']), 'cd000002');
    foreach ([$first, $second] as $child) {
        YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo]);
    }
    ThreadRepository::factory()->for($first)->withPullRequest(7)->create(['repo' => 'acme/app', 'merge_position' => 1]);
    ThreadRepository::factory()->for($second)->withPullRequest(12)->create(['repo' => 'acme/website', 'merge_position' => 2]);
    $second->update(['created_by_user_id' => test()->jane->id, 'open_questions' => [['id' => 'q1', 'userId' => test()->jane->id, 'runId' => null, 'questions' => [['text' => 'Which colour?', 'options' => ['Blue', 'Green']]], 'askedAt' => now()->toIso8601String()]]]);

    savePage('thread/families/pull-requests', $root, [route('threads.list')]);
    savePage('thread/families/sub-thread', $first, [route('threads.list')]);
});

/** A thread with three repositories: a primary, one that changes and one that is context. */
function threadWithThreeRepositories(User $owner): Thread
{
    $thread = named(Thread::factory()->create(['repo' => 'acme/app', 'title' => 'Move invoices to cursor pagination', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]), 'thread01');
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web']);
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs', 'added_by' => 'claude', 'add_reason' => 'Needs the docs', 'setup_status' => RepositorySetupStatus::Ready]);

    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 1, 'additions' => 1, 'deletions' => 0]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'app.php', 'additions' => 1, 'deletions' => 0]);
    $web = $diff->repositories()->create(['repo' => 'acme/web', 'role' => 'changes', 'base_sha' => 'a', 'head_sha' => 'b', 'files_count' => 1, 'additions' => 2]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'web.php', 'thread_diff_repository_id' => $web->id, 'additions' => 2, 'deletions' => 0]);
    $docs = $diff->repositories()->create(['repo' => 'acme/docs', 'role' => 'context', 'base_sha' => 'a', 'head_sha' => 'b', 'files_count' => 1, 'additions' => 3, 'is_throwaway' => true]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'guide.md', 'thread_diff_repository_id' => $docs->id, 'additions' => 3, 'deletions' => 0]);

    return $thread;
}

it('saves a thread with three repositories and their changes', function (): void {
    $thread = threadWithThreeRepositories(test()->jane);
    savePage('thread/families/repositories', $thread, [route('threads.pull-requests.show', $thread)]);
});

it('saves a thread whose repositories have pull requests, one with failing checks', function (): void {
    $thread = named(Thread::factory()->create(['title' => 'Move invoices to cursor pagination', 'repo' => 'acme/api', 'owner_user_id' => test()->jane->id]), 'thread01');
    ThreadRepository::factory()->for($thread)->withPullRequest(412)->create(['repo' => 'acme/api', 'pull_request_title' => 'Paginate invoices with a cursor', 'ci_status' => 'passing', 'merge_position' => 1]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(188)->create([
        'repo' => 'acme/web', 'pull_request_title' => 'Load invoices with a cursor', 'ci_status' => 'failing', 'merge_position' => 2, 'merge_reason' => 'This web app calls the new API.',
        'ci_checks' => [['name' => 'tests', 'state' => 'failing', 'durationSeconds' => 160, 'excerpt' => 'Expected a Load more button'], ['name' => 'lint', 'state' => 'passing', 'durationSeconds' => 28, 'excerpt' => null]],
    ]);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);

    savePage('thread/families/pull-requests-of-repositories', $thread, [route('threads.pull-requests.show', $thread)]);
});

it('saves a thread whose added repositories failed to clone or were denied, and one that cloned', function (): void {
    $thread = named(Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => test()->jane->id]), 'thread01');
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    $failed = ThreadRepository::factory()->changes()->failed()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'added_by' => 'claude', 'add_reason' => 'The change touches the web client']);
    $done = ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'sandbox_path' => '/home/yak/extras/api', 'added_by' => 'claude', 'add_reason' => 'The change touches the API']);
    $publisher = app(RepositoryCardPublisher::class);
    $publisher->publish($failed);
    $publisher->publish($done);
    User::factory()->create(['name' => 'Mia Admin', 'email' => 'mia@example.com', 'is_admin' => true]);
    $facts = ['description' => 'Loads vendor CSV exports into the warehouse on a schedule.', 'isPrivate' => true, 'language' => 'Python', 'defaultBranch' => 'main', 'pushedAt' => '2026-11-01T10:00:00+00:00'];
    $notInYak = new RepositoryAccessResult(false, 'acme/secret is not connected to Yak yet. An admin can connect it.', 'not_in_yak', $facts);
    $publisher->publishDenied($thread->id, 'acme/secret', 'context', 'Needs the schema', $notInYak);
    $publisher->publishDenied($thread->id, 'acme/asked', 'changes', null, $notInYak, ['id' => 99, 'name' => 'Jane Cooper'], '2026-12-15T15:12:00+00:00');
    $publisher->publishDenied($thread->id, 'acme/ghost', 'changes', null, new RepositoryAccessResult(false, 'Install the Yak GitHub app on acme/ghost, or ask an admin.', 'app_missing'));
    $publisher->publishDenied($thread->id, 'acme/docs', 'changes', null, $notInYak);
    test()->travelTo('2026-12-15 15:14:00');
    $publisher->publishConnected($thread->id, 'acme/docs');

    savePage('thread/families/added-repositories', $thread);
});

it('saves a thread with one repository and two changed files', function (): void {
    $thread = named(Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => test()->jane->id]), 'thread01');
    ThreadDiff::factory()->for($thread)->withFiles(2)->create();

    savePage('thread/families/single-repository', $thread);
});

/**
 * A main thread of Jane and Priya with two sub-threads: the website, which waits for a co-owner (Priya), and the docs,
 * which failed and carries a pull request.
 *
 * @return array{0: User, 1: Thread, 2: Thread, 3: Thread}
 */
function familyWaitingForACoOwner(User $jane): array
{
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $account = ClaudeAccount::factory()->create(['name' => 'Team account']);
    $parent = named(Thread::factory()->create(['title' => 'Add team invites', 'repo' => 'acme/app', 'claude_account_id' => $account->id, 'created_by_user_id' => $jane->id, 'owner_user_id' => $jane->id]), 'thread01');
    YakTask::factory()->create(['thread_id' => $parent->id, 'status' => TaskStatus::Success, 'started_by_user_id' => $jane->id]);
    $child = function (string $name, string $publicId, TaskStatus $status, TurnState $turn) use ($parent, $account, $jane): Thread {
        Repository::factory()->create(['slug' => "acme/{$name}", 'is_active' => true]);
        $child = named(Thread::factory()->child($parent)->create(['name' => $name, 'title' => "Build the {$name} part of the team invites", 'repo' => "acme/{$name}", 'kind' => ThreadKind::Implement, 'claude_account_id' => $account->id, 'brief' => "Build the {$name}."]), $publicId);
        ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo]);
        $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'status' => $status, 'started_by_user_id' => $jane->id]);
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => $turn, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(4)]);

        return $child;
    };
    $website = $child('customer-notifications', 'web00001', TaskStatus::AwaitingCoOwner, TurnState::Completed);
    $held = $website->tasks()->sole();
    CoOwnerRequest::factory()->create(['task_id' => $held->id, 'root_task_id' => $held->id, 'status' => CoOwnerRequestStatus::Pending, 'asked_user_ids' => [$priya->id]]);

    foreach ([$jane, $priya] as $person) {
        app(ThreadParticipants::class)->record($parent, $person);
    }

    $docs = $child('docs', 'dcs00001', TaskStatus::Failed, TurnState::Failed);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $docs->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'The link checker found 3 broken links.', 'delivered_at' => now()]);
    // With the button for the pull requests the header has little room left.
    app(ThreadPullRequestSync::class)->recordOpened($docs->repositories()->sole(), 19, 'https://github.com/acme/docs/pull/19', 'Build the docs part');

    return [$priya, $parent, $website, $docs];
}

it('saves the pages of a family whose sub-thread waits for a co-owner: as the owner, as the co-owner, and the failed sub-thread', function (): void {
    [$priya, $parent, , $docs] = familyWaitingForACoOwner(test()->jane);

    savePage('thread/families/co-owner-owner', $parent);
    test()->actingAs($priya);
    savePage('thread/families/co-owner-asked', $parent);
    savePage('thread/families/co-owner-failed-sub-thread', $docs);
});

/**
 * Priya's turn runs; Jonas and then Sam wrote while it ran, so their messages wait as their own requests.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: TaskRun}
 */
function threadWithTwoRequestsWaiting(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0);
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt', 'steer');
    [$thread, , $account] = threadWithTask();
    $thread->forceFill(['public_id' => 'thread01', 'title' => 'Add the export to the reports page'])->save();
    [$priya, $jonas, $sam] = [User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Sam Lee'])];
    $account->forceFill(['owner_user_id' => $priya->id])->save();
    $send = fn (User $person, string $text) => app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $send($priya, 'Add the export');
    $run = ThreadTurns::activeTurn($thread->refresh());
    $send($jonas, 'Show the full name on each card');
    $send($sam, 'Update the readme');

    return [$thread->refresh(), $priya, $jonas, $sam, $run];
}

it('saves a thread that works for one person while two requests wait: seen by one of the waiting', function (): void {
    [$thread, , $jonas] = threadWithTwoRequestsWaiting();
    test()->actingAs($jonas);

    savePage('thread/families/queue-working', $thread);
});

it('saves a thread whose queue a person stopped', function (): void {
    [$thread, $priya, $jonas] = threadWithTwoRequestsWaiting();
    test()->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();
    test()->actingAs($jonas);

    savePage('thread/families/queue-paused', $thread);
});

it('saves a thread whose last turn failed while requests wait', function (): void {
    [$thread, , $jonas] = threadWithTwoRequestsWaiting();
    test()->travel(241)->minutes();
    app(ThreadDriver::class)->tick();
    test()->actingAs($jonas);

    savePage('thread/families/queue-failed', $thread);
});

it('saves a thread that handed over to the next request, with how long it waited', function (): void {
    [$thread, $priya, , , $run] = threadWithTwoRequestsWaiting();
    test()->travel(3)->minutes();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    app(QueuedMessageRunner::class)->afterTurn($run->refresh());
    test()->actingAs($priya);

    savePage('thread/families/queue-handover', $thread);
});

it('saves a thread of one person with a request waiting, and the same after the person stopped', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0);
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt', 'steer');
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['public_id' => 'thread01', 'title' => 'Add the export to the reports page'])->save();
    $solo = User::factory()->create(['name' => 'Priya Nair']);
    app(ThreadTurns::class)->start($task, 'Add the export', $solo, null);
    app(ThreadMessageSender::class)->send($thread, $solo, new ThreadMessageInput('Then the docs', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));
    test()->actingAs($solo);
    savePage('thread/families/queue-solo', $thread);

    test()->actingAs($solo)->post(route('threads.stop', $thread))->assertRedirect();
    savePage('thread/families/queue-solo-stopped', $thread);
});

/**
 * Priya's team thread, built through the product's own entry points, and a second thread of hers for the sidebar.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function recapThread(): array
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);
    [$thread, $priya, $jonas] = recapWorld();
    $thread->forceFill(['public_id' => 'thread01'])->save();
    $other = Thread::factory()->create(['public_id' => 'thread02', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id, 'visibility' => 'team', 'title' => 'Another thread']);
    YakTask::factory()->create(['thread_id' => $other->id, 'started_by_user_id' => $priya->id]);

    return [$thread->refresh(), $priya, $jonas];
}

/** Priya has seen the thread; then Jonas asks Claude (finished with a closing line) and comments. */
function threadPriyaLeft(int $comments): Thread
{
    [$thread, $priya, $jonas] = recapThread();
    recapSeen($thread, $priya);
    test()->travel(2)->minutes();
    recapFinishedAsk($thread, $jonas, "Renamed the column.\n\nThe Won column is now Closed.");

    foreach (range(1, $comments) as $number) {
        recapComment($thread, $jonas, "Comment {$number} for the team, long enough to take some room in the conversation so that the page needs to scroll.");
    }

    test()->actingAs($priya);

    return $thread;
}

it('saves a thread that Priya left, where Jonas asked and wrote a comment', function (): void {
    savePage('thread/families/recap-returning', threadPriyaLeft(1), [route('threads.list')]);
});

it('saves a thread that Priya left, where Jonas wrote many comments', function (): void {
    savePage('thread/families/recap-many-comments', threadPriyaLeft(25));
});

it('saves a thread that Elena opens for the first time', function (): void {
    [$thread, , $jonas] = recapThread();
    recapComment($thread, $jonas, 'Hello from Jonas.');
    test()->actingAs(User::factory()->create(['name' => 'Elena Costa']));

    savePage('thread/families/recap-first-visit', $thread);
});

it('saves a thread that was stopped while a request waits, with news for Priya', function (): void {
    [$thread, $priya, $jonas] = recapThread();
    recapSeen($thread, $priya);
    test()->travel(2)->minutes();
    recapComment($thread, $jonas, 'Something new for Priya.');
    $run = recapAsk($thread->refresh(), $priya, 'Add the export');
    startRecapTurn($thread, $run);
    PendingSteeringMessage::queueFor($thread->headTask(), 'Show the full name on each card', 'slack', authorName: 'Sam Lee');
    app(ThreadTurns::class)->stop($thread->refresh(), $priya);

    savePage('thread/families/recap-paused', $thread);
});

it('saves a thread where Priya works alone and nothing is new', function (): void {
    [$thread, $priya] = recapThread();
    recapSeen($thread, $priya);
    ThreadView::query()->update(['last_seen_at' => now()->subDay()]);
    test()->travel(2)->minutes();
    recapFinishedAsk($thread, $priya, 'Done for you.');

    savePage('thread/families/recap-alone', $thread, [route('threads.list')]);
});

it('saves the start page of a person with several repositories', function (): void {
    foreach (['api', 'docs', 'web', 'cli', 'sdk', 'ops', 'secret'] as $name) {
        Repository::factory()->create(['slug' => "acme/{$name}", 'is_default' => $name === 'api']);
    }
    Repository::factory()->create(['slug' => 'beta/docs']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => test()->jane->id, 'validated_at' => now()]);

    SavedPage::matches('families/start', test()->get(route('threads.new')));
});

it('saves a thread with Linear tickets, and one that holds a ticket for an answer', function (): void {
    LinearOauthConnection::factory()->create();
    $thread = named(Thread::factory()->create(['title' => 'Add team invites', 'owner_user_id' => test()->jane->id, 'created_by_user_id' => test()->jane->id]), 'thread01');
    YakTask::factory()->create(['thread_id' => $thread->id]);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'identifier' => 'ENG-101', 'title' => 'Invite teammates by email', 'state_name' => 'In Progress', 'state_type' => 'started', 'assignee_name' => 'Jane Cooper', 'refreshed_at' => now()]);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'identifier' => 'ENG-102', 'title' => 'Show pending invites', 'state_name' => 'Done', 'state_type' => 'completed', 'assignee_name' => null, 'refreshed_at' => now()]);
    savePage('thread/families/linear-tickets', $thread);

    ThreadLinearIssue::query()->where('identifier', 'ENG-102')->update(['check_state' => 'asking']);
    savePage('thread/families/linear-check', $thread);
});

it('saves a thread without a repository, and the same with a page that it shared', function (): void {
    Storage::fake('artifacts');
    $thread = named(Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'title' => 'Write a short report', 'owner_user_id' => test()->jane->id, 'created_by_user_id' => test()->jane->id]), 'thread01');
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => Repository::WORKSPACE_SLUG]);
    savePage('thread/families/no-repository', $thread);

    Storage::disk('artifacts')->put('demo/report.html', '<h1>Meridian Clinics</h1>');
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => Artifact::SHARED_ROLE, 'filename' => 'report.html', 'disk_path' => 'demo/report.html']);
    savePage('thread/families/no-repository-with-page', $thread);
});

it('saves a thread that started without a repository and only reads one', function (): void {
    $thread = named(Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'title' => 'Map the channels', 'owner_user_id' => test()->jane->id, 'created_by_user_id' => test()->jane->id]), 'thread01');
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs']);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'additions' => 0, 'deletions' => 0, 'files_count' => 0]);

    savePage('thread/families/read-only-repository', $thread, [route('threads.pull-requests.show', $thread)]);
});

it('saves the board inside the app', function (): void {
    [$phoneUser, $device] = embedPhone();
    $phoneUser->forceFill(['name' => 'Jane Cooper', 'email' => 'jane.phone@example.com'])->save();
    $parent = familyBoardWorld($phoneUser);
    actingAsEmbed(embedSessionData($phoneUser, $device));
    $addresses = array_map(fn (string $part): string => "/threads/{$parent->public_id}/{$part}", ['events', 'stack']);

    SavedPage::matches('thread/families/embed-board', test()->get(route('app.embed.threads.show', $parent)), $addresses);
});

/**
 * A request that waits for a repository: Slack asked, and the repositories are the choices.
 *
 * @param  list<string>  $options
 */
function familyThreadWithoutRepository(array $options, TaskStatus $status = TaskStatus::AwaitingClarification): Thread
{
    foreach ($options === [] ? [] : [...$options, 'acme/other'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'is_active' => true]);
    }
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => $status, 'source' => 'slack', 'description' => "Show Jane in Cote d'Ivoire on the map", 'clarification_options' => $options, 'started_by_user_id' => test()->jane->id]);

    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);
    Thread::query()->whereKeyNot($thread->id)->delete();

    return named($thread, 'thread01');
}

it('saves a thread that asks which repository', function (): void {
    savePage('thread/families/awaiting-repository', familyThreadWithoutRepository(['acme/web', 'acme/api']), [route('threads.list')]);
});

it('saves a thread that asks which repository when none is offered', function (): void {
    savePage('thread/families/awaiting-repository-none', familyThreadWithoutRepository([], TaskStatus::Pending));
});

it('saves a thread that asks which repository from a long list', function (): void {
    savePage('thread/families/awaiting-repository-many', familyThreadWithoutRepository(array_map(fn (int $number): string => "acme/repository-{$number}", range(1, 25))));
});
