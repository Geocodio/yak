<?php

namespace Tests\Support;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Runs the file browser's shell scripts for real in a temporary folder: `workspace` is the sandbox workspace and `home`
 * stands in for /home/yak, so no script can touch the home folder of the machine that runs the tests.
 */
class DiskSandboxManager extends FakeSandboxManager
{
    public string $root;

    public string $workspace;

    public string $home;

    /** Makes the folders and one running thread whose primary repository is the workspace. */
    public static function boot(): Thread
    {
        // The scripts are written for the sandbox: GNU tools and /proc.
        if (PHP_OS_FAMILY !== 'Linux') {
            test()->markTestSkipped('The sandbox file scripts need Linux.');
        }

        $sandbox = new self;
        $sandbox->root = (string) realpath(sys_get_temp_dir()) . '/yak-disk-' . bin2hex(random_bytes(6));
        $sandbox->workspace = "{$sandbox->root}/workspace";
        $sandbox->home = "{$sandbox->root}/home";
        mkdir($sandbox->workspace, 0755, true);
        mkdir($sandbox->home, 0755);
        config(['yak.sandbox.workspace_path' => $sandbox->workspace]);
        app()->instance(SandboxManager::class, $sandbox);

        $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets']);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets', 'sandbox_path' => $sandbox->workspace]);

        return $thread;
    }

    public function delete(): void
    {
        File::deleteDirectory($this->root);
    }

    public function write(string $relative, string $contents): string
    {
        $path = "{$this->root}/{$relative}";
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $contents);

        return $path;
    }

    /** Commits everything in a workspace folder, which becomes a repository on the first call. */
    public function commit(string $folder = 'workspace'): string
    {
        $git = Process::path("{$this->root}/{$folder}");
        $git->run(['git', 'init', '-q'])->throw();
        $git->run(['git', 'add', '-A'])->throw();
        $git->run(['git', '-c', 'user.name=A', '-c', 'user.email=a@example.com', 'commit', '-qm', 'Work'])->throw();

        return trim($git->run(['git', 'rev-parse', 'HEAD'])->throw()->output());
    }

    public function exec(Thread $thread, array $command, #[\SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $recorded = parent::exec($thread, $command, $stdin, $env, $timeout);

        if (($command[0] ?? null) !== 'bash') {
            return $recorded;
        }

        $process = Process::path($this->root)->env(['HOME' => $this->home]);

        return ($stdin === null ? $process : $process->input($stdin))->run(['bash', '-c', str_replace('/home/yak', $this->home, $command[2])]);
    }
}
