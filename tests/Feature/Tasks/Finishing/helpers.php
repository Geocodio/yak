<?php

use App\Enums\RepositoryRole;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

/**
 * A sandbox that runs real git in a clone of a local bare repository, with the GitHub login faked. The repository is
 * built once in each process and copied, which spares the git processes of building it again.
 */
function tasksG7Git(?LocalGitSandboxManager $manager = null): LocalGitSandboxManager
{
    static $template = null;

    if ($template === null) {
        $template = sys_get_temp_dir() . '/yak-g7-template-' . uniqid();
        mkdir($template, 0777, true);
        LocalGitSandboxManager::withRepository($template);
        // Git starts a maintenance process after a commit or a fetch, which no test needs.
        foreach (['workspace/.git/config', 'origin.git/config'] as $settings) {
            file_put_contents("{$template}/{$settings}", "[maintenance]\n\tauto = false\n[gc]\n\tauto = 0\n", FILE_APPEND);
        }
        register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg((string) $template)));
    }

    $directory = sys_get_temp_dir() . '/yak-g7-' . uniqid();
    File::copyDirectory($template, $directory);
    $config = "{$directory}/workspace/.git/config";
    file_put_contents($config, str_replace($template, $directory, (string) file_get_contents($config)));

    $manager ??= new LocalGitSandboxManager;
    $manager->bare = "{$directory}/origin.git";
    $manager->workspace = "{$directory}/workspace";
    app()->instance(SandboxManager::class, $manager);

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh', 'expire', 'refresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    // A finished turn collects artifacts into a folder named by the task id, which processes running at once share.
    Storage::fake('artifacts');

    return $manager;
}

function tasksG7RemoveGit(LocalGitSandboxManager $git): void
{
    File::deleteDirectory(dirname($git->bare));
}

function tasksG7Commit(LocalGitSandboxManager $git, string $file, ?string $path = null): void
{
    $path ??= $git->workspace;
    file_put_contents("{$path}/{$file}", "{$file}\n");
    $git->git(['add', '-A'], $path);
    $git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', "Add {$file}"], $path);
}

/** @return list<string> the branches that the repository on GitHub has */
function tasksG7Branches(LocalGitSandboxManager $git): array
{
    return array_values(array_filter(array_map(trim(...), explode("\n", $git->git(['branch', '--format=%(refname:short)'])))));
}

/** @param array<string, mixed> $attributes */
function tasksG7PullRequest(Thread $thread, int $number, array $attributes = []): ThreadRepository
{
    return ThreadRepository::factory()->withPullRequest($number)->create(['thread_id' => $thread->id, 'repo' => "acme/repo-{$number}", 'role' => RepositoryRole::Primary, ...$attributes]);
}
