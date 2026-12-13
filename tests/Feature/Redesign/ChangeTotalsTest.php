<?php

use App\Channels\GitHub\AppService;
use App\Enums\ThreadSandboxState;
use App\Http\Resources\StackData;
use App\Http\Resources\ThreadPageData;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Stacks\ChildCardPublisher;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\ThreadChangeTotals;
use App\Services\Threads\ThreadDiffCapture;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\LocalGitSandboxManager;

function totalsThread(array $attributes = []): Thread
{
    $thread = Thread::factory()->create($attributes + ['repo' => 'acme/app']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/app']);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 40, 'additions' => 1000, 'deletions' => 500]);

    return $thread->fresh();
}

it('counts from the stored diff while no pull request has numbers', function () {
    $thread = totalsThread();

    expect(ThreadChangeTotals::forThread($thread))->toBe(['additions' => 1000, 'deletions' => 500, 'changedFiles' => 40]);
});

it('uses the numbers of an open pull request from GitHub', function () {
    $thread = totalsThread();
    $thread->repositories()->update(['additions' => 187, 'deletions' => 187, 'changed_files' => 100]);

    expect(ThreadChangeTotals::forThread($thread))->toBe(['additions' => 187, 'deletions' => 187, 'changedFiles' => 100]);
});

it('stores the numbers GitHub reports for a pull request', function () {
    config()->set('yak.channels.github.installation_id', 0);
    Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app']);
    $row = ThreadRepository::factory()->for(Thread::factory()->create())->withPullRequest(42)->create(['repo' => 'acme-app']);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['mergeable' => null, 'additions' => 12, 'deletions' => 3, 'changed_files' => 4]);

    $job = (new RefreshPullRequestMergeabilityJob('acme/app', 42))->withFakeQueueInteractions();
    $job->handle($github, app(PullRequestFacts::class));

    expect($row->fresh()->only(['additions', 'deletions', 'changed_files']))->toBe(['additions' => 12, 'deletions' => 3, 'changed_files' => 4]);
});

it('shows the same totals on the page, the stack list and the child card', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'repo' => 'acme/app']);
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id, 'created_by_user_id' => $viewer->id, 'repo' => 'acme/app']);
    ThreadRepository::factory()->for($child)->create(['repo' => 'acme/app', 'additions' => 231, 'deletions' => 189, 'changed_files' => 9]);
    ThreadDiff::factory()->create(['thread_id' => $child->id, 'files_count' => 283, 'additions' => 15463, 'deletions' => 12580]);

    $listed = collect(StackData::for($root, $viewer)['children'])->firstWhere('id', $child->public_id);
    app(ChildCardPublisher::class)->publish($child);
    $card = ThreadEvent::query()->where('thread_id', $root->id)->where('type', 'child')->latest('id')->first()->payload;
    $totals = ThreadChangeTotals::forThread($child);

    expect($totals)->toBe(['additions' => 231, 'deletions' => 189, 'changedFiles' => 9])
        ->and($listed['filesChanged'])->toBe(9)
        ->and([$card['additions'], $card['deletions'], $card['filesChanged']])->toBe([231, 189, 9])
        ->and(ThreadPageData::build($child, $viewer)['diffTotals'])->toBe(['additions' => 231, 'deletions' => 189, 'filesCount' => 9]);
});

describe('with a real clone', function () {
    beforeEach(function () {
        $this->tempDir = sys_get_temp_dir() . '/yak-totals-' . uniqid();
        mkdir($this->tempDir, 0777, true);
        $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
        app()->instance(SandboxManager::class, $this->git);
        $this->thread = Thread::factory()->create(['branch' => $this->git->branch, 'sandbox_state' => ThreadSandboxState::Running]);
    });

    afterEach(fn () => File::deleteDirectory($this->tempDir));

    function gitRun(string $path, array $command): void
    {
        Process::path($path)->run($command)->throw();
    }

    function advanceDefaultBranchAndMergeItWithoutTracking(): void
    {
        $git = test()->git;
        $other = test()->tempDir . '/other';
        gitRun(test()->tempDir, ['git', 'clone', $git->bare, $other]);
        file_put_contents("{$other}/upstream.txt", "upstream\n");
        gitRun($other, ['git', 'add', '-A']);
        gitRun($other, ['git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', 'commit', '-m', 'Upstream']);
        gitRun($other, ['git', 'push', 'origin', 'main']);
        // Brings main into the branch without moving origin/main, as a sandbox with an old copy of main would.
        gitRun($git->workspace, ['git', 'fetch', $git->bare, 'main:refs/yak-test/main']);
        gitRun($git->workspace, ['git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', 'merge', '--no-edit', 'refs/yak-test/main']);
    }

    it('fetches the default branch before the count', function () {
        advanceDefaultBranchAndMergeItWithoutTracking();
        file_put_contents($this->git->workspace . '/mine.txt', "mine\n");

        $diff = app(ThreadDiffCapture::class)->capture($this->thread);

        expect($diff->files->pluck('path')->all())->toBe(['mine.txt'])
            ->and($diff->base_sha)->toBe($this->git->git(['rev-parse', 'main']));
    });

    it('keeps the old base when the fetch fails', function () {
        $oldBase = $this->git->git(['rev-parse', 'main']);
        gitRun($this->git->workspace, ['git', 'remote', 'set-url', 'origin', $this->tempDir . '/gone.git']);
        file_put_contents($this->git->workspace . '/mine.txt', "mine\n");

        $diff = app(ThreadDiffCapture::class)->capture($this->thread);

        expect($diff->base_sha)->toBe($oldBase)
            ->and($diff->files->pluck('path')->all())->toBe(['mine.txt']);
    });
});
