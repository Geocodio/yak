<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RunnerState;
use App\Enums\StopKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\BranchDeployment;
use App\Models\CoOwnerRequest;
use App\Models\DailyCost;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\TelemetryEvent;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\SkillsCatalog;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Process;
use Tests\Support\InMemoryThreadEventWindow;
use Tests\Support\SavedPage;

/*
 * The thread pages that the phone page tests (tests/Pages/phone) open: long unbroken tokens in titles, steps and
 * messages, as real ones carry them, and one state for every card and board that a phone draws.
 */
function phoneLongToken(): string
{
    return 'Tests\\Billing\\Integration\\Listeners\\SendMonthlyReportByEmailTest';
}

/**
 * A thread with a request, a run with a few steps and an answer, and enough lines to make the page scroll.
 *
 * @param  array<string, mixed>  $threadAttributes
 * @param  array<string, mixed>  $taskAttributes
 * @return array{0: Thread, 1: YakTask, 2: TaskRun}
 */
function phoneConversation(User $viewer, array $threadAttributes = [], array $taskAttributes = []): array
{
    $repository = Repository::query()->where('slug', 'acme/app')->first() ?? Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'is_active' => true]);
    $thread = Thread::factory()->create([
        'public_id' => 'thread01',
        'repo' => $repository->slug,
        'title' => 'Fix flaky test ' . phoneLongToken() . ' on commit a1b2c3d4e5f60718293a4b5c6d7e8f90',
        'source' => ThreadSource::Slack,
        'source_reference' => 'a-deliberately-long-channel-name-for-the-slack-source-line',
        'starter_name' => 'Jane Cooper',
        'branch' => 'yak/flaky-test-commit-a1b2c3d4e5f60718293a4b5c6d7e8f90',
        'created_by_user_id' => $viewer->id,
        'owner_user_id' => $viewer->id,
        ...$threadAttributes,
    ]);
    $task = YakTask::factory()->success()->create([
        'thread_id' => $thread->id,
        'repo' => $repository->slug,
        'source' => 'slack',
        'author_name' => 'Jane Cooper',
        'description' => 'Remove the importer that nobody uses any more. ' . str_repeat('This sentence makes the request long enough to fold. ', 10),
        'branch_name' => $thread->branch,
        'pr_url' => 'https://github.com/acme/app/pull/42',
        'pr_number' => 42,
        'pr_opened_at' => now(),
        ...$taskAttributes,
    ]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'commits' => 2, 'started_at' => now()->subHour()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => $task->description]);
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'CI result received', 'metadata' => ['passed' => true], 'created_at' => now()->subMinutes(30)]);

    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 2, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Bash', 'input' => ['command' => 'git rm app/Importer.php && vendor/bin/pest --filter=' . str_replace('\\', '\\\\', phoneLongToken())]]]]]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 3, 'type' => 'entry', 'payload' => ['role' => 'tool_result', 'toolUseId' => 'toolu_1', 'isError' => false, 'text' => 'rm app/Importer.php']]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 4, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => 'I removed the importer.', 'html' => '<p>I removed the importer. See https://github.com/acme/app/commit/a1b2c3d4e5f60718293a4b5c6d7e8f90</p>']]]]);

    foreach (range(5, 20) as $sequence) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => "Step {$sequence}", 'html' => "<p>Step {$sequence} of the longer conversation that makes the page scroll.</p>"]]]]);
    }
    $thread->forceFill(['event_sequence' => 20])->save();

    // The pull request is recorded last: it appends an event of its own.
    if ($task->pr_number !== null) {
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug, 'pull_request_url' => $task->pr_url, 'pull_request_number' => $task->pr_number, 'pull_request_state' => null]);
    }

    return [$thread, $task, $run];
}

/** A task that ended without a pull request. */
function phoneWithoutPullRequest(array $attributes = []): array
{
    return ['status' => 'failed', 'pr_url' => null, 'pr_number' => null, 'pr_opened_at' => null, ...$attributes];
}

beforeEach(function (): void {
    SavedPage::start();
    // The skills page reads installed plugins and bundled skills from these directories; missing ones keeps the saved page the same on every machine.
    config()->set('yak.plugins_dir', sys_get_temp_dir() . '/yak-no-plugins');
    config()->set('yak.skills_dir', sys_get_temp_dir() . '/yak-no-skills');
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $this->jane = User::factory()->withGitHub(4242, 'janecooper')->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves a finished thread with an open pull request', function (): void {
    phoneConversation($this->jane);

    SavedPage::thread('thread/phone/finished', Thread::query()->firstOrFail());
});

it('saves a thread that stopped, beside one that waits for a co-owner', function (): void {
    [$stopped, $task] = phoneConversation($this->jane, ['public_id' => 'thread02', 'title' => 'Stopped thread'], phoneWithoutPullRequest(['stop_kind' => StopKind::YakStopped, 'stop_summary' => 'CI failed twice on the same test.']));
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'CI result received', 'metadata' => ['passed' => false], 'created_at' => now()]);
    [$held, $heldTask] = phoneConversation($this->jane, ['public_id' => 'thread01', 'title' => 'Held thread'], phoneWithoutPullRequest(['status' => 'awaiting_co_owner', 'started_by_user_id' => User::factory()->create(['name' => 'Sam Lee'])->id]));
    $request = CoOwnerRequest::factory()->create([
        'task_id' => $heldTask->id,
        'repository_id' => Repository::query()->where('slug', 'acme/app')->value('id'),
        'asked_user_ids' => [$this->jane->id],
        'status' => CoOwnerRequestStatus::Pending,
        'additions' => 84,
        'deletions' => 2,
        'file_count' => 3,
    ]);
    cache()->put("co-owner-write-access:{$request->repository_id}:{$this->jane->github_id}", 'write', now()->addMinutes(10));

    SavedPage::thread('thread/phone/stopped', $stopped);
    SavedPage::thread('thread/phone/co-owner', $held);
});

it('saves a thread with the early warning card', function (): void {
    phoneConversation($this->jane, [], phoneWithoutPullRequest([
        'status' => 'running',
        'started_by_user_id' => $this->jane->id,
        'early_warning' => ['areas' => [['name' => 'API response pipeline', 'risk' => 'high']], 'state' => 'shown'],
    ]));

    SavedPage::thread('thread/phone/early-warning', Thread::query()->firstOrFail());
});

it('saves a thread with an open question form', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'title' => 'Add team invites', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);
    YakTask::factory()->withClarificationQuestions([
        ['id' => 'scope', 'header' => 'Scope', 'question' => 'Which scope?', 'options' => [['label' => 'Small', 'description' => 'Just pay as you go'], ['label' => 'Large', 'description' => 'Everyone']], 'multi_select' => false],
    ])->create(['thread_id' => $thread->id, 'started_by_user_id' => $this->jane->id]);

    SavedPage::thread('thread/phone/question', $thread);
});

it('saves a thread that runs a long turn with a queued message', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'title' => 'Add team invites', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'runner_state' => RunnerState::Busy, 'model' => 'sonnet']);
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'started_at' => now()->subMinutes(10), 'started_by_user_id' => $this->jane->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinutes(10)]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    $sequence = 2;

    foreach (range(1, 120) as $index) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => "m{$index}", 'blocks' => [['type' => 'text', 'text' => ''], ['type' => 'tool_use', 'id' => "t{$index}", 'name' => 'Bash', 'input' => ['command' => "echo {$index}"]]]]]);
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence + 1, 'type' => 'entry', 'payload' => ['role' => 'tool_result', 'toolUseId' => "t{$index}", 'isError' => false, 'text' => (string) $index]]);
        $sequence += 2;
    }

    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => 'answer', 'blocks' => [['type' => 'text', 'text' => 'Done', 'html' => '<p>' . str_repeat('A long answer that fills the width of the conversation. ', 6) . '</p>']]]]);
    $thread->forceFill(['event_sequence' => $sequence])->save();
    app(ThreadTurns::class)->steer($thread, 'add docs afterwards and a very long unbroken token a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90', $this->jane, null, source: 'thread', isQueueOnly: true);

    SavedPage::thread('thread/phone/running', $thread);
});

it('saves a thread with changes, two repositories, a preview and the files of the sandbox', function (): void {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $thread = Thread::factory()->private($this->jane)->create([
        'public_id' => 'thread01',
        'title' => 'Resize the widgets',
        'repo' => 'acme/widgets',
        'branch' => 'yak/widgets',
        'preview_hostname' => 'widgets.yak.example.com',
        'sandbox_state' => ThreadSandboxState::Running,
        'runner_state' => RunnerState::Idle,
        'created_by_user_id' => $this->jane->id,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets', 'role' => 'primary']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/site', 'role' => 'changes']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);
    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 1, 'additions' => 1, 'deletions' => 1]);
    $diffFile = ThreadDiffFile::factory()->for($diff, 'diff')->create([
        'path' => 'app/Http/Controllers/Invitations/TeamInvitationController.php',
        'additions' => 1,
        'deletions' => 1,
        'patch' => "@@ -1,3 +1,3 @@\n <?php\n-\$size = 1;\n+\$size = 2;\n return \$size;\n",
    ]);
    $sandboxes->queueExecResult(Process::result("f\t3\tapp/Http/Controllers/Invitations/TeamInvitationController.php\0f\t3\tother.txt\0"));
    $bytes = "<?php\n\$size = 2;\nreturn \$size;\n";
    $sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));

    SavedPage::thread('thread/phone/changes', $thread, [
        route('threads.diff.files.show', [$thread, $diffFile]),
        route('threads.files.tree', $thread) . '?scope=repo&path=',
        route('threads.files.show', $thread) . '?scope=repo&path=app/Http/Controllers/Invitations/TeamInvitationController.php',
    ]);
});

it('saves a parent with two sub-threads, a sub-thread, and its page in a frame', function (): void {
    $parent = Thread::factory()->create(['public_id' => 'thread01', 'title' => 'Add team invites', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'runner_state' => RunnerState::Idle]);
    $first = Thread::factory()->child($parent)->create(['public_id' => 'thread02', 'title' => 'Mention team invites on the pricing page', 'created_by_user_id' => $this->jane->id, 'kind' => 'research']);
    Thread::factory()->child($parent)->create(['public_id' => 'thread03', 'title' => 'Second part', 'created_by_user_id' => $this->jane->id]);
    ThreadRepository::factory()->for($first)->withPullRequest(77)->create();
    app(ThreadEventPublisher::class)->append($parent->id, 'child.result', ['id' => 1, 'childThreadId' => $first->public_id, 'title' => 'Read the website README', 'kind' => 'research', 'state' => 'done', 'reason' => null, 'text' => 'The README', 'html' => '<p>The README</p>']);

    SavedPage::thread('thread/phone/parent', $parent);
    SavedPage::thread('thread/phone/sub-thread', $first);
    SavedPage::thread('thread/phone/frame', $first, query: '?panel=1');
});

it('saves the pages of the dashboard with long unbroken text in every table', function (): void {
    $repository = Repository::factory()->create(['slug' => 'a-repository-with-a-deliberately-long-slug-name', 'github_full_name' => 'acme/api']);
    $task = YakTask::factory()->success()->create(['repo' => $repository->slug, 'description' => str_repeat('A long description without any natural break points ', 4), 'pr_number' => 9, 'pr_url' => 'https://example.com/pr/9']);
    YakTask::factory()->success()->create([
        'repo' => $repository->slug,
        'source' => 'sentry',
        'external_url' => 'https://sentry.example.com/organizations/acme/issues/7012345678/',
        'external_id' => 'flaky-test:commit:a1b2c3d4e5f60718293a4b5c6d7e8f90',
        'branch_name' => 'yak/flaky-test-commit-a1b2c3d4e5f60718293a4b5c6d7e8f90',
        'description' => 'Fix flaky test: ' . phoneLongToken() . ' > it posts the alert',
    ]);
    Observation::factory()->create(['repo' => $repository->slug]);
    Observation::factory()->create([
        'repo' => $repository->slug,
        'subject' => phoneLongToken() . '::test_it_posts_the_alert_with_the_customer_timezone',
        'summary' => 'Flaky test ' . phoneLongToken() . ' failed on commit a1b2c3d4e5f60718293a4b5c6d7e8f90',
        'reference_url' => 'https://github.com/acme/api/actions/runs/10000000001/job/20000000001',
    ]);
    $deployment = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'long_lived' => true, 'branch_name' => 'yak/flaky-test-commit-a1b2c3d4e5f60718293a4b5c6d7e8f90']);
    DailyCost::factory()->create();
    TelemetryEvent::factory()->count(3)->create(['yak_task_id' => $task->id]);
    TelemetryEvent::factory()->create(['yak_task_id' => $task->id, 'properties' => ['stages' => ['clone' => 1200, 'install' => 48000], 'error' => 'Process exited with code 1: vendor/bin/pest --filter=SendMonthlyReportByEmailTest']]);
    // The outliers table only gets a row from a run that has a total time.
    TaskRun::factory()->create(['yak_task_id' => $task->id]);

    SavedPage::matches('observations/index', $this->get(route('observations')));
    SavedPage::matches('deployments/index', $this->get(route('deployments')));
    SavedPage::matches('deployments/show', $this->get(route('deployments.show', $deployment)));
    SavedPage::matches('analytics/index', $this->get(route('analytics')));
    SavedPage::matches('costs/index', $this->get(route('costs')));
    SavedPage::matches('phone/repositories', $this->get(route('repos')));
    SavedPage::matches('phone/repository-edit', primedRepositoryGet(route('repos.edit', $repository)));
    SkillsCatalog::refreshStored();

    SavedPage::matches('phone/skills', $this->get(route('skills')));
});

it('saves the walkthrough player', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'title' => 'Add the map']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_title' => 'Add the map with a deliberately_long_unbroken_title_that_cannot_wrap_at_all_in_a_phone']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'github', 'pr_url' => 'https://github.com/acme/app/pull/7', 'public_id' => 'task0001']);
    Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => 'cut', 'filename' => 'cut.mp4', 'disk_path' => "{$task->id}/cut.mp4"]);
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'duration_seconds' => 88.0]);

    // The video address is absolute: it is saved on the host that the page tests answer for.
    SavedPage::matches('phone/walkthrough', $this->get('http://yak.test' . route('walkthroughs.show', $task, false)));
});
