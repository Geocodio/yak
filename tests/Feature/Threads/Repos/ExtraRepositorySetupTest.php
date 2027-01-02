<?php

use App\DataTransferObjects\RepositorySetupResult;
use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadSandboxState;
use App\Events\ThreadRepositoryChanged;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Datasets\DatasetClones;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    foreach (['acme/one', 'acme/two'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug, 'github_visibility' => 'private']);
    }
});

function extrasThread(): Thread
{
    return Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', 'branch' => 'yak/thread-branch']);
}

function extraRow(Thread $thread, string $repo, string $state = 'changes'): ThreadRepository
{
    return ThreadRepository::factory()->{$state}()->create([
        'thread_id' => $thread->id,
        'repo' => $repo,
        'setup_status' => RepositorySetupStatus::Pending,
    ]);
}

/** Output of the clone script for the given [exit, log] pairs. */
function cloneOutput(array $repos): string
{
    $output = '';
    foreach ($repos as $index => [$exit, $log]) {
        $output .= "@@YAK_BEGIN {$index}\n{$log}\n@@YAK_EXIT {$index} {$exit} 3\n";
    }

    return $output;
}

/** Output of the inspect script: [hasSetup, head, config, files] per repo. */
function inspectOutput(array $repos): string
{
    $output = '';
    foreach ($repos as $index => [$hasSetup, $head, $config, $files]) {
        $output .= "@@YAK_INSPECT {$index}\n" . ($hasSetup ? "@@YAK_SETUP\n" : '') . "@@YAK_HEAD\n{$head}\n@@YAK_CONFIG\n{$config}\n@@YAK_FILES\n{$files}\n@@YAK_END\n";
    }

    return $output;
}

function queueExtras(string ...$outputs): void
{
    foreach ($outputs as $output) {
        app(SandboxManager::class)->queueExecResult(Process::result($output));
    }
}

test('marks one repo failed and keeps the other ready when two setup scripts run in parallel', function () {
    $thread = extrasThread();
    $first = extraRow($thread, 'acme/one');
    $second = extraRow($thread, 'acme/two');

    queueExtras(
        cloneOutput([[0, ''], [0, '']]),
        inspectOutput([[true, 'aaa', '', ''], [true, 'bbb', '', '']]),
        "@@YAK_BEGIN 0\ncontainer name already in use\n@@YAK_EXIT 0 1 2\n@@YAK_BEGIN 1\nok\n@@YAK_EXIT 1 0 2\n",
    );

    $results = app(ExtraRepositorySetup::class)->setUpAll($thread, collect([$first, $second]));

    expect($results)->toHaveCount(2)
        ->and($results[0])->toBeInstanceOf(RepositorySetupResult::class)
        ->and($results[0]->status)->toBe(RepositorySetupStatus::Failed)
        ->and($results[0]->error)->toBe('container name already in use (exit 1)')
        ->and($results[1]->status)->toBe(RepositorySetupStatus::Ready)
        ->and($first->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed)
        ->and($first->fresh()->setup_error)->toBe('container name already in use (exit 1)')
        ->and($second->fresh()->setup_status)->toBe(RepositorySetupStatus::Ready)
        ->and($second->fresh()->last_refresh_commit)->toBe('bbb');
});

test('clones a repository with a short name in Yak by its full name on GitHub', function () {
    Repository::factory()->create(['slug' => 'docs', 'github_full_name' => 'acme/docs', 'github_visibility' => 'private']);
    $thread = extrasThread();
    $row = extraRow($thread, 'docs');
    queueExtras(cloneOutput([[0, '']]), inspectOutput([[false, 'aaa', '', '']]));

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    $script = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->values()[0]['arguments']['stdin'];
    expect($script)->toContain("'https://github.com/acme/docs.git'");
});

test('the clone script skips only the clone for an existing checkout and still checks out the thread branch', function () {
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');

    queueExtras(cloneOutput([[0, '']]), inspectOutput([[false, 'aaa', '', '']]));

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    $script = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->values()[0]['arguments']['stdin'];
    expect($script)->toContain('.git ] || git clone')
        ->not->toContain('exit 0')
        ->toContain("git checkout -B 'yak/thread-branch'");
});

test('a failed clone keeps the row as failed and skips setup', function () {
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');

    // A setup script that would run, if a failed clone were still inspected.
    queueExtras(cloneOutput([[128, 'fatal: repository not found']]), inspectOutput([[true, 'aaa', '', '']]));

    $result = app(ExtraRepositorySetup::class)->setUp($thread, $row);

    expect($result->status)->toBe(RepositorySetupStatus::Failed)
        ->and($row->fresh()->setup_error)->toBe('fatal: repository not found (exit 128)')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toHaveCount(1);
});

test('scrubs build credentials from stored output', function () {
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');
    Repository::query()->where('slug', 'acme/one')->firstOrFail()->update(['build_credentials' => ['NPM_TOKEN' => 'sekret-value']]);

    queueExtras(
        cloneOutput([[0, 'cloning from https://x-token:abc123@github.com/acme/one.git']]),
        inspectOutput([[true, 'aaa', '', '']]),
        "@@YAK_BEGIN 0\nusing sekret-value to log in\n@@YAK_EXIT 0 1 1\n",
    );

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    $fresh = $row->fresh();
    $stored = $fresh->setup_output . $fresh->setup_error;
    expect($stored)->not->toContain('sekret-value')->not->toContain('abc123')
        ->and($stored)->toContain('[redacted]');

    $setupCall = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->values()[2]['arguments'];
    expect($setupCall['env'])->toBe([])
        ->and($setupCall['stdin'])->toContain('NPM_TOKEN=')
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->values()[0]['arguments']['stdin'])->not->toContain('sekret-value');
});

test('skips setup without yak files, attaches no dataset and announces each step', function () {
    $this->mock(DatasetClones::class)->shouldNotReceive('attach');
    Event::fake([ThreadRepositoryChanged::class]);
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');

    queueExtras(cloneOutput([[0, '']]), inspectOutput([[false, 'aaa', '', "README.md\n"]]));

    expect(app(ExtraRepositorySetup::class)->setUp($thread, $row)->status)->toBe(RepositorySetupStatus::Ready)
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toHaveCount(2);
    Event::assertDispatchedTimes(ThreadRepositoryChanged::class, 3);
});

test('runs nothing from a public extra repository and reads no text of it', function () {
    Repository::query()->where('slug', 'acme/one')->update(['github_visibility' => 'public']);
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one', 'context');

    queueExtras(cloneOutput([[0, '']]), inspectOutput([[true, 'aaa', "refresh:\n  composer.lock: composer install\n", "composer.lock\n"]]));

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    $execs = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->values();
    expect($execs)->toHaveCount(2)
        ->and($execs[1]['arguments']['stdin'])->not->toContain('.yak/config.yml')
        ->and($row->fresh()->last_refresh_commit)->toBe('aaa');
});

test('sets up no extra repository in a thread with public repo limits', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'github_visibility' => 'public']);
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');

    $result = app(ExtraRepositorySetup::class)->setUp($thread, $row);

    expect($result->error)->toBe(RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS)
        ->and($row->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed)
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toHaveCount(0);
});

test('runs matching refresh commands and records the head commit', function () {
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');

    queueExtras(
        cloneOutput([[0, '']]),
        inspectOutput([[false, 'abc', "refresh:\n  composer.lock: composer install\n  package-lock.json: npm ci\n", "composer.lock\nREADME.md\n"]]),
        "@@YAK_BEGIN 0\n$ composer install\n@@YAK_EXIT 0 0 1\n",
    );

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    $script = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->values()[2]['arguments']['stdin'];
    expect($script)->toContain('composer install')->not->toContain('npm ci')
        ->and($row->fresh()->last_refresh_commit)->toBe('abc');
});

test('cuts a long setup log to what the column holds and keeps its end', function () {
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');
    // ASCII first, then three-byte characters, so a cut from either side has a boundary to get wrong.
    $log = str_repeat('x', 66000) . str_repeat('✓', 22000) . 'last line of the log';

    queueExtras(
        cloneOutput([[0, '']]),
        inspectOutput([[true, 'aaa', '', '']]),
        "@@YAK_BEGIN 0\n{$log}\n@@YAK_EXIT 0 0 1\n",
    );

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    $fresh = $row->fresh();
    expect(strlen($log))->toBeGreaterThan(65536)
        ->and($fresh->setup_status)->toBe(RepositorySetupStatus::Ready)
        ->and(strlen($fresh->setup_output))->toBeLessThanOrEqual(65535)
        ->and(mb_check_encoding($fresh->setup_output, 'UTF-8'))->toBeTrue()
        ->and($fresh->setup_output)->toEndWith('last line of the log');
});

test('cuts a very long first line of a failure to what the error column holds', function () {
    $thread = extrasThread();
    $row = extraRow($thread, 'acme/one');

    queueExtras(cloneOutput([[128, str_repeat('é', 40000)]]), inspectOutput([]));

    app(ExtraRepositorySetup::class)->setUp($thread, $row);

    expect($row->fresh()->setup_status)->toBe(RepositorySetupStatus::Failed)
        ->and(strlen($row->fresh()->setup_error))->toBeLessThanOrEqual(65535);
});
