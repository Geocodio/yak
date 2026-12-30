<?php

use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\ExtrasGit;
use Tests\Support\ScriptRunningSandboxManager;

beforeEach(function () {
    $this->extrasDirectory = sys_get_temp_dir() . '/yak-extras-' . uniqid();
    mkdir($this->extrasDirectory, 0777, true);
});

afterEach(function () {
    File::deleteDirectory($this->extrasDirectory);
});

test('checks out each extra on its branch and keeps a pushed branch when it is cloned again', function () {
    $directory = $this->extrasDirectory;
    $manager = ScriptRunningSandboxManager::withRepository($directory);
    $manager->remotes = [
        'https://github.com/acme/lib.git' => ExtrasGit::seedBare($directory, 'lib'),
        'https://github.com/acme/docs.git' => ExtrasGit::seedBare($directory, 'docs'),
        'https://github.com/acme/own.git' => ExtrasGit::seedBare($directory, 'own'),
    ];
    app()->instance(SandboxManager::class, $manager);

    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', 'branch' => 'yak/thread-branch']);
    $row = fn (string $state, string $name, array $attributes = []): ThreadRepository => ThreadRepository::factory()->{$state}()->create(['thread_id' => $thread->id, 'repo' => "acme/{$name}", 'sandbox_path' => "{$directory}/home/yak/extras/{$name}", 'setup_status' => RepositorySetupStatus::Pending, ...$attributes]);
    $lib = $row('changes', 'lib');
    $docs = $row('context', 'docs');
    $own = $row('changes', 'own', ['branch' => 'yak/own']);
    $branchOf = fn (ThreadRepository $repository): string => trim(Process::path($repository->sandbox_path)->run(['git', 'branch', '--show-current'])->output());

    $results = app(ExtraRepositorySetup::class)->setUpAll($thread, collect([$lib, $docs, $own]));

    expect(array_column($results, 'status'))->toBe(array_fill(0, 3, RepositorySetupStatus::Ready))
        ->and([$branchOf($lib), $branchOf($docs), $branchOf($own)])->toBe(['yak/thread-branch', 'main', 'yak/own'])
        ->and([$lib->fresh()->branch, $docs->fresh()->branch, $own->fresh()->branch])->toBe(['yak/thread-branch', null, 'yak/own']);

    $path = $lib->sandbox_path;
    file_put_contents("{$path}/work.txt", "pushed\n");
    Process::path($path)->run(['git', 'add', '-A'])->throw();
    Process::path($path)->run(['git', '-c', 'user.name=T', '-c', 'user.email=t@example.com', 'commit', '-m', 'work'])->throw();
    Process::path($path)->run(['git', 'push', "{$directory}/lib.git", 'HEAD:refs/heads/yak/thread-branch'])->throw();
    File::deleteDirectory($path);

    app(ExtraRepositorySetup::class)->setUp($thread, $lib->fresh());

    expect($branchOf($lib))->toBe('yak/thread-branch')
        ->and(file_exists("{$path}/work.txt"))->toBeTrue();
});
