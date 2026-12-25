<?php

use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Jobs\Threads\PublishHeldWorkJob;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\FinishedWithoutPullRequest;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->tempDir = sys_get_temp_dir() . '/yak-held-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    // Each thread has its own checkout, as each sandbox has its own disk.
    $this->git = new class extends LocalGitSandboxManager
    {
        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            $main = $this->workspace;
            $this->workspace = $thread->primaryRepository->sandbox_path ?? $main;

            try {
                return parent::exec($thread, $command, $stdin, $env, $timeout);
            } finally {
                $this->workspace = $main;
            }
        }
    };
    $this->git = $this->git::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh', 'expire', 'refresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);

    Repository::factory()->create(['slug' => 'acme/app', 'default_branch' => 'main', 'ci_system' => 'none']);
    $this->owner = User::factory()->create(['name' => 'Jane Cooper']);
    $this->root = Thread::factory()->private($this->owner)->create(['repo' => 'acme/app', 'title' => 'The plan']);
    YakTask::factory()->create(['thread_id' => $this->root->id, 'repo' => 'acme/app', 'status' => TaskStatus::Success, 'branch_name' => null, 'started_by_user_id' => $this->owner->id]);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

/**
 * A sub-thread with a running sandbox whose turn just ended, one commit that GitHub does not have and one changed file.
 *
 * @return array{child: Thread, task: YakTask, run: TaskRun, path: string}
 */
function subThreadWithWork(object $test, string $name, TurnState $state = TurnState::Completed, array $thread = []): array
{
    $branch = "yak/plan/{$name}";
    $path = "{$test->tempDir}/{$name}";
    $test->git->git(['worktree', 'add', $path, '-b', $branch, 'origin/main'], $test->git->workspace);
    file_put_contents("{$path}/{$name}.txt", "{$name}\n");
    $test->git->git(['add', '-A'], $path);
    $test->git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', "Add {$name}"], $path);
    file_put_contents("{$path}/unsaved.txt", "half done\n");

    $child = Thread::factory()->child($test->root)->create([
        'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => $branch, 'name' => $name, 'title' => ucfirst($name),
        'sandbox_container' => "yak-thread-{$name}", 'sandbox_state' => ThreadSandboxState::Running, ...$thread,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary, 'branch' => $branch, 'sandbox_path' => $path]);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'source' => YakTask::SOURCE_STACK, 'status' => TaskStatus::Running, 'branch_name' => $child->opens_pull_request ? $branch : null, 'started_by_user_id' => $test->owner->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $child->id, 'kind' => TaskRunKind::Initial, 'turn_state' => $state, 'last_result_event' => $state === TurnState::Completed ? resultEvent("Wrote {$name}") : null]);

    return ['child' => $child, 'task' => $task, 'run' => $run, 'path' => $path];
}

/** The branches that GitHub has. */
function publishedBranches(object $test): array
{
    return explode("\n", $test->git->git(['branch', '--format=%(refname:short)']));
}

/** Runs the jobs that publish what waited, as the queue does. */
function runPublishJobs(): void
{
    Queue::pushed(PublishHeldWorkJob::class)->each(fn (PublishHeldWorkJob $job) => app()->call([$job, 'handle']));
}

test('the last failed try of a held sub-thread keeps its commits', function () {
    config()->set('yak.threads.failure_retries', 2);
    ['child' => $child, 'run' => $run, 'path' => $path, 'task' => $task] = subThreadWithWork($this, 'docs', TurnState::Failed, ['failure_retries' => 2]);

    event(new TurnFailed($run));
    runFinisher($run, FinishRunYakTurnJob::class);

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and(array_column($this->git->calls, 'operation'))->not->toContain('destroy')
        ->and($this->git->git(['show', 'HEAD:unsaved.txt'], $path))->toBe('half done')
        ->and($this->git->git(['show', 'HEAD:docs.txt'], $path))->toBe('docs')
        ->and(publishedBranches($this))->toBe(['main']);

    // The sweep finds the stopped sandbox again and again, also after its time to live, and does not wake it.
    $callCount = count($this->git->calls);
    $this->travel(30)->days();
    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)->and($this->git->calls)->toHaveCount($callCount);
});

test('the owner agrees once and every finished sub-thread gets its pull request', function () {
    $docs = subThreadWithWork($this, 'docs');
    $api = subThreadWithWork($this, 'api');
    $web = subThreadWithWork($this, 'web', TurnState::Failed, ['failure_retries' => 2]);

    foreach ([$docs, $api, $web] as $part) {
        runFinisher($part['run'], FinishRunYakTurnJob::class);
        expect($part['child']->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
    }

    expect(publishedBranches($this))->toBe(['main'])
        ->and(ThreadNoticeData::for($this->root->fresh(), $this->owner))->toMatchArray(['kind' => 'publish_held', 'title' => 'Publish 3 branches to GitHub?', 'canPublish' => true])
        ->and(ThreadNoticeData::for($this->root->fresh(), $this->owner)['body'])->toContain('Docs, Api and Web')
        ->and(ThreadNoticeData::for($docs['child']->fresh(), $this->owner))->toMatchArray(['kind' => 'publish_held', 'title' => 'Not on GitHub yet', 'canPublish' => false]);

    $rows = ThreadBoardData::for($this->root->fresh(), $this->owner)['rows'];
    expect(array_unique(array_column($rows, 'stateText')))->toBe(['Waits for the owner to publish']);

    // Somebody the thread is shared with reads what waits, and cannot answer for the owner.
    $guest = User::factory()->create(['name' => 'Sam Lee']);
    ThreadShare::factory()->create(['thread_id' => $this->root->id, 'user_id' => $guest->id]);
    expect(ThreadNoticeData::for($this->root->fresh(), $guest))->toMatchArray(['title' => '3 branches are not on GitHub yet', 'canPublish' => false]);

    $this->actingAs($this->owner)->postJson(route('threads.pull-request.store', $this->root))->assertUnprocessable();
    Queue::assertNotPushed(PublishHeldWorkJob::class);
    $pageKey = ThreadShowChanged::key($this->root->id);

    $this->actingAs($this->owner)->post(route('threads.pull-request.store', $this->root), ['acknowledged_private_publish' => true])->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);

    // The pages of the people it is shared with take the question away as well.
    expect(ThreadShowChanged::key($this->root->id))->not->toBe($pageKey)
        ->and(ThreadBoardData::for($this->root->fresh(), $guest)['rows'][0]['stateText'])->toBe('Not on GitHub yet');

    expect(ThreadNoticeData::for($this->root->fresh(), $this->owner))->toBeNull()
        ->and(ThreadNoticeData::for($docs['child']->fresh(), $this->owner))->toBeNull();

    runPublishJobs();

    expect(publishedBranches($this))->toEqualCanonicalizing(['main', 'yak/plan/docs', 'yak/plan/api', 'yak/plan/web'])
        ->and($this->git->git(['show', 'yak/plan/web:unsaved.txt']))->toBe('half done');

    foreach ([$docs, $api, $web] as $part) {
        Queue::assertPushed(CreatePullRequestJob::class, fn (CreatePullRequestJob $job): bool => $job->task->is($part['task']) && $job->task->branch_name === $part['child']->branch);
        expect($part['child']->fresh())->sandbox_state->toBe(ThreadSandboxState::Destroyed)->unpushed_commits_error->toBeNull();
    }

    Queue::assertPushed(CreatePullRequestJob::class, 3);
});

test('the branch of a sub-thread without a pull request of its own goes to the main thread after the owner agreed', function () {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs', thread: ['opens_pull_request' => false]);
    event(new TurnCompleted($run));
    runFinisher($run, FinishRunYakTurnJob::class);
    $result = StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Result)->sole();

    expect($result->text)->toContain('until the owner of this private thread publishes them')->and($result->branch)->toBeNull();
    expect(ThreadBoardData::for($this->root->fresh(), $this->owner))->readyCount->toBe(0)->rows->{0}->stateText->toBe('Waits for the owner to publish');

    $this->actingAs($this->owner)->post(route('threads.pull-request.store', $this->root), ['acknowledged_private_publish' => true])->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);
    runPublishJobs();

    expect(publishedBranches($this))->toContain('yak/plan/docs')
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->latest('id')->first())->branch->toBe('yak/plan/docs')->text->toContain('Its branch is on GitHub now');
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

test('a teleport of the owner never publishes held work in the background', function () {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);
    Teleport::factory()->create(['thread_id' => $child->id, 'user_id' => $this->owner->id]);

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();
    Queue::assertNotPushed(PublishHeldWorkJob::class);
    app()->call([new PublishHeldWorkJob($child->id), 'handle']);

    expect(publishedBranches($this))->toBe(['main'])->and($child->fresh()->unpushed_commits_error)->toBe(ThreadPublishGuard::HELD_MESSAGE);
});

test('held work waits for a free sandbox instead of failing', function () {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);
    $this->root->update(['publish_acknowledged_at' => now()]);
    config()->set('yak.threads.awake_cap', 0);

    $job = (new PublishHeldWorkJob($child->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(30);
    expect(publishedBranches($this))->toBe(['main'])
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Failure)->exists())->toBeFalse();
});

test('a sub-thread is not finished without a pull request while the commits that its owner published wait for a sandbox', function () {
    ['child' => $child, 'run' => $run, 'task' => $task] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Success);
    config()->set('yak.threads.awake_cap', 0);

    $this->actingAs($this->owner)->post(route('threads.pull-request.store', $child), ['acknowledged_private_publish' => true])->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);

    expect(ThreadPublishGuard::waitsForOwner($child->fresh()))->toBeFalse()
        ->and(publishedBranches($this))->toBe(['main'])
        ->and(FinishedWithoutPullRequest::reason($child->fresh()))->toBeNull();
});

test('the people hear that all of it is ready when the last held commits reach GitHub after the pull request opened', function () {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);
    $child->primaryRepository()->update(['pull_request_number' => 1, 'pull_request_url' => 'https://github.com/acme/app/pull/1', 'pull_request_state' => 'open']);
    $this->root->update(['publish_acknowledged_at' => now()]);

    app()->call([new PublishHeldWorkJob($child->id), 'handle']);

    expect($child->fresh()->unpushed_commits_error)->toBeNull()->and($this->root->fresh()->all_ready_notified_at)->not->toBeNull();
});

test('a push that GitHub refuses after the owner agreed is tried again and keeps the sandbox', function () {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);
    $this->root->update(['publish_acknowledged_at' => now()]);
    $this->git->rejectPushes();

    $job = (new PublishHeldWorkJob($child->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(300);
    expect($child->fresh())->sandbox_state->not->toBe(ThreadSandboxState::Destroyed)->unpushed_commits_attempts->toBe(1)
        ->and(ThreadNoticeData::for($child->fresh(), $this->owner))->toMatchArray(['kind' => 'push_failed']);
});

test('deleting the family throws the held work away', function () {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);

    app(ThreadSandbox::class)->destroy($child->fresh());
    expect($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);

    app(ThreadDeleter::class)->delete($this->root->fresh());

    expect(array_column($this->git->calls, 'operation'))->toContain('destroy')->and(publishedBranches($this))->toBe(['main']);
});

test('held work goes to GitHub when the job was lost or the thread was opened to the team', function (Closure $free) {
    ['child' => $child, 'run' => $run] = subThreadWithWork($this, 'docs');
    runFinisher($run, FinishRunYakTurnJob::class);
    $this->artisan('yak:thread-sandboxes')->assertSuccessful();
    Queue::assertNotPushed(PublishHeldWorkJob::class);

    $free($this->root);
    $this->artisan('yak:thread-sandboxes')->assertSuccessful();
    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    Queue::assertPushed(PublishHeldWorkJob::class, 1);
    runPublishJobs();
    expect(publishedBranches($this))->toContain('yak/plan/docs')->and($child->fresh()->unpushed_commits_error)->toBeNull();
})->with([
    'the owner agreed' => [function (Thread $root): void {
        $root->update(['publish_acknowledged_at' => now()]);
    }],
    'the thread belongs to the team now' => [function (Thread $root): void {
        $root->update(['visibility' => 'team']);
    }],
]);

test('publishing held work leaves out files that a stopped turn left loose in an extra repository', function () {
    $path = "{$this->tempDir}/extra";
    $this->git->git(['worktree', 'add', $path, '-b', 'yak/extra', 'origin/main'], $this->git->workspace);
    file_put_contents("{$path}/stub.txt", "test setup\n");
    $this->root->forceFill(['publish_acknowledged_at' => now(), 'branch' => $this->git->branch, 'sandbox_container' => 'yak-thread-root', 'sandbox_state' => ThreadSandboxState::Running])->save();
    ThreadRepository::factory()->create(['thread_id' => $this->root->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary, 'branch' => $this->git->branch, 'sandbox_path' => $this->git->workspace]);
    ThreadRepository::factory()->create(['thread_id' => $this->root->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/extra', 'sandbox_path' => $path, 'setup_status' => 'ready']);

    app()->call([new PublishHeldWorkJob($this->root->id), 'handle']);

    expect(publishedBranches($this))->not->toContain('yak/extra')
        ->and($this->git->git(['status', '--porcelain'], $path))->toBe('?? stub.txt');
});
