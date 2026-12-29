<?php

namespace App\Services\Ask;

use App\Channels\GitHub\AppService;
use App\Enums\AskSandboxState;
use App\Jobs\Ask\PrepareAskSandboxJob;
use App\Mcp\ThreadReadAccess;
use App\Models\AskMessage;
use App\Models\AskSandbox;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Support\SecretRedactor;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The sandboxes that conversations read code in: one per person and repository, with their own few places next to those
 * of the threads. A sandbox gets the newest code and then loses its network for good. So nothing that Claude runs there,
 * for example because a text it read told it to, can send code out. New code means a new sandbox, which takes seconds.
 */
class AskSandboxes
{
    public const string PREFIX = 'yak-ask-box-';

    public const int LONGEST_COMMAND_SECONDS = 180;

    private const int SLEEP_AFTER_MINUTES = 2;

    private const int DELETE_AFTER_MINUTES = 30;

    /** After this the code is fetched again, with a new sandbox. */
    private const int CODE_IS_NEW_MINUTES = 60;

    private const int PREPARE_SECONDS = 300;

    private const int OUTPUT_CHARACTERS = 30_000;

    public function __construct(
        private readonly IncusSandboxManager $taskSandboxes,
        private readonly IncusThreadSandboxManager $incus,
        private readonly SandboxCapacity $capacity,
        private readonly RepositoryPeople $people,
        private readonly AppService $github,
    ) {}

    /**
     * @return Collection<int, Repository>
     */
    public function repositoriesFor(User $person): Collection
    {
        return Repository::query()->withoutVisibilityScope()->selectable()->where('is_active', true)
            ->tap(fn ($query) => $this->people->scopeRepositories($query, $person))
            ->orderBy('slug')->get();
    }

    /**
     * Runs a command in the person's sandbox of the repository. Null when no place is free now: the caller asks again.
     *
     * @return array{output: string, isError: bool}|null
     */
    public function run(User $person, Repository $repository, string $command, int $timeoutSeconds, int $pullRequest = 0, ?string $headSha = null): ?array
    {
        return $this->inside($person, $repository, $timeoutSeconds, function (AskSandbox $sandbox) use ($command, $timeoutSeconds): array {
            try {
                $result = $this->execute($sandbox->container, $command, $timeoutSeconds);
            } catch (ProcessTimedOutException) {
                // Not thrown on: its message repeats the command, which can hold the person's words.
                $sandbox->update(['last_used_at' => now()]);

                return ['output' => "[The sandbox did not answer after {$timeoutSeconds} seconds.]", 'isError' => true];
            }
            $sandbox->update(['last_used_at' => now()]);
            $output = trim($result->output() . ($result->errorOutput() === '' ? '' : "\n" . $result->errorOutput()));
            $status = match (true) {
                $result->exitCode() === 124 => "[The command was stopped after {$timeoutSeconds} seconds.]",
                $result->failed() => "[Exit code {$result->exitCode()}]",
                $output === '' => '[No output]',
                default => '',
            };

            return ['output' => trim($this->cut(SecretRedactor::redact(mb_scrub($output))) . "\n" . $status), 'isError' => $result->failed()];
        }, $pullRequest, $headSha);
    }

    /**
     * Reads a file in the person's sandbox of the repository, as the user that commands run as. Null when no place is
     * free now, and an empty text when there is no such file.
     */
    public function read(User $person, Repository $repository, string $path, int $maxBytes): ?string
    {
        return $this->inside($person, $repository, 30, function (AskSandbox $sandbox) use ($path, $maxBytes): string {
            $result = Process::timeout(60)->run([
                'incus', 'exec', $sandbox->container, '--cwd', IncusSandboxManager::workspacePath(), '--',
                'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--',
                'timeout', '--kill-after=5', '30', 'head', '-c', (string) $maxBytes, '--', $path,
            ]);
            $sandbox->update(['last_used_at' => now()]);

            return $result->successful() ? $result->output() : '';
        });
    }

    /**
     * Works in the person's sandbox while it is awake. Null when no place is free now.
     *
     * @template Result
     *
     * @param  Closure(AskSandbox): Result  $work
     * @return Result|null
     */
    private function inside(User $person, Repository $repository, int $seconds, Closure $work, int $pullRequest = 0, ?string $headSha = null): mixed
    {
        $sandbox = $this->sandboxFor($person, $repository, $pullRequest, $headSha);

        if ($sandbox === null) {
            return null;
        }

        // One command at a time, and nothing puts the sandbox to sleep or deletes it meanwhile.
        return $this->lockOf($sandbox, $seconds + 60)->block(self::LONGEST_COMMAND_SECONDS, function () use ($sandbox, $work): mixed {
            $sandbox = $sandbox->fresh();

            if ($sandbox === null) {
                return null;
            }

            $this->wake($sandbox);

            return $work($sandbox);
        });
    }

    /**
     * Only the start and the end of the output reach this worker, so no command can fill its memory. The filter runs on
     * this side, where the command cannot write around it, and `timeout` too, so no client stays behind. Both parts
     * are longer than what {@see cut()} leaves, so it always removes the place where they meet.
     */
    private function execute(string $container, string $command, int $timeoutSeconds): ProcessResult
    {
        $bytes = self::OUTPUT_CHARACTERS * 2;

        return Process::timeout($timeoutSeconds + 30)->run([
            'bash', '-c', 'set -o pipefail; timeout --kill-after=5 "$@" 2>&1 | { head -c ' . $bytes . '; tail -c ' . $bytes . '; }', 'bash', (string) ($timeoutSeconds + 15),
            'incus', 'exec', $container, '--cwd', IncusSandboxManager::workspacePath(), '--env', 'HOME=/home/yak', '--',
            'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--',
            'timeout', '--kill-after=5', (string) $timeoutSeconds, 'bash', '-c', $command,
        ]);
    }

    /** Starts the sandbox early when the page or the question names a repository, but only when a place is free anyway. */
    public function prepareFor(User $person, AskMessage $message, ?string $headSha = null): void
    {
        $repository = $message->isAboutReview() ? $this->repositoriesFor($person)->firstWhere('id', $message->review_repository_id) : $this->repositoryOf($person, $message);

        if ($repository !== null
            && AskSandbox::query()->count() < (int) config('yak.ask.places')
            && AskSandbox::query()->where('user_id', $person->id)->where('repository_id', $repository->id)->where('pull_request_number', (int) $message->review_number)->doesntExist()) {
            PrepareAskSandboxJob::dispatch($person->id, $repository->id, (int) $message->review_number, $headSha);
        }
    }

    private function repositoryOf(User $person, AskMessage $message): ?Repository
    {
        $repositories = $this->repositoriesFor($person);

        foreach ($repositories as $repository) {
            if (preg_match('~(?<![\w/.-])(?:' . preg_quote($repository->slug, '~') . '|' . preg_quote(Str::afterLast($repository->slug, '/'), '~') . ')(?![\w-])~i', $message->question) === 1) {
                return $repository;
            }
        }

        $thread = preg_match('~^/threads/([\w-]+)~', (string) $message->page_path, $matches) === 1
            ? Thread::query()->withoutGlobalScopes()->where('public_id', $matches[1])->first() : null;

        return $thread !== null && ThreadReadAccess::mayRead($person, null, $thread) ? $repositories->firstWhere('slug', $thread->repo) : null;
    }

    /** The person's sandbox with new enough code, made when there is none. Null while no place is free or another worker makes it. */
    public function sandboxFor(User $person, Repository $repository, int $pullRequest = 0, ?string $headSha = null): ?AskSandbox
    {
        $sandbox = Cache::lock('ask:places', 60)->block(30, function () use ($person, $repository, $pullRequest, $headSha): ?AskSandbox {
            $known = AskSandbox::query()->where('user_id', $person->id)->where('repository_id', $repository->id)->where('pull_request_number', $pullRequest)->first();

            if ($known !== null) {
                $isNew = $known->state === AskSandboxState::Starting || ($known->created_at->isAfter(now()->subMinutes(self::CODE_IS_NEW_MINUTES))
                    && ($headSha === null || $known->head_sha === $headSha));

                if ($isNew || ! $this->delete($known)) {
                    return $known;
                }
            }

            if (! $this->makeRoom()) {
                return null;
            }

            return AskSandbox::query()->create([
                'user_id' => $person->id,
                'repository_id' => $repository->id,
                'pull_request_number' => $pullRequest,
                'container' => self::PREFIX . Str::lower(Str::random(12)),
                'state' => AskSandboxState::Starting,
                'last_used_at' => now(),
            ]);
        });

        if ($sandbox === null || ($sandbox->state === AskSandboxState::Starting && ! $sandbox->wasRecentlyCreated)) {
            return null;
        }

        if ($sandbox->wasRecentlyCreated) {
            $this->make($sandbox, $repository, $headSha);
        }

        return $sandbox;
    }

    private function makeRoom(): bool
    {
        while (AskSandbox::query()->count() >= (int) config('yak.ask.places')) {
            if (! $this->evictOne()) {
                return false;
            }
        }

        return ! $this->capacity->ramBelowFloor();
    }

    private function make(AskSandbox $sandbox, Repository $repository, ?string $headSha): void
    {
        try {
            // A template can hold shared credentials from its setup, so every copy is treated like one of a public repo.
            $this->incus->warm($this->taskSandboxes->resolveSource($repository), $sandbox->container, isLimited: true);
            $this->mustRun(['incus', 'config', 'set', $sandbox->container, 'limits.memory=' . config('yak.ask.sandbox_memory')]);
            $headSha = $this->fetchCode($sandbox->container, $repository, $sandbox->pull_request_number, $headSha);
            $this->cutNetwork($sandbox->container);
            $sandbox->update(['state' => AskSandboxState::Awake, 'head_sha' => $headSha, 'last_used_at' => now()]);
        } catch (Throwable $exception) {
            // The row goes first, so the place is free also when the container stays; the sweep finds it then.
            $sandbox->delete();
            rescue(fn () => $this->incus->deleteContainer($sandbox->container));

            throw $exception;
        }
    }

    /**
     * Brings the newest default branch into the workspace, or a commit of a pull request (its head when `$headSha` is
     * null) with the base commit at `refs/yak/base`. A base branch would hold the head after a merge.
     * The token only reads this repository and is revoked right after. Returns the commit of a pull request.
     */
    private function fetchCode(string $container, Repository $repository, int $pullRequest, ?string $headSha): ?string
    {
        $githubName = Repository::githubNameFor($repository->slug);
        $installationId = Repository::installationIdFor($repository->slug);
        $token = $installationId === 0 || $repository->isPublicOnGitHub() ? '' : $this->github->getScopedInstallationToken($installationId, [Str::afterLast($githubName, '/')], ['contents' => 'read', 'metadata' => 'read']);

        // The copy starts without waiting for its address. Hooks of the checkout never run while the token is there.
        $script = <<<'SH'
            IFS= read -r YAK_FETCH_TOKEN; export YAK_FETCH_TOKEN GIT_TERMINAL_PROMPT=0 GIT_LFS_SKIP_SMUDGE=1
            for _ in $(seq 100); do ip route | grep -q '^default' && break; sleep 0.1; done
            run_git() { git -c core.hooksPath=/dev/null -c credential.helper= -c credential.https://github.com.helper= -c 'credential.helper=!f() { [ -n "$YAK_FETCH_TOKEN" ] && echo username=x-access-token && echo "password=$YAK_FETCH_TOKEN"; }; f' "$@"; }
            for _ in 1 2 3; do
                if [ -d .git ]; then run_git fetch --quiet "$2" "$1"; else run_git clone --quiet --branch "$1" "$2" .; fi && fetched=1 && break
                sleep 1
            done
            [ -n "${fetched:-}" ] || exit 1
            if [ -n "${3:-}" ]; then run_git fetch --quiet "$2" "+$4:refs/yak/base" && run_git fetch --quiet "$2" "$3" || exit 1; fi
            if git rev-parse --quiet --verify FETCH_HEAD >/dev/null; then unset YAK_FETCH_TOKEN; run_git checkout --quiet --force --detach FETCH_HEAD || exit 1; fi
            if [ -n "${3:-}" ]; then git rev-parse HEAD; fi
            SH;

        $pull = [];

        if ($pullRequest > 0) {
            $base = (string) data_get($this->github->getPullRequestOrFail($installationId, $githubName, $pullRequest), 'base.sha');
            $pull = [$headSha ?? "refs/pull/{$pullRequest}/head", $base];
        }

        try {
            $result = Process::timeout(self::PREPARE_SECONDS)->input($token . "\n")->run([
                'incus', 'exec', $container, '--cwd', IncusSandboxManager::workspacePath(), '--env', 'HOME=/home/yak', '--',
                'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--',
                'bash', '-c', $script, 'bash', $repository->default_branch, "https://github.com/{$githubName}.git", ...$pull,
            ]);

            if ($result->failed()) {
                throw new RuntimeException('Yak could not get the code: ' . SecretRedactor::redactSecret(mb_substr($result->errorOutput(), 0, 500), $token));
            }

            return $pull === [] ? null : trim($result->output());
        } finally {
            if ($token !== '') {
                rescue(fn () => $this->github->revokeInstallationToken($token), report: false);
            }
        }
    }

    /** Takes the network away and proves it: a sandbox that still has one is never used. */
    private function cutNetwork(string $container): void
    {
        // The network comes from a profile, so a device of the type "none" hides it. One set on the container itself is removed.
        if (Process::timeout(30)->run(['incus', 'config', 'device', 'add', $container, 'eth0', 'none'])->failed()) {
            $this->mustRun(['incus', 'config', 'device', 'remove', $container, 'eth0']);
        }

        $devices = $this->mustRun(['incus', 'exec', $container, '--', 'sh', '-c', 'ip route show default; ls /sys/class/net']);

        if (preg_match('/^(default|eth\d)/m', $devices) === 1) {
            throw new RuntimeException("The sandbox {$container} still has a network");
        }
    }

    private function wake(AskSandbox $sandbox): void
    {
        if ($sandbox->state === AskSandboxState::Asleep) {
            $this->mustRun(['incus', 'resume', $sandbox->container]);
            $sandbox->update(['state' => AskSandboxState::Awake]);
        }
    }

    /** Freezes and deletes quiet sandboxes, and deletes containers that no row knows, as after a crash. */
    public function sweep(): void
    {
        // One that fails must not keep the others awake.
        foreach (AskSandbox::query()->get() as $sandbox) {
            rescue(fn () => $this->settle($sandbox));
        }

        // The list comes first: a container made after it is not in it, and one in it had its row before it was made.
        $containers = array_filter(explode("\n", trim($this->mustRun(['incus', 'list', self::PREFIX, '--format', 'csv', '-c', 'n']))), fn (string $name): bool => str_starts_with($name, self::PREFIX));

        foreach (array_diff($containers, AskSandbox::query()->pluck('container')->all()) as $orphan) {
            rescue(fn () => $this->incus->deleteContainer($orphan));
        }
    }

    private function settle(AskSandbox $sandbox): void
    {
        if ($sandbox->state === AskSandboxState::Starting) {
            if ($sandbox->created_at->isBefore(now()->subSeconds(self::PREPARE_SECONDS * 2))) {
                $this->delete($sandbox);
            }
        } elseif ($sandbox->last_used_at->isBefore(now()->subMinutes(self::DELETE_AFTER_MINUTES))) {
            $this->delete($sandbox);
        } elseif ($sandbox->state === AskSandboxState::Awake && $sandbox->last_used_at->isBefore(now()->subMinutes(self::SLEEP_AFTER_MINUTES))) {
            $this->lockOf($sandbox, 60)->get(function () use ($sandbox): void {
                if ($sandbox->fresh()?->last_used_at->equalTo($sandbox->last_used_at) === true) {
                    $this->mustRun(['incus', 'pause', $sandbox->container]);
                    $sandbox->update(['state' => AskSandboxState::Asleep]);
                }
            });
        }
    }

    /** Deletes the sandbox that slept longest, for a thread or another person who needs the room. False when none sleeps. */
    public function evictOne(): bool
    {
        foreach (AskSandbox::query()->where('state', AskSandboxState::Asleep)->orderBy('last_used_at')->get() as $sandbox) {
            if ($this->delete($sandbox)) {
                return true;
            }
        }

        return false;
    }

    /** False when a command runs in it. */
    private function delete(AskSandbox $sandbox): bool
    {
        return $this->lockOf($sandbox, 120)->get(function () use ($sandbox): bool {
            $sandbox->delete();
            rescue(fn () => $this->incus->deleteContainer($sandbox->container));

            return true;
        }) === true;
    }

    private function lockOf(AskSandbox $sandbox, int $seconds): Lock
    {
        return Cache::lock("ask:sandbox:{$sandbox->id}", $seconds);
    }

    /**
     * @param  list<string>  $command
     */
    private function mustRun(array $command): string
    {
        return Process::timeout(30)->run($command)->throw()->output();
    }

    private function cut(string $output): string
    {
        $half = intdiv(self::OUTPUT_CHARACTERS, 2);

        return mb_strlen($output) <= self::OUTPUT_CHARACTERS
            ? $output
            : mb_substr($output, 0, $half) . "\n[Cut here, because the output is long]\n" . mb_substr($output, -$half);
    }
}
