<?php

use App\Channels\Slack\SenderPolicy;
use App\DataTransferObjects\ConfigFile;
use App\DataTransferObjects\ConfigSnapshot;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TelemetryEvent;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\PreviewAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Repositories\RepositoryPeople;
use App\Services\RepositoryConfig;
use App\Services\RepositoryConfigParser;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Repos\RepositoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\TestResponse;
use Pest\Browser\Api\AwaitableWebpage;
use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\OpenRepositoryPeople;
use Tests\Support\StrictHttpFactory;
use Tests\TestCase;

require_once __DIR__ . '/Helpers/HarnessHelpers.php';

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        // Thread tests never reach Incus or the pipe broker. Tests that need
        // the real Redis streams construct RedisBrokerStreams themselves.
        app()->singleton(SandboxManager::class, FakeSandboxManager::class);

        // Wide enough for the addresses that the tests give their sandboxes. The tests of the check set their own.
        config(['yak.sandbox.networks' => implode(',', array_map(fn (int $number): string => "runner-{$number}=10.0.0.0/8", range(1, 10)))]);

        // tests/Harness/diagnose.php runs the tests again at moments where dates go wrong.
        if (getenv('YAK_TEST_NOW') !== false) {
            freezeTestClock();
        }

        // Most tests are not about who may open a repository on GitHub; askGitHubWhoOpensRepositories() brings the rule back.
        app()->bind(RepositoryPeople::class, OpenRepositoryPeople::class);

        // Most tests open pull requests for people without a GitHub account. The tests of the co-owner gate turn it on.
        config(['yak.co_owner_gate.default_mode' => 'off']);

        // Saving a thread queues a state pass; with the sync queue it would run inside every test that saves one.
        // The tests of the pass run the job by hand.
        Bus::fake([RecordThreadStatesJob::class]);

        // Thread ids restart at 1 in every test while Redis outlives them, so each test gets its own event-window key space.
        config(['yak.threads.realtime_key_prefix' => uniqid('feature-', true) . ':']);
        app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
        app()->singleton(SessionFileSync::class, FakeSessionFileSync::class);

        // Slack webhook tests post as arbitrary user IDs. The sender policy
        // tests swap the real SenderPolicy back in with faked Slack lookups.
        app()->instance(SenderPolicy::class, new class extends SenderPolicy
        {
            public function isAllowed(string $userId, string ...$payloadTeamIds): bool
            {
                return true;
            }

            public function botUserId(): ?string
            {
                return 'U_BOT_ID';
            }
        });

        // Most tests never touch GitHub. They see the database values, as a
        // repository without `.yak/` files does. Tests of the reader itself
        // call app()->forgetInstance(RepositoryConfig::class).
        app()->instance(RepositoryConfig::class, new class extends RepositoryConfig
        {
            public function __construct() {}

            public function snapshot(Repository $repository): ConfigSnapshot
            {
                return ConfigSnapshot::unavailable();
            }
        });
    })
    ->in('Feature');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        app()->bind(RepositoryPeople::class, OpenRepositoryPeople::class);
        config(['yak.co_owner_gate.default_mode' => 'off']);
    })
    ->in('Contract', 'E2e');

// Rewritten areas start each test at one moment, never sleep and never reach the network. See tests/README.md.
pest()
    ->beforeEach(function (): void {
        $this->processorSecondsAtStart = processorSeconds();
        freezeTestClock();
        Http::swap(new StrictHttpFactory);
        Sleep::fake(syncWithCarbon: true);
    })
    ->afterEach(function (): void {
        $http = Http::getFacadeRoot();
        expect($http instanceof StrictHttpFactory ? $http->unanswered->getArrayCopy() : ['the HTTP client was swapped'])
            ->toBe([], 'The code sent requests that have no fake answer. Add them to Http::fake().');
        if (getenv('CI') !== false) {
            failSlowTest(processorSeconds() - $this->processorSecondsAtStart);
        }
    })
    ->in(...rewrittenTestFolders('Feature'));

// Unit tests have no app to clean up after them, and the next test of the process can be of an area that needs the real clock.
pest()
    ->beforeEach(function (): void {
        $this->processorSecondsAtStart = processorSeconds();
        freezeTestClock();
        Sleep::fake(syncWithCarbon: true);
    })
    ->afterEach(function (): void {
        Sleep::fake(false);
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        if (getenv('CI') !== false) {
            failSlowTest(processorSeconds() - $this->processorSecondsAtStart);
        }
    })
    ->in(...rewrittenTestFolders('Unit'));

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        // Thread ids restart at 1 in every test while Redis outlives them, so each test gets its own event-window key space.
        config(['yak.threads.realtime_key_prefix' => uniqid('browser-', true) . ':']);
        app()->bind(RepositoryPeople::class, OpenRepositoryPeople::class);
        config(['yak.co_owner_gate.default_mode' => 'off']);
    })
    ->in('Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
|
| Test helpers are loaded from the tests/Helpers directory. These provide
| reusable functions for common test operations like faking Claude CLI
| responses and asserting external API interactions.
|
*/

require_once __DIR__ . '/Helpers/ClaudeHelpers.php';
require_once __DIR__ . '/Helpers/RepositoryPeopleHelpers.php';
require_once __DIR__ . '/Helpers/AssertionHelpers.php';
require_once __DIR__ . '/Helpers/LinearHelpers.php';
require_once __DIR__ . '/Helpers/GitHubHelpers.php';
require_once __DIR__ . '/Helpers/SlackHelpers.php';
require_once __DIR__ . '/Helpers/BrowserHelpers.php';
require_once __DIR__ . '/Helpers/RunnerStreamFixture.php';
require_once __DIR__ . '/Helpers/ReviewRunHelpers.php';
require_once __DIR__ . '/Helpers/IncusSimulator.php';
require_once __DIR__ . '/Support/AppApiHelpers.php';

foreach (glob(__DIR__ . '/Support/App/*.php') ?: [] as $featureHelpers) {
    require_once $featureHelpers;
}

/** Gives the GitHub App a signing key, for tests whose code signs a token request. */
/**
 * Runs the jobs of a class that a request pushed onto the faked queue, the way a worker would.
 */
function runPushedJobs(string $jobClass): void
{
    foreach (Queue::pushed($jobClass) as $job) {
        $job->handle();
    }
}

function useGitHubAppKey(): void
{
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
}

/**
 * What GitHub answers for an installation of the account `acme`.
 *
 * @param  array<string, string>  $permissions
 * @param  list<string>  $privateRepositories
 * @return array<string, mixed>
 */
function installationFakes(array $permissions, array $privateRepositories = ['acme/app', 'acme/lib', 'acme/docs'], int $installationId = 42, bool $withTokens = false): array
{
    $tokens = ! $withTokens ? [] : ["api.github.com/app/installations/{$installationId}/access_tokens" => fn (Request $request) => Http::response(isset($request['repositories'])
        ? ['token' => 'ghs_scoped', 'repository_selection' => 'selected', 'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']), 'permissions' => $request['permissions']]
        : ['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201)];

    return [
        ...$tokens,
        'api.github.com/repos/*/installation' => Http::response(['id' => $installationId]),
        "api.github.com/app/installations/{$installationId}" => Http::response(['account' => ['login' => 'acme'], 'permissions' => $permissions]),
        'api.github.com/installation/repositories*' => Http::response([
            'total_count' => count($privateRepositories),
            'repositories' => array_map(fn (string $fullName): array => [
                'id' => crc32($fullName), 'full_name' => $fullName, 'name' => explode('/', $fullName)[1], 'default_branch' => 'main',
                'clone_url' => "https://github.com/{$fullName}.git", 'private' => true,
            ], $privateRepositories),
        ]),
    ];
}

/**
 * The card's description is a stretched link (its `::after` pseudo-element
 * covers the whole card) so tapping anywhere non-interactive on the card
 * opens the task -- exactly what a real click does, since the browser hit
 * -tests to the topmost element at the click point. This plugin's `click()`
 * refuses that on purpose (it verifies the target itself, not something
 * covering it, receives the event), so this forces a real click at the
 * selector's coordinates to prove the overlay behaves the way a user's tap
 * would.
 */
function forceClick(AwaitableWebpage $page, string $selector): void
{
    $page->page()->locator($selector)->click(['force' => true]);
}

/**
 * Replaces the faked `artifacts` disk with one that records every path read whole with `get()`, so a test can prove
 * that a large file is never loaded into memory. Call it after `Storage::fake('artifacts')`.
 *
 * @return ArrayObject<int, string> the paths read, in order
 */
function recordArtifactReads(): ArrayObject
{
    $fake = Storage::disk('artifacts');
    $reads = new ArrayObject;
    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends LocalFilesystemAdapter
    {
        /** @var ArrayObject<int, string> */
        public ArrayObject $reads;

        public function get($path)
        {
            $this->reads->append($path);

            return parent::get($path);
        }
    };
    $disk->reads = $reads;
    Storage::set('artifacts', $disk);

    return $reads;
}

/**
 * Serve fixed `.yak/` files to every Repository::settings() call in a test.
 *
 * @param  array<string, string>  $files  file name under .yak/ => raw content
 */
function fakeYakFiles(array $files, string $sha = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): void
{
    $parsed = [];
    foreach ($files as $name => $content) {
        $result = (new RepositoryConfigParser)->parse($name, $content);
        expect($result['errors'])->toBe([]);
        $parsed[$name] = new ConfigFile($name, $result['data'], $content, $sha, null, null, null);
    }
    bindConfigSnapshot(new ConfigSnapshot('read', $sha, CarbonImmutable::now(), null, $parsed));
}

/**
 * Serve an unreachable snapshot for the named repository slugs and a clean
 * read with no files for every other repository.
 *
 * @param  list<string>  $slugs
 */
function fakeUnreachableYakRead(array $slugs): void
{
    app()->instance(RepositoryConfig::class, new class($slugs) extends RepositoryConfig
    {
        /** @param list<string> $slugs */
        public function __construct(private array $slugs) {}

        public function snapshot(Repository $repository): ConfigSnapshot
        {
            return in_array($repository->slug, $this->slugs, true)
                ? new ConfigSnapshot('unreachable', null, null, 'GitHub is down', [])
                : new ConfigSnapshot('read', str_repeat('a', 40), CarbonImmutable::now(), null, []);
        }
    });
}

/**
 * Configure the GitHub App and fake the API calls ConfigPullRequests makes for acme/api.
 * Pass a status to make the pull request POST fail instead.
 */
function fakeGithubConfigPullRequestApi(int $pullRequestStatus = 201, array $overrides = []): void
{
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 99999);

    Http::fake($overrides + [
        'api.github.com/app/installations/*/access_tokens' => fn (Request $request) => Http::response(isset($request['repositories'])
            ? ['token' => 't', 'repository_selection' => 'selected', 'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']), 'permissions' => $request['permissions']]
            : ['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/app/installations/99999' => Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write']]),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [['id' => 1, 'full_name' => 'acme/api', 'name' => 'api', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/api.git', 'private' => true]]]),
        'api.github.com/repos/acme/api/branches/main' => Http::response(['commit' => ['sha' => 'base', 'commit' => ['tree' => ['sha' => 'tree']]]]),
        'api.github.com/repos/acme/api/git/blobs' => Http::response(['sha' => 'blob'], 201),
        'api.github.com/repos/acme/api/git/trees' => Http::response(['sha' => 'tree2'], 201),
        'api.github.com/repos/acme/api/git/commits' => Http::response(['sha' => 'commit'], 201),
        'api.github.com/repos/acme/api/git/refs' => Http::response(['ref' => 'x'], 201),
        'api.github.com/repos/acme/api/git/refs/heads/*' => Http::response(['ref' => 'x']),
        'api.github.com/repos/acme/api/pulls?*' => Http::response([]),
        'api.github.com/repos/acme/api/pulls' => $pullRequestStatus === 201
            ? Http::response(['number' => 12, 'html_url' => 'https://github.com/acme/api/pull/12'], 201)
            : Http::response(['message' => 'boom'], $pullRequestStatus),
        'api.github.com/repos/acme/api/issues/12/labels' => Http::response([]),
    ]);
}

/**
 * Serve a fixed snapshot to every RepositoryConfig::snapshot() and fromStorage() call in a test.
 */
function bindConfigSnapshot(ConfigSnapshot $snapshot): void
{
    app()->instance(RepositoryConfig::class, new class($snapshot) extends RepositoryConfig
    {
        public function __construct(private ConfigSnapshot $fixedSnapshot) {}

        public function snapshot(Repository $repository): ConfigSnapshot
        {
            return $this->fixedSnapshot;
        }

        public function fromStorage(Repository $repository): ConfigSnapshot
        {
            return $this->fixedSnapshot;
        }
    });
}

/** From here on only the stored config answers. A read from GitHub fails the test. */
function allowOnlyStoredConfig(): void
{
    $stored = app(RepositoryConfig::class)->fromStorage(new Repository);
    test()->mock(RepositoryConfig::class)->shouldReceive('fromStorage')->andReturn($stored);
}

/**
 * Give the GitHub App a real signing key, an app id and an installation id,
 * so AppService can mint installation tokens against Http::fake().
 */
function configureFakeGitHubApp(): void
{
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 99999);
}

/**
 * The installation-token stub. Register it before any catch-all stub, or the
 * token request gets the catch-all response.
 *
 * @return array<string, mixed>
 */
function gitHubTokenFake(): array
{
    return ['api.github.com/app/installations/*/access_tokens' => Http::response([
        'token' => 'ghs_token',
        'expires_at' => now()->addHour()->toIso8601String(),
    ])];
}

/**
 * GitHub answers for the settings baseline a thread's first turn fetches: a branch head and no settings file.
 */
function fakeSettingsBaselineGitHub(): void
{
    configureFakeGitHubApp();
    Http::fake([...gitHubTokenFake(), ...settingsBaselineGitHubFakes()]);
}

/**
 * The same answers, to put ahead of a catch-all stub of a test's own fake.
 *
 * @return array<string, mixed>
 */
function settingsBaselineGitHubFakes(): array
{
    return [
        'api.github.com/repos/*/branches/*' => Http::response(['commit' => ['sha' => str_repeat('0', 40)]]),
        'api.github.com/repos/*/contents/.claude/settings.json*' => Http::response(['message' => 'Not Found'], 404),
    ];
}

/**
 * A two-area risk profile: both areas are high, the second matches no file in
 * the usual fake tree, and one question is open.
 */
function versionOneRiskProfileYaml(): string
{
    return <<<'YAML'
version: 1
areas:
  - name: API middleware and HTTP kernel
    risk: high
    paths: ["app/Http/Middleware/**", "app/Http/Kernel.php"]
    symbols: []
    rationale: Every request passes through these.
    evidence: ["Kernel registers global middleware"]
  - name: Legacy geocoder shim
    risk: high
    paths: ["lib/legacy-shim/**"]
    symbols: []
    rationale: Old code.
    evidence: ["git log"]
unknowns: ["Does launcher/ touch production credentials?"]
YAML;
}

function concernsYaml(): string
{
    return <<<'YAML'
version: 2
concerns:
  - name: Customer charges and Stripe writes
    approval: always_human
    description: Code that decides how much a customer is charged or credited.
  - name: Usage metering and credit accounting
    approval: when_tested
    description: Counting and attributing billable requests to accounts.
YAML;
}

/**
 * Fake the GitHub calls behind the risk map: the head tree, the
 * last commit of the profile file and the pull request that merged it.
 *
 * `$pullRequests` maps a PR number to its changed files, or to an HTTP status
 * the PR answers with; `$branches` maps a branch name to its compare files.
 * Any other PR or branch is not found.
 *
 * @param  list<string>  $paths
 * @param  array<int, list<array<string, string>>|int>  $pullRequests
 * @param  array<string, list<array<string, string>>>  $branches
 */
function fakeRiskMapGitHub(array $paths, bool $isTruncated = false, int $treeStatus = 200, array $pullRequests = [], array $branches = []): void
{
    $changeFakes = [];
    foreach ($pullRequests as $number => $files) {
        if (is_int($files)) {
            $changeFakes["api.github.com/repos/*/pulls/{$number}*"] = Http::response(['message' => 'Error'], $files);

            continue;
        }
        $changeFakes["api.github.com/repos/*/pulls/{$number}/files*"] = Http::response($files);
        $changeFakes["api.github.com/repos/*/pulls/{$number}"] = Http::response(['number' => $number, 'html_url' => "https://github.com/o/r/pull/{$number}"]);
    }
    foreach ($branches as $branch => $files) {
        $changeFakes['api.github.com/repos/*/compare/*...' . rawurlencode($branch) . '*'] = Http::response(['files' => $files]);
    }
    $changeFakes['api.github.com/repos/*/pulls/*'] = Http::response(['message' => 'Not Found'], 404);
    $changeFakes['api.github.com/repos/*/compare/*'] = Http::response(['message' => 'Not Found'], 404);

    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + $changeFakes + [
        'api.github.com/repos/*/git/trees/*' => Http::response(['truncated' => $isTruncated, 'tree' => array_map(fn (string $path): array => ['path' => $path, 'type' => 'blob'], $paths)], $treeStatus),
        'api.github.com/repos/*/contents/*' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/*/commits/*/pulls' => Http::response([['number' => 4801, 'title' => 'Add profile', 'html_url' => 'https://github.com/o/r/pull/4801', 'merged_at' => '2026-10-09T10:00:00Z']]),
        'api.github.com/repos/*/commits*' => Http::response([['sha' => str_repeat('b', 40), 'commit' => ['author' => ['name' => 'Alex Morgan', 'date' => '2026-10-09T10:00:00Z']]]]),
        '*' => Http::response([], 500),
    ]);
}

/**
 * Fake a GitHub with no open pull request on any branch.
 */
function fakeNoRiskProfilePullRequest(): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/*/pulls*' => Http::response([])]);
}

/** @return list<string> */
function riskMapPaths(): array
{
    return array_merge(
        array_map(fn ($i) => "app/Http/Middleware/M{$i}.php", range(1, 30)),
        array_map(fn ($i) => "app/Support/S{$i}.php", range(1, 50)),
        array_map(fn ($i) => "tests/Feature/T{$i}Test.php", range(1, 80)),
        ['app/Http/Kernel.php', '.yak/config.yml', 'README.md'],
    );
}

function riskMapProfileYaml(): string
{
    return <<<'YAML'
version: 1
areas:
  - name: API middleware and HTTP kernel
    risk: high
    paths: ["app/Http/Middleware/**", "app/Http/Kernel.php"]
    symbols: []
    rationale: Every request passes through these.
    evidence: ["Kernel registers global middleware"]
  - name: Support helpers
    risk: low
    paths: ["app/Support/**"]
    symbols: []
    rationale: Small shared helpers.
    evidence: ["Helpers only"]
unknowns: []
YAML;
}

/**
 * Sign a Slack webhook payload using the v0:timestamp:body format.
 *
 * @return array{HTTP_X-Slack-Request-Timestamp: string, HTTP_X-Slack-Signature: string}
 */
function signSlackInteractivePayload(string $body, string $secret): array
{
    $timestamp = (string) now()->getTimestamp();
    $basestring = "v0:{$timestamp}:{$body}";
    $signature = 'v0=' . hash_hmac('sha256', $basestring, $secret);

    return [
        'HTTP_X-Slack-Request-Timestamp' => $timestamp,
        'HTTP_X-Slack-Signature' => $signature,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ];
}

function enableSlackForInteractive(): string
{
    $secret = 'test-interactive-secret';

    config()->set('yak.channels.slack', [
        'driver' => 'slack',
        'bot_token' => 'xoxb-test',
        'signing_secret' => $secret,
    ]);

    (new ChannelServiceProvider(app()))->boot();

    return $secret;
}

/**
 * The plain-text body a mail client produces when forwarding the Sentry
 * budget email with a note on top, in that client's forward format.
 */
function forwardedEmailBody(string $client, string $note = "Figure out why the error consumption is so high, and whether it's in the acme repo"): string
{
    $original = "Your organization, Acme, has consumed 82% of its monthly errors pay-as-you-go budget.\n\nErrors 1,718,278 / 100,000";
    $subject = "You've consumed 82% of your monthly pay-as-you-go budget for errors";

    return match ($client) {
        'gmail' => "{$note}\n\n---------- Forwarded message ---------\nFrom: Sentry <noreply@md.getsentry.com>\nDate: Sun, Nov 9, 2026 at 8:31 PM\nSubject: {$subject}\nTo: <alex@example.org>\n\n\n{$original}\n",
        'apple-mail', 'hey' => "{$note}\n\nBegin forwarded message:\n\nFrom: Sentry <noreply@md.getsentry.com>\nSubject: {$subject}\nDate: November 9, 2026 at 20:31:00 GMT+1\nTo: alex@example.org\n\n{$original}\n",
        'outlook' => "{$note}\n\n________________________________\nFrom: Sentry <noreply@md.getsentry.com>\nSent: Sunday, November 9, 2026 8:31 PM\nTo: Alex Morgan <alex@example.org>\nSubject: {$subject}\n\n{$original}\n",
        'outlook-classic' => "{$note}\n\n-----Original Message-----\nFrom: Sentry <noreply@md.getsentry.com>\nSent: Sunday, November 9, 2026 8:31 PM\nTo: Alex Morgan\nSubject: {$subject}\n\n{$original}\n",
        default => throw new InvalidArgumentException("Unknown client {$client}"),
    };
}

/**
 * A Postmark inbound webhook payload for a forward from amorgan@example.com
 * that passed DKIM for example.com.
 *
 * @param  array<string, mixed>  $overrides
 * @param  array<string, string>  $headers
 * @return array<string, mixed>
 */
function postmarkPayload(array $overrides = [], array $headers = []): array
{
    $headers = [
        'X-Spam-Tests' => 'DKIM_SIGNED,DKIM_VALID,DKIM_VALID_AU,SPF_PASS',
        'Message-ID' => '<forward-1@example.com>',
        ...$headers,
    ];

    $payload = [
        'FromName' => 'Alex Morgan',
        'FromFull' => ['Email' => 'amorgan@example.com', 'Name' => 'Alex Morgan', 'MailboxHash' => ''],
        'To' => 'yak@yak.example.test',
        'ToFull' => [['Email' => 'yak@yak.example.test', 'Name' => '', 'MailboxHash' => '']],
        'Subject' => "Fwd: You've consumed 82% of your monthly pay-as-you-go budget for errors",
        'MessageID' => '73e6d360-66eb-11e1-8e72-a8904824019b',
        'Date' => 'Sun, 9 Nov 2026 20:35:00 +0100',
        'TextBody' => forwardedEmailBody('gmail'),
        'HtmlBody' => '',
        'Headers' => collect($headers)->map(fn (string $value, string $name): array => ['Name' => $name, 'Value' => $value])->values()->all(),
        'Attachments' => [],
        ...$overrides,
    ];

    // The From string and the raw message follow the final sender, the way
    // Postmark builds them from the same message.
    $sender = is_array($payload['FromFull']) && is_string($payload['FromFull']['Email'] ?? null) ? trim($payload['FromFull']['Email']) : '';
    $domain = Str::afterLast($sender, '@');
    $rawHeaders = collect($headers)->map(fn (string $value, string $name): string => "{$name}: {$value}")->implode("\r\n");
    $recipients = fn (string $field): string => collect(is_array($payload[$field] ?? null) ? $payload[$field] : [])
        ->map(fn (mixed $recipient): string => is_array($recipient) && is_string($recipient['Email'] ?? null) ? $recipient['Email'] : '')
        ->filter()->implode(', ');
    $addressHeaders = collect(['To' => $recipients('ToFull'), 'Cc' => $recipients('CcFull')])
        ->filter()->map(fn (string $value, string $name): string => "{$name}: {$value}\r\n")->implode('');

    return [
        'From' => $sender,
        'RawEmail' => "DKIM-Signature: v=1; a=rsa-sha256; d={$domain}; s=sel; h=from:to:cc:subject; bh=abc; b=def\r\nFrom: Alex Morgan <{$sender}>\r\n{$addressHeaders}Subject: {$payload['Subject']}\r\n{$rawHeaders}\r\n\r\n" . (is_string($payload['TextBody']) ? $payload['TextBody'] : ''),
        ...$payload,
        ...array_intersect_key($overrides, ['From' => true, 'RawEmail' => true]),
    ];
}

/**
 * A valid per-preview cookie value for a host, as /_yak/auth would issue it.
 */
function previewCookie(string $host, ?int $userId = null): string
{
    $userId ??= User::factory()->create()->id;
    preg_match('/=([^;]+);/', app(PreviewAccess::class)->setCookieHeader($host, $userId), $matches);

    return $matches[1];
}

/**
 * Marks the thread family as one that read a connection with sensitive data.
 */
function readsSensitiveConnection(Thread $thread): Thread
{
    ThreadConnectionUse::query()->create(['root_thread_id' => $thread->root_thread_id ?? $thread->id, 'connection_id' => Connection::factory()->sensitive()->create()->id]);

    return $thread;
}

/**
 * The ParaTest worker token ("1", "2", ... or "0" outside a parallel run),
 * for prefixing Redis keys so parallel workers never share state.
 */
function parallelToken(): string
{
    return (string) (ParallelTesting::token() ?: '0');
}

/**
 * Runs the outside reads that a `Queue::fake()` caught, as a queue worker would.
 */
function runRemoteReads(): void
{
    foreach (Queue::pushed(RefreshRemoteReadJob::class) as $job) {
        $job->handle();
    }
}

/**
 * Reads whether Yak can reach each repository, so a start with them as extras finds the answer ready.
 * Call it after faking GitHub.
 */
function warmRepositoryAccess(User $user, string ...$slugs): void
{
    foreach ($slugs as $slug) {
        app(RepositoryAccess::class)->lookup($slug, RemoteAudience::forUser($user));
    }

    runRemoteReads();
}

/*
 * A webhook that queues its work answers `{ok, queued}`; the job records the outcome the handler reached as a
 * `webhook.received` telemetry event. This asserts the handler's `skipped`, `handled` and `filtered` answers from
 * either place, so a test reads the same whether the work ran in the request or in the job.
 */
TestResponse::macro('assertWebhookJson', function (array $expected) {
    /** @var TestResponse $this */
    if ($this->json('queued') !== true) {
        return $this->assertJson($expected);
    }

    $properties = TelemetryEvent::query()->where('name', 'webhook.received')->latest('id')->first()?->properties ?? [];
    $outcomes = ['skipped' => 'skipped', 'handled' => 'accepted', 'filtered' => 'rejected'];

    if (($expected['dispatched'] ?? false) === true || ($expected['updated'] ?? false) === true) {
        Assert::assertSame('accepted', $properties['outcome'] ?? null);
    }

    foreach ($expected as $key => $value) {
        if (isset($outcomes[$key])) {
            Assert::assertSame([$outcomes[$key], $value], [$properties['outcome'] ?? null, $properties['reason'] ?? null], "The queued webhook did not end as {$key}: {$value}.");
        }
    }

    return $this;
});

TestResponse::macro('assertWebhookJsonPath', function (string $path, mixed $value) {
    /** @var TestResponse $this */
    if ($this->json('queued') !== true) {
        return $this->assertJsonPath($path, $value);
    }

    return $this->assertWebhookJson([$path => $value]);
});

// No release records a thread's whole history yet, so the Mac tests say that it is known.
pest()->beforeEach(function (): void {
    Thread::creating(function (Thread $thread): void {
        $thread->has_known_history ??= true;
    });
})->in('Feature/Macs');

pest()->group('browser')->in('Browser');
pest()->group('contract')->in('Contract');

require_once __DIR__ . '/Feature/Teleport/CliTestHelpers.php';

/**
 * Opens a page twice: the first request queues the background reads and the queue runs them (a sync queue at
 * once, a faked queue here), the second shows what they read.
 */
function primedRepositoryGet(string $url): TestResponse
{
    test()->get($url);

    if (Queue::getFacadeRoot() instanceof QueueFake) {
        Queue::pushed(RefreshRemoteReadJob::class)->each(fn (RefreshRemoteReadJob $job) => $job->handle());
    }

    return test()->get($url);
}

/** Marks every thread made from here on as having a sandbox that is prepared for shells. */
function shellsReadyForNewThreads(): void
{
    Thread::created(fn (Thread $thread) => Cache::put(SandboxShellUser::readyCacheKey($thread), true, 3600));
}

/**
 * The processes cbox-init starts in a container of the given role (docker/cbox-init/{role}.yaml).
 *
 * @return array<string, array<string, mixed>>
 */
function containerProcesses(string $role = 'all'): array
{
    return Yaml::parseFile(base_path("docker/cbox-init/{$role}.yaml"))['processes'];
}

/**
 * Gives a runner server a fresh host reading, as its broker would, without a Redis server.
 * Every server named in one test keeps its reading; other servers have none.
 */
function reachableServer(string $server, array $reading = []): void
{
    if (! app()->bound('test.reachable-servers')) {
        $readings = app()->instance('test.reachable-servers', new ArrayObject);
        $connection = Mockery::mock();
        $connection->shouldReceive('getrange')->andReturnUsing(fn (string $key, int $start, int $end): string => substr($readings[$key] ?? '', $start, $end - $start + 1));
        Redis::shouldReceive('connection')->with('threads-commands')->andReturn($connection);
    }

    app('test.reachable-servers')["broker:host@{$server}"] = json_encode([
        'at' => now()->getTimestamp(), 'memory_total' => 100, 'memory_available' => 40,
        'load1' => 0.5, 'cpu_threads' => 8, 'pool_used' => 25, 'pool_total' => 100,
        ...$reading,
    ]);
}

/**
 * The body of an answer without the address that a Yak page repeats, to compare the answers of two addresses.
 */
function withoutPageAddress(string|false $body): string
{
    return (string) preg_replace('/"url":"(?:[^"\\\\]|\\\\.)*","version"/', '"url":"","version"', (string) $body);
}

/** The Redis cache gives a number back as a string, and the array cache of the tests does not. */
function cacheNumbersAsRedisDoes(): void
{
    Cache::extend('numbers-as-strings', fn () => Cache::repository(new class extends ArrayStore
    {
        public function get($key)
        {
            $value = parent::get($key);

            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
    }));
    config()->set(['cache.stores.numbers-as-strings' => ['driver' => 'numbers-as-strings'], 'cache.default' => 'numbers-as-strings']);
}
