<?php

namespace Tests\Support;

use App\Enums\ThreadSandboxState;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\SandboxAddress;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadRequestStatus;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\Process\Process as HostProcess;

/** Real git in one directory per sandbox, behind the real state machine. Only git and file checks run. */
class WholeJobSandboxes extends FakeSandboxManager
{
    /** @var list<string> */
    public array $skipped = [];

    public int $mostAwake = 0;

    public function __construct(public readonly string $root) {}

    public function remote(string $slug): string
    {
        return "{$this->root}/remotes/{$slug}.git";
    }

    public function seed(string $slug): void
    {
        $this->host(['git', 'init', '--quiet', '--bare', '--initial-branch=main', $this->remote($slug)]);
        $checkout = "{$this->root}/seed-" . str_replace('/', '-', $slug);
        $this->host(['git', 'clone', '--quiet', $this->remote($slug), $checkout]);
        $this->host(['git', 'checkout', '--quiet', '-B', 'main'], $checkout);
        File::put("{$checkout}/README.md", "{$slug}\n");
        $this->host(['git', 'add', '-A'], $checkout);
        $this->host(['git', 'commit', '--quiet', '-m', 'Start'], $checkout);
        $this->host(['git', 'push', '--quiet', 'origin', 'main'], $checkout);
    }

    public function directory(Thread $thread): string
    {
        return "{$this->root}/sandboxes/" . ($thread->sandbox_container ?? "yak-thread-{$thread->id}");
    }

    public function create(Thread $thread): void
    {
        parent::create($thread);
        $directory = $this->directory($thread);
        File::deleteDirectory($directory);
        File::ensureDirectoryExists("{$directory}/home");
        $thread->repo === Repository::WORKSPACE_SLUG
            ? $this->host(['git', 'init', '--quiet', '--initial-branch=main', "{$directory}/workspace"])
            : $this->host(['git', 'clone', '--quiet', $this->remote((string) $thread->repo), "{$directory}/workspace"]);
        $this->recordContainer($thread);
    }

    public function copyFrom(Thread $source, Thread $target): void
    {
        parent::copyFrom($source, $target);
        File::deleteDirectory($this->directory($target));
        $this->host(['cp', '-R', $this->directory($source), $this->directory($target)]);
        $this->recordContainer($target);
    }

    public function destroy(Thread $thread): void
    {
        parent::destroy($thread);
        File::deleteDirectory($this->directory($thread));
    }

    public function start(Thread $thread): void
    {
        parent::start($thread);
        $this->mostAwake = max($this->mostAwake, Thread::query()->withoutGlobalScopes()->whereIn('sandbox_state', [ThreadSandboxState::Starting->value, ThreadSandboxState::Running->value, ThreadSandboxState::Paused->value])->whereNotNull('sandbox_container')->distinct()->count('sandbox_container'));
    }

    public function exec(Thread $thread, array $command, #[\SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        parent::exec($thread, $command, $stdin, $env, $timeout);

        if ($command === SandboxAddress::COMMAND) {
            return Process::result("2: eth0    inet 10.100.0.2/24 scope global eth0\n");
        }

        $line = implode(' ', $command) . ' ' . $stdin;
        // The memory of the machine that runs the tests says nothing about this sandbox: one process it stopped would end the turn.
        if (str_contains($line, '/sys/fs/cgroup/memory.events')) {
            return Process::result("oom_kill 0\n---\nmax\n---\n0\n---\n");
        }

        $isShell = in_array($command[0], ['bash', 'sh'], true)
            && preg_match('#\bgit\b|^bash -lc (test -e|tar |dd if=|if \[ -f|mkdir -p|rm -f .?/tmp/yak-)|^sh -c (mkdir -p|cat) #', $line) === 1
            && preg_match('/\b(pkill|kill|killall|sudo|systemctl|docker|chown|shutdown|curl|wget|npm|npx|node|composer|python3?|crontab)\b/', $line) !== 1;

        if (! $isShell && ! in_array($command[0], ['git', 'test', 'cat'], true) && ! str_starts_with($line, 'mkdir -p /home/yak/')) {
            $this->skipped[] = mb_substr($line, 0, 220);

            return Process::result();
        }

        $directory = $this->directory($thread);
        $translate = fn (string $text): string => strtr($text, ['/workspace' => "{$directory}/workspace", '/home/yak' => "{$directory}/home", '/tmp/yak-' => "{$directory}/home/yak-"]);

        return $this->host(array_map($translate, $command), "{$directory}/workspace", $stdin === null ? null : $translate($stdin), mustSucceed: false, translateBack: $directory, env: array_map($translate, array_filter($env, fn (string $name): bool => str_starts_with($name, 'GIT_'), ARRAY_FILTER_USE_KEY)));
    }

    /** What Claude does in the sandbox: a file and a commit, without a push. */
    public function commit(Thread $thread, string $file, string $message, string $path = '/workspace'): void
    {
        $workspace = $this->directory($thread) . str_replace('/home/yak', '/home', $path);
        File::ensureDirectoryExists(dirname("{$workspace}/{$file}"));
        File::append("{$workspace}/{$file}", "{$message}\n");
        $this->host(['git', 'add', '-A'], $workspace);
        $this->host(['git', 'commit', '--quiet', '-m', $message], $workspace);
    }

    public function branchHead(string $slug, string $branch): ?string
    {
        $head = $this->host(['git', 'rev-parse', '--verify', '--quiet', "refs/heads/{$branch}"], $this->remote($slug), mustSucceed: false);

        return $head->successful() ? trim($head->output()) : null;
    }

    /** @return list<string> */
    public function changedFiles(string $slug, string $base, string $head): array
    {
        return array_values(array_filter(explode("\n", trim($this->host(['git', 'diff', '--name-only', "{$base}...{$head}"], $this->remote($slug), mustSucceed: false)->output()))));
    }

    public function commitCount(string $slug, string $range): int
    {
        return (int) trim($this->host(['git', 'rev-list', '--count', $range], $this->remote($slug), mustSucceed: false)->output());
    }

    public function merge(string $slug, string $branch): string
    {
        $head = (string) $this->branchHead($slug, $branch);
        $this->host(['git', 'update-ref', 'refs/heads/main', $head], $this->remote($slug));

        return $head;
    }

    public function removeBranch(string $slug, string $branch): void
    {
        $this->host(['git', 'update-ref', '-d', "refs/heads/{$branch}"], $this->remote($slug), mustSucceed: false);
    }

    private function recordContainer(Thread $thread): void
    {
        $thread->update(['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_host' => 'local']);
    }

    /** @param list<string> $command */
    private function host(array $command, ?string $directory = null, ?string $input = null, bool $mustSucceed = true, ?string $translateBack = null, array $env = []): ProcessResult
    {
        File::ensureDirectoryExists("{$this->root}/home");
        $process = new HostProcess($command, $directory, [
            'HOME' => "{$this->root}/home",
            'GIT_CONFIG_GLOBAL' => "{$this->root}/home/.gitconfig",
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => "url.{$this->root}/remotes/.insteadOf", 'GIT_CONFIG_VALUE_0' => 'https://github.com/',
            'GIT_AUTHOR_NAME' => 'Claude', 'GIT_AUTHOR_EMAIL' => 'claude@example.test',
            'GIT_COMMITTER_NAME' => 'Claude', 'GIT_COMMITTER_EMAIL' => 'claude@example.test',
            ...$env,
        ], $input, 60);
        $process->run();

        if ($mustSucceed && ! $process->isSuccessful()) {
            throw new RuntimeException(implode(' ', $command) . ': ' . $process->getErrorOutput());
        }

        $back = fn (string $text): string => $translateBack === null ? $text : str_replace(["{$translateBack}/workspace", "{$translateBack}/home"], ['/workspace', '/home/yak'], $text);

        return Process::result($back($process->getOutput()), $back($process->getErrorOutput()), (int) $process->getExitCode());
    }
}

/** GitHub as far as Yak sees it: branches live in the bare repositories, pull requests and checks live here. */
class WholeJobGitHub
{
    public const int APP_ID = 4242;

    /** @var array<int, array{repo: string, number: int, head: string, title: string, body: string, state: string, merged: bool}> */
    public array $pulls = [];

    /** @var array<string, string> sha => conclusion */
    public array $checks = [];

    /** @var list<string> */
    public array $comments = [];

    /** @var array<string, int> */
    public array $unanswered = [];

    /** @var list<string> */
    public array $deletedBranches = [];

    /** @var list<string> commits that no workflow runs for */
    public array $withoutChecks = [];

    public function __construct(private readonly WholeJobSandboxes $sandboxes) {}

    /** @return array<string, mixed> */
    public function pull(string $repo, int $number): array
    {
        foreach ($this->pulls as $pull) {
            if ($pull['repo'] === $repo && $pull['number'] === $number) {
                return $this->present($pull);
            }
        }

        return [];
    }

    /** @param array{repo: string, number: int, head: string, title: string, body: string, state: string, merged: bool} $pull
     * @return array<string, mixed> */
    private function present(array $pull): array
    {
        // An ended pull request keeps its last commit, whatever happens to the branch.
        $sha = $pull['sha'] ?? $this->sandboxes->branchHead($pull['repo'], $pull['head']) ?? str_repeat('0', 40);

        return [
            'id' => $pull['number'], 'number' => $pull['number'], 'title' => $pull['title'], 'body' => $pull['body'],
            'state' => $pull['state'], 'merged' => $pull['merged'], 'merged_at' => $pull['merged'] ? now()->toIso8601String() : null, 'draft' => false,
            'html_url' => "https://github.com/{$pull['repo']}/pull/{$pull['number']}", 'node_id' => "PR_{$pull['number']}",
            'head' => ['ref' => $pull['head'], 'sha' => $sha, 'repo' => ['full_name' => $pull['repo']]],
            'base' => ['ref' => 'main', 'sha' => $this->sandboxes->branchHead($pull['repo'], 'main'), 'repo' => ['full_name' => $pull['repo']]],
            'user' => ['login' => 'yak[bot]', 'id' => 99, 'type' => 'Bot'], 'labels' => [], 'mergeable' => true, 'mergeable_state' => 'clean',
            'additions' => 1, 'deletions' => 0, 'changed_files' => 1, 'commits' => 1, 'requested_reviewers' => [], 'assignees' => [],
        ];
    }

    public function answer(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $method = $request->method();

        if (! str_contains($request->url(), 'api.github.com')) {
            $this->unanswered["{$method} {$request->url()}"] = ($this->unanswered["{$method} {$request->url()}"] ?? 0) + 1;

            return Http::response([], 200);
        }

        if (str_contains($path, '/access_tokens')) {
            $asked = $request->data();

            return Http::response([
                'token' => 'ghs_story', 'expires_at' => now()->addHour()->toIso8601String(), 'permissions' => $asked['permissions'] ?? [],
                'repository_selection' => isset($asked['repositories']) ? 'selected' : 'all', 'repositories' => array_map(fn (string $name): array => ['name' => $name], $asked['repositories'] ?? []),
            ], 201);
        }

        if ($path === '/app/installations/11') {
            return Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'pull_requests' => 'write', 'metadata' => 'read']]);
        }

        if ($path === '/app') {
            return Http::response(['slug' => 'yak', 'id' => self::APP_ID]);
        }

        // The list of open pull requests reads each one again after its webhooks. The story does not look at that list.
        if ($path === '/graphql' && str_contains((string) ($request->data()['query'] ?? ''), 'reviewRequests(')) {
            return Http::response(['data' => ['repository' => ['pullRequest' => null]]]);
        }

        if (preg_match('#^/repos/([^/]+/[^/]+)(/.*)?$#', $path, $matches) !== 1) {
            $this->unanswered["{$method} {$path}"] = ($this->unanswered["{$method} {$path}"] ?? 0) + 1;

            return Http::response([], $method === 'GET' ? 404 : 200);
        }

        [$repo, $rest] = [$matches[1], rawurldecode($matches[2] ?? '')];

        return match (true) {
            $rest === '/installation' => Http::response(['id' => 11]),
            $rest === '' => Http::response(['id' => crc32($repo), 'full_name' => $repo, 'default_branch' => 'main', 'private' => true]),
            $rest === '/pulls' && $method === 'POST' => $this->open($repo, $request->data()),
            $rest === '/pulls' => Http::response(array_values(array_map($this->present(...), array_filter($this->pulls, fn (array $pull): bool => $pull['repo'] === $repo
                && (($query['state'] ?? 'open') === 'all' || $pull['state'] === ($query['state'] ?? 'open'))
                && (! isset($query['head']) || str_ends_with((string) $query['head'], ':' . $pull['head'])))))),
            preg_match('#^/pulls/(\d+)$#', $rest, $number) === 1 => Http::response($this->pull($repo, (int) $number[1])),
            preg_match('#^/pulls/(\d+)/files$#', $rest, $number) === 1 => Http::response(array_map(fn (string $file): array => ['filename' => $file, 'status' => 'added', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+x'], $this->sandboxes->changedFiles($repo, 'main', (string) data_get($this->pull($repo, (int) $number[1]), 'head.ref')))),
            preg_match('#^/branches/(.+)$#', $rest, $branch) === 1 => $this->branch($repo, $branch[1]),
            preg_match('#^/compare/(.+)\.\.\.(.+)$#', $rest, $range) === 1 => Http::response([
                'status' => 'ahead', 'ahead_by' => $this->sandboxes->commitCount($repo, "{$range[1]}..{$range[2]}"), 'behind_by' => $this->sandboxes->commitCount($repo, "{$range[2]}..{$range[1]}"),
                'total_commits' => $this->sandboxes->commitCount($repo, "{$range[1]}..{$range[2]}"),
                'commits' => [], 'files' => array_map(fn (string $file): array => ['filename' => $file, 'status' => 'added', 'additions' => 1, 'deletions' => 0, 'changes' => 1, 'patch' => '+x'], $this->sandboxes->changedFiles($repo, $range[1], $range[2])),
            ]),
            preg_match('#^/commits/([0-9a-f]+)/check-runs$#', $rest, $sha) === 1 => Http::response($this->checkRuns($sha[1], $query)),
            $rest === '/actions/runs' => Http::response($this->workflowRuns((string) ($query['head_sha'] ?? ''))),
            str_contains($rest, '/comments') && $method === 'POST' => $this->comment($repo, $rest, (string) ($request->data()['body'] ?? '')),
            str_starts_with($rest, '/git/refs/heads/') && $method === 'DELETE' => $this->deleteBranch($repo, substr($rest, 16)),
            str_starts_with($rest, '/contents/') => Http::response(['message' => 'Not Found'], 404),
            default => $this->other($method, $rest),
        };
    }

    private function other(string $method, string $rest): mixed
    {
        $key = $method . ' ' . preg_replace('/\d+/', 'N', $rest);
        $this->unanswered[$key] = ($this->unanswered[$key] ?? 0) + 1;

        return Http::response($method === 'GET' && str_contains($rest, '/assignees/') ? ['message' => 'no'] : [], $method === 'GET' && str_contains($rest, '/assignees/') ? 404 : 200);
    }

    /** @param array<string, mixed> $data */
    private function open(string $repo, array $data): mixed
    {
        if ($this->sandboxes->branchHead($repo, (string) $data['head']) === null) {
            return Http::response(['message' => 'Validation Failed', 'errors' => [['message' => 'head invalid']]], 422);
        }

        $pull = ['repo' => $repo, 'number' => count($this->pulls) + 101, 'head' => (string) $data['head'], 'title' => (string) $data['title'], 'body' => (string) ($data['body'] ?? ''), 'state' => 'open', 'merged' => false];
        $this->pulls[] = $pull;

        return Http::response($this->present($pull), 201);
    }

    private function branch(string $repo, string $branch): mixed
    {
        $sha = $this->sandboxes->branchHead($repo, $branch);

        return $sha === null ? Http::response(['message' => 'Branch not found'], 404) : Http::response(['name' => $branch, 'commit' => ['sha' => $sha], 'protected' => false]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function checkRuns(string $sha, array $query): array
    {
        $conclusion = $this->checks[$sha] ?? null;
        $runs = $conclusion === null ? [] : [['id' => 7, 'name' => 'tests', 'status' => 'completed', 'conclusion' => $conclusion, 'html_url' => 'https://github.com/acme/api/runs/7', 'app' => ['id' => 15368, 'slug' => 'github-actions'], 'output' => ['title' => 'tests', 'summary' => $conclusion === 'failure' ? 'ReportTest failed' : 'ok', 'text' => ''], 'started_at' => now()->toIso8601String(), 'completed_at' => now()->toIso8601String()]];

        return ['total_count' => count($runs), 'check_runs' => $runs];
    }

    /**
     * One run for every pushed commit, unfinished until the test reports its checks. A finished run is the second
     * attempt: Yak runs a failed first attempt again by itself before anybody works on it.
     *
     * @return array<string, mixed>
     */
    private function workflowRuns(string $sha): array
    {
        if (in_array($sha, $this->withoutChecks, true)) {
            return ['total_count' => 0, 'workflow_runs' => []];
        }

        $conclusion = $this->checks[$sha] ?? null;

        return ['total_count' => 1, 'workflow_runs' => [['id' => crc32($sha), 'name' => 'tests', 'head_sha' => $sha, 'status' => $conclusion === null ? 'in_progress' : 'completed', 'conclusion' => $conclusion, 'run_attempt' => $conclusion === null ? 1 : 2, 'html_url' => 'https://github.com/acme/api/actions/runs/7']]];
    }

    private function comment(string $repo, string $rest, string $body): mixed
    {
        $this->comments[] = "{$repo}{$rest}: " . mb_substr($body, 0, 200);

        return Http::response(['id' => count($this->comments), 'body' => $body], 201);
    }

    private function deleteBranch(string $repo, string $branch): mixed
    {
        $this->deletedBranches[] = "{$repo}:{$branch}";
        $this->sandboxes->removeBranch($repo, $branch);

        return Http::response(null, 204);
    }

    public function merge(string $repo, int $number): void
    {
        foreach ($this->pulls as $index => $pull) {
            if ($pull['repo'] === $repo && $pull['number'] === $number) {
                $this->pulls[$index] = [...$pull, 'state' => 'closed', 'merged' => true, 'sha' => $this->sandboxes->branchHead($repo, $pull['head'])];
            }
        }
    }

    public function close(string $repo, int $number): void
    {
        foreach ($this->pulls as $index => $pull) {
            if ($pull['repo'] === $repo && $pull['number'] === $number) {
                $this->pulls[$index] = [...$pull, 'state' => 'closed', 'sha' => $this->sandboxes->branchHead($repo, $pull['head'])];
            }
        }
    }
}

/**
 * The whole of Yak in one process: the real database queue and worker, the real thread driver, real git per sandbox,
 * and Claude played by closures. A closure gets the thread, the text it was sent and this world, and returns its reply.
 */
class WholeJobWorld
{
    public WholeJobSandboxes $sandboxes;

    public WholeJobGitHub $github;

    private FakeBrokerStreams $streams;

    /** @var array<string, list<Closure>> thread name (or `main`) => behaviours, the next first */
    private array $behaviours = [];

    /** @var array<int, int> */
    private array $commandCursor = [];

    /** @var array<int, int> */
    private array $generation = [];

    private int $sequence = 0;

    private int $minutesPassed = 0;

    /** @var array<int, list<array{uuid: string, text: string}>> turns Claude has not begun */
    private array $waiting = [];

    /** @var array<int, Generator> replies that wait for a person's answer */
    private array $asking = [];

    /** @var array<string, int> */
    public array $jobs = [];

    /** @var list<string> */
    public array $jobErrors = [];

    /** @var list<array{thread: string, text: string}> */
    public array $turns = [];

    /** @var list<string> */
    public array $log = [];

    public function __construct()
    {
        $root = sys_get_temp_dir() . '/yak-whole-job-' . getmypid() . '-' . bin2hex(random_bytes(3));
        File::ensureDirectoryExists("{$root}/remotes");
        File::ensureDirectoryExists("{$root}/sandboxes");
        $this->sandboxes = new WholeJobSandboxes((string) realpath($root));
        $this->github = new WholeJobGitHub($this->sandboxes);
        $this->streams = new FakeBrokerStreams;

        app()->instance(SandboxManager::class, $this->sandboxes);
        app()->instance(BrokerStreams::class, $this->streams);
        app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
        $key = testRsaKey();

        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => 7200,
            'yak.channels.github.app_id' => (string) WholeJobGitHub::APP_ID,
            'yak.channels.github.private_key' => $key,
            'yak.channels.github.installation_id' => 11,
            'yak.channels.github.webhook_secret' => 'whole-job',
            'yak.channels.email' => ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => false],
            'yak.threads.stop_timeout_seconds' => 0,
        ]);
        (new ChannelServiceProvider(app()))->boot();
        app('router')->getRoutes()->refreshNameLookups();

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->github->answer($request));
        Process::fake();
        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            $name = class_basename($event->job->resolveName());
            $this->jobs[$name] = ($this->jobs[$name] ?? 0) + 1;
        });
        Event::listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            $this->jobErrors[] = class_basename($event->job->resolveName()) . ': ' . $event->exception->getMessage() . ' @ ' . basename($event->exception->getFile()) . ':' . $event->exception->getLine();
        });
    }

    public function clean(): void
    {
        File::deleteDirectory($this->sandboxes->root);
    }

    /** The next reply of Claude in a thread. A thread without one keeps working. */
    public function claude(string $name, Closure $behaviour): void
    {
        $this->behaviours[$name][] = $behaviour;
    }

    public function forget(string $name): void
    {
        unset($this->behaviours[$name]);
    }

    public function name(Thread $thread): string
    {
        return $thread->isChild() ? (string) $thread->name : ($thread->follows_thread_id === null ? 'main' : 'follow-up');
    }

    /** @param array<string, mixed> $input */
    public function tool(Thread $thread, string $tool, array $input = []): string
    {
        $callId = (string) Str::uuid();
        $this->push($thread, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => $tool, 'input' => $input]);
        $this->drive();
        $answers = array_filter($this->streams->commands("threads:{$thread->id}"), fn (array $command): bool => $command['type'] === 'tool_result' && $command['call_id'] === $callId);
        $answer = end($answers);
        $this->log[] = "tool {$this->name($thread)} {$tool}: " . ($answer === false ? '(no answer)' : $answer['content']);

        return $answer === false ? '' : (string) $answer['content'];
    }

    /** @param array<string, mixed> $line */
    public function push(Thread $thread, array $line, bool $fromBroker = false): void
    {
        $this->streams->pushOut("threads:{$thread->id}", $this->generation[$thread->id] ?? 1, ++$this->sequence, $line, $fromBroker);
    }

    public function drive(): void
    {
        do {
            $before = $this->sequence;
            Artisan::call('yak:thread-drivers', ['--once' => true]);
        } while ($before !== $this->sequence);
    }

    public function work(): int
    {
        $before = array_sum($this->jobs);
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--queue' => $this->queues(), '--sleep' => 0, '--tries' => 3]);

        return array_sum($this->jobs) - $before;
    }

    private function queues(): string
    {
        return DB::table('jobs')->distinct()->pluck('queue')->push('default')->unique()->implode(',');
    }

    /** Runs everything until nothing moves: jobs, the driver, Claude, and the grace time at the end of a turn. */
    public function settle(int $rounds = 60): void
    {
        for ($round = 0; $round < $rounds; $round++) {
            $moved = $this->work() > 0;
            $moved = $this->playClaude() || $moved;
            $this->drive();

            if (! $moved) {
                CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(35));
                Carbon::setTestNow(CarbonImmutable::now());
                $this->drive();

                if ($this->work() === 0 && ! $this->playClaude()) {
                    $this->expectOneStateEverywhere();

                    return;
                }
            }
        }

        throw new RuntimeException('The story never comes to rest: ' . json_encode($this->jobs));
    }

    /**
     * Whenever a story rests, every place that shows the state of a sub-thread says the same to everybody, and nothing
     * claims to work while Claude has nothing to do.
     */
    private function expectOneStateEverywhere(): void
    {
        $viewers = User::query()->orderBy('id')->get();

        foreach (Thread::query()->withoutGlobalScopes()->whereNull('parent_thread_id')->get() as $root) {
            foreach ($viewers as $viewer) {
                if (! Gate::forUser($viewer)->allows('view', $root)) {
                    continue;
                }

                $board = collect(ThreadBoardData::for($root, $viewer)['rows'] ?? [])->whereNotNull('threadId')->keyBy('threadId');
                $sidebar = collect(ThreadList::rowFor($viewer, $root)['children'] ?? [])->keyBy('id');

                foreach ($root->children()->withoutGlobalScopes()->get() as $child) {
                    $row = $board->get($child->public_id);
                    $listed = $sidebar->get($child->public_id);

                    if ($row === null || $listed === null) {
                        continue;
                    }

                    $where = "{$child->name}, seen by {$viewer->name}";
                    Assert::assertSame([$row['state'], $row['stateText']], [$listed['state'], $listed['stateText']], "The board and the sidebar say different things about {$where}.");
                    Assert::assertSame($row['stateText'] === 'Failed', ThreadRequestStatus::hasFailed($child), "The page of the sub-thread and the board do not agree that it failed: {$where}. The board says {$row['stateText']}.");
                    Assert::assertFalse($row['state'] === 'working' && $row['stateText'] === 'Working' && ! isset($this->waiting[$child->id]) && ! isset($this->asking[$child->id]), "Nothing runs, but the board says Working: {$where}.");
                }
            }
        }
    }

    /** Minutes pass with the commands of the schedule that touch threads and tasks, then everything settles. */
    public function minutes(int $count): void
    {
        for ($minute = 0; $minute < $count; $minute++) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
            Carbon::setTestNow(CarbonImmutable::now());
            $this->minutesPassed++;
            $due = ['yak:thread-sandboxes', 'yak:deliver-stack-results', 'yak:reap-account-slots'];
            $this->minutesPassed % 5 === 0 && array_push($due, 'yak:reap-orphaned-tasks', 'yak:reap-lost-pending', 'yak:check-stack-usage');
            $this->minutesPassed % 15 === 0 && array_push($due, 'yak:timeout-ci', 'yak:recover-stopped-tasks');
            $this->minutesPassed % 60 === 0 && array_push($due, 'yak:reconcile-pr-state', 'yak:co-owner:sweep');
            array_map(Artisan::call(...), $due);
            $this->settle();
        }
    }

    private function playClaude(): bool
    {
        $moved = false;

        foreach ($this->streams->channels('threads:') as $channel) {
            $id = (int) substr($channel, 8);
            $commands = $this->streams->commands($channel);

            // Closing a thread deletes its stream; a new one starts from the first command.
            if (count($commands) < ($this->commandCursor[$id] ?? 0)) {
                $this->commandCursor[$id] = 0;
            }

            while (($this->commandCursor[$id] ?? 0) < count($commands)) {
                $command = $commands[$this->commandCursor[$id] ?? 0];
                $this->commandCursor[$id] = ($this->commandCursor[$id] ?? 0) + 1;
                $this->hear(Thread::query()->withoutGlobalScopes()->findOrFail($id), $command);
                $moved = true;
            }

            $thread = Thread::query()->withoutGlobalScopes()->find($id);

            if ($thread !== null && isset($this->waiting[$id]) && ! isset($this->asking[$id]) && ($this->behaviours[$this->name($thread)] ?? []) !== []) {
                $this->reply($thread);
                $moved = true;
            }
        }

        return $moved;
    }

    /** @param array<string, mixed> $command */
    private function hear(Thread $thread, array $command): void
    {
        match ($command['type']) {
            'start_runner' => $this->startRunner($thread),
            'turn', 'steer' => $this->waiting[$thread->id][] = ['uuid' => $command['uuid'], 'text' => $command['text']],
            'interrupt' => $this->interrupt($thread),
            'end', 'kill' => $this->exitRunner($thread),
            'answer_question' => $this->resume($thread, $command['id'], (array) $command['answers']),
            'decline_question' => $this->resume($thread, $command['id'], [$command['message']]),
            default => null,
        };
        $this->drive();
    }

    private function startRunner(Thread $thread): void
    {
        $this->generation[$thread->id] = max($this->generation[$thread->id] ?? 0, (int) $thread->runner_generation) + 1;
        $this->push($thread, ['type' => 'runner', 'event' => 'started', 'pid' => 100 + $thread->id, 'holdsSteps' => true]);
        $this->push($thread, ['type' => 'system', 'subtype' => 'init', 'session_id' => "session-{$thread->id}", 'cwd' => '/workspace', 'tools' => [], 'mcp_servers' => [], 'slash_commands' => []]);
    }

    private function exitRunner(Thread $thread): void
    {
        $this->push($thread, ['type' => 'broker', 'event' => 'runner_exited', 'generation' => $this->generation[$thread->id] ?? 1, 'exit_code' => 0], fromBroker: true);
        unset($this->waiting[$thread->id], $this->asking[$thread->id]);
    }

    private function interrupt(Thread $thread): void
    {
        $this->push($thread, ['type' => 'runner', 'event' => 'interrupted']);
        $this->finish($thread, '', ['subtype' => 'error_during_execution', 'is_error' => true]);
        unset($this->asking[$thread->id]);
    }

    private function reply(Thread $thread): void
    {
        $name = $this->name($thread);
        $text = implode("\n\n", array_column($this->waiting[$thread->id], 'text'));
        $this->turns[] = ['thread' => $name, 'text' => $text];
        $behaviour = array_shift($this->behaviours[$name]);

        foreach ($this->waiting[$thread->id] as $message) {
            $this->push($thread, ['type' => 'command_lifecycle', 'command_uuid' => $message['uuid'], 'state' => 'started', 'session_id' => "session-{$thread->id}"]);
        }

        $this->drive();
        $answer = $behaviour($thread->refresh(), $text, $this);

        if ($answer instanceof Generator) {
            $this->asking[$thread->id] = $answer;
            $this->ask($thread, $answer);

            return;
        }

        if ($answer === 'CRASH') {
            $this->push($thread, ['type' => 'broker', 'event' => 'runner_exited', 'generation' => $this->generation[$thread->id], 'exit_code' => 137], fromBroker: true);
            unset($this->waiting[$thread->id]);

            return;
        }

        $status = preg_match('/^API Error: (\d+)/', (string) $answer, $match) === 1 ? (int) $match[1] : null;
        $this->finish($thread, (string) $answer, $status === null ? [] : ['is_error' => true, 'api_error_status' => $status]);
    }

    private function ask(Thread $thread, Generator $reply): void
    {
        $question = (string) $reply->current();
        $id = 'question-' . ++$this->sequence;
        $this->push($thread, ['type' => 'assistant', 'session_id' => "session-{$thread->id}", 'message' => ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => "toolu_{$id}", 'name' => 'AskUserQuestion', 'input' => []]]]]);
        $this->push($thread, ['type' => 'runner', 'event' => 'question', 'id' => $id, 'toolUseId' => "toolu_{$id}", 'questions' => [['question' => $question, 'header' => 'Choice', 'options' => [['label' => 'Monthly', 'description' => ''], ['label' => 'Weekly', 'description' => '']], 'multiSelect' => false]]]);
        $this->drive();
    }

    /** @param array<array-key, mixed> $answers */
    private function resume(Thread $thread, string $questionId, array $answers): void
    {
        $reply = $this->asking[$thread->id] ?? null;

        if ($reply === null) {
            return;
        }

        unset($this->asking[$thread->id]);
        $this->push($thread, ['type' => 'user', 'session_id' => "session-{$thread->id}", 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => "toolu_{$questionId}", 'content' => json_encode($answers)]]]]);
        $reply->send($answers);
        $this->finish($thread, (string) $reply->getReturn());
    }

    /** @param array<string, mixed> $overrides */
    private function finish(Thread $thread, string $text, array $overrides = []): void
    {
        if ($text !== '') {
            $this->push($thread, ['type' => 'assistant', 'session_id' => "session-{$thread->id}", 'message' => ['id' => 'message-' . ++$this->sequence, 'role' => 'assistant', 'model' => 'claude', 'content' => [['type' => 'text', 'text' => $text]]], ...(isset($overrides['api_error_status']) ? ['is_api_error_message' => true, 'api_error_status' => $overrides['api_error_status']] : [])]);
        }

        $this->push($thread, array_merge(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => $text, 'session_id' => "session-{$thread->id}", 'num_turns' => 3, 'duration_ms' => 1000, 'total_cost_usd' => 0.1, 'usage' => []], $overrides));

        foreach ($this->waiting[$thread->id] ?? [] as $message) {
            $this->push($thread, ['type' => 'command_lifecycle', 'command_uuid' => $message['uuid'], 'state' => 'completed', 'session_id' => "session-{$thread->id}"]);
        }

        unset($this->waiting[$thread->id]);
    }

    /** GitHub reports the checks of a pull request's branch. */
    public function checks(string $repo, string $branch, bool $passed): void
    {
        $sha = (string) $this->sandboxes->branchHead($repo, $branch);
        $this->github->checks[$sha] = $passed ? 'success' : 'failure';
        $numbers = array_values(array_map(fn (array $pull): array => ['number' => $pull['number']], array_filter($this->github->pulls, fn (array $pull): bool => $pull['repo'] === $repo && $pull['head'] === $branch && $pull['state'] === 'open')));
        $this->webhook('check_suite', ['action' => 'completed', 'check_suite' => [
            'id' => random_int(1, 1_000_000), 'head_branch' => $branch, 'head_sha' => $sha, 'status' => 'completed', 'conclusion' => $passed ? 'success' : 'failure',
            'app' => ['id' => 15368, 'slug' => 'github-actions'], 'pull_requests' => $numbers, 'head_repository' => ['full_name' => $repo],
        ], 'repository' => ['full_name' => $repo, 'default_branch' => 'main'], 'installation' => ['id' => 11], 'sender' => ['login' => 'github-actions[bot]', 'id' => 5, 'type' => 'Bot']]);
    }

    public function merge(string $repo, int $number): void
    {
        $this->endPullRequest($repo, $number, isMerged: true);
    }

    public function close(string $repo, int $number): void
    {
        $this->endPullRequest($repo, $number, isMerged: false);
    }

    private function endPullRequest(string $repo, int $number, bool $isMerged): void
    {
        $before = $this->github->pull($repo, $number);
        $isMerged ? $this->github->merge($repo, $number) : $this->github->close($repo, $number);
        $isMerged && $this->sandboxes->merge($repo, (string) data_get($before, 'head.ref'));
        $this->webhook('pull_request', ['action' => 'closed', 'number' => $number, 'pull_request' => [...$this->github->pull($repo, $number), 'merged_by' => ['login' => 'jane', 'id' => 1], 'merge_commit_sha' => $this->sandboxes->branchHead($repo, 'main')], 'repository' => ['full_name' => $repo, 'default_branch' => 'main'], 'installation' => ['id' => 11], 'sender' => ['login' => 'jane', 'id' => 1, 'type' => 'User']]);
    }

    /** @param array<string, mixed> $payload */
    private function webhook(string $event, array $payload): void
    {
        $body = (string) json_encode($payload);
        $response = test()->call('POST', '/webhooks/ci/github', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => $event, 'HTTP_X_GITHUB_DELIVERY' => bin2hex(random_bytes(8)),
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'whole-job'),
        ], $body);
        $this->log[] = "webhook {$event}: {$response->status()} " . mb_substr((string) $response->getContent(), 0, 200);

        // A webhook that Yak does not take would let a test pass for the wrong reason.
        if ($response->status() >= 300) {
            throw new RuntimeException("Yak answered the webhook {$event} with {$response->status()}.", 0, $response->exception);
        }
    }
}
