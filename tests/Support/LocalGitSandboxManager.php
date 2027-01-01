<?php

namespace Tests\Support;

use App\Exceptions\SandboxCommandFailed;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Fake sandbox whose exec runs real commands in a clone of a local bare
 * repository, so git behaviour is exercised for real.
 */
class LocalGitSandboxManager extends FakeSandboxManager
{
    public string $bare;

    public string $workspace;

    public string $branch = 'yak/thread-branch';

    /** @var array<string, int> how often each git subcommand still fails to reach the network */
    private array $networkFailures = [];

    /** @var list<string> */
    private array $failingWords = [];

    private bool $destroyShouldFail = false;

    public static function withRepository(string $tempDir): static
    {
        $manager = new static; // @phpstan-ignore new.static
        $manager->bare = "{$tempDir}/origin.git";
        $manager->workspace = "{$tempDir}/workspace";
        $seed = "{$tempDir}/seed";

        mkdir($seed, 0777, true);
        $manager->run($tempDir, ['git', 'init', '--bare', '-b', 'main', $manager->bare]);
        $manager->run($seed, ['git', 'init', '-b', 'main']);
        file_put_contents("{$seed}/README.md", "seed\n");
        file_put_contents("{$seed}/.gitignore", "ignored.log\n");
        $manager->run($seed, ['git', 'add', '-A']);
        $manager->run($seed, [...self::IDENTITY, 'commit', '-m', 'Initial commit']);
        $manager->run($seed, ['git', 'remote', 'add', 'origin', $manager->bare]);
        $manager->run($seed, ['git', 'push', 'origin', 'main']);
        $manager->run($tempDir, ['git', 'clone', $manager->bare, $manager->workspace]);
        $manager->run($manager->workspace, ['git', 'checkout', '-b', $manager->branch]);

        return $manager;
    }

    private const IDENTITY = ['git', '-c', 'user.name=Seed', '-c', 'user.email=seed@example.com'];

    /** Rejects every push to the bare repository. */
    public function rejectPushes(): void
    {
        $hook = "{$this->bare}/hooks/pre-receive";
        file_put_contents($hook, "#!/bin/sh\necho rejected >&2\nexit 1\n");
        chmod($hook, 0755);
    }

    /** Makes the next delete fail and leaves the sandbox as it is. */
    public function failNextDestroy(): void
    {
        $this->destroyShouldFail = true;
    }

    public function destroy(Thread $thread): void
    {
        if ($this->destroyShouldFail) {
            $this->destroyShouldFail = false;

            throw new SandboxCommandFailed('Sandbox destroy failed.', 1);
        }

        parent::destroy($thread);
    }

    /** Checks out a new branch at origin/main in the workspace; nothing is pushed. */
    public function useBranchFromDefault(string $branch): void
    {
        $this->run($this->workspace, ['git', 'checkout', '-B', $branch, 'origin/main']);
    }

    /** Makes the next runs of a git subcommand fail as they do while the sandbox cannot look up GitHub. */
    public function failNetwork(string $subcommand, int $times = PHP_INT_MAX): void
    {
        $this->networkFailures[$subcommand] = $times;
    }

    /** Makes every command that has these words in a row fail, as git does in a checkout it cannot read. */
    public function failCommand(string $words): void
    {
        $this->failingWords[] = $words;
    }

    /** Pushes a commit to the thread branch from a second clone. */
    public function pushFromElsewhere(string $file, string $contents): void
    {
        $other = dirname($this->bare) . '/other-' . uniqid();
        $this->run(dirname($this->bare), ['git', 'clone', $this->bare, $other]);
        $this->run($other, ['git', 'checkout', '-B', $this->branch, 'origin/main']);
        file_put_contents("{$other}/{$file}", $contents);
        $this->run($other, ['git', 'add', '-A']);
        $this->run($other, [...self::IDENTITY, 'commit', '-m', 'Remote change']);
        $this->run($other, ['git', 'push', 'origin', "HEAD:refs/heads/{$this->branch}"]);
    }

    /**
     * @param  list<string>  $arguments
     */
    public function git(array $arguments, ?string $path = null): string
    {
        return trim($this->run($path ?? $this->bare, ['git', ...$arguments])->output());
    }

    public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        parent::exec($thread, $command, $stdin, $env, $timeout);

        // Commands fed through stdin write outside the workspace (the environment note); they are recorded, not run.
        if ($stdin !== null) {
            return Process::result();
        }

        if (Str::contains(implode(' ', $command), $this->failingWords)) {
            return Process::result(errorOutput: 'fatal: index file corrupt', exitCode: 128);
        }

        $subcommand = $command[3] ?? '';

        if (($this->networkFailures[$subcommand] ?? 0) > 0) {
            $this->networkFailures[$subcommand]--;

            return $this->run($this->workspace, ['sh', '-c', "echo 'fatal: unable to access: Could not resolve host: github.com' >&2; exit 128"]);
        }

        // The real sandbox user has passwordless sudo; the test machine does not.
        if (($command[2] ?? null) === SandboxManager::LINK_LOCAL_PATH_SCRIPT) {
            $command[2] = str_replace('sudo ', '', $command[2]);
        }

        // After-turn work runs its git in the fixed path of a real sandbox.
        return $this->run($this->workspace, str_replace('cd /workspace ', "cd {$this->workspace} ", $command), $stdin, $env);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function run(string $path, array $command, ?string $stdin = null, array $env = []): ProcessResult
    {
        $process = Process::path($path)->env($env);

        if ($stdin !== null) {
            $process = $process->input($stdin);
        }

        return $process->run($command);
    }
}
