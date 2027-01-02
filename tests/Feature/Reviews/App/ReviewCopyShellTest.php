<?php

use App\Enums\DeploymentStatus;
use App\Enums\GitHubVisibility;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\PlaceShellGitHubTokenJob;
use App\Jobs\Reviews\PrepareCopyShellJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\ReviewCopy;
use App\Models\Thread;
use App\Models\User;
use App\Services\Datasets\DatasetClones;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewStartLimit;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\TerminalTokens;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../../Support/ReviewCopyHelpers.php';
require_once __DIR__ . '/../../../Support/DatasetCloneHelpers.php';

const COPY_ORIGIN = 'https://yak.example.test';

beforeEach(function (): void {
    reviewWorld($this);
    Queue::fake();
    config([
        'app.url' => COPY_ORIGIN,
        'yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0',
        'yak.ssh.internal_token' => 'secret-token',
        'yak.ssh.terminal_ws_url' => 'wss://yak.example.test/terminal/ws',
    ]);
    $this->copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
});

function askForCopyShell(User $person, string $side = 'head', string $origin = COPY_ORIGIN): TestResponse
{
    return test()->actingAs($person)->withHeader('Origin', $origin)->postJson('/reviews/acme/widgets/7/app/terminal-sessions', ['side' => $side]);
}

/** The page asks, the job makes the sandbox ready, and the page asks again. */
function copyShellToken(ReviewCopy $copy): string
{
    askForCopyShell($copy->person, $copy->review_side)->assertStatus(202);
    app()->call([new PrepareCopyShellJob($copy->id), 'handle']);

    return (string) askForCopyShell($copy->person, $copy->review_side)->assertOk()->json('token');
}

function redeemCopyShell(string $token, string $origin = COPY_ORIGIN): TestResponse
{
    $key = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32));

    return test()->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', ['token' => $token, 'public_key' => $key, 'origin' => $origin]);
}

function checkCopyShell(ReviewCopy $copy, User $person): TestResponse
{
    return test()->withToken('secret-token')->postJson('/internal/ssh/terminal/check', ['thread_id' => -$copy->id, 'user_id' => $person->id]);
}

function tellHost(string $question, ReviewCopy $copy): TestResponse
{
    return test()->withToken('secret-token')->postJson("/internal/ssh/{$question}", ['address' => SandboxSshAddress::for($copy)]);
}

test('the owner gets a shell as a user of their own, and the request waits for no sandbox', function (): void {
    askForCopyShell($this->person)->assertStatus(202)->assertExactJson(['state' => 'waiting', 'limit' => null, 'restoring' => false]);
    expect($this->ran)->toBe([]);
    Queue::assertPushed(PrepareCopyShellJob::class, 1);
    Queue::assertPushedOn('yak-one-shots', PrepareCopyShellJob::class);

    redeemCopyShell(copyShellToken($this->copy))->assertOk()->assertExactJson([
        'thread_id' => -$this->copy->id,
        'user_id' => $this->person->id,
        'user' => SandboxShellUser::nameFor($this->person),
        'address' => SandboxSshAddress::for($this->copy),
        'container' => $this->copy->container_name,
        'ttl' => 900,
    ]);
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.hadShell', true);
});

test('nobody else gets a shell in a copy, not even an admin', function (): void {
    $admin = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);

    foreach ([User::factory()->create(), $admin] as $other) {
        // The address names no person, so another person can only ever ask for a copy of their own.
        askForCopyShell($other)->assertStatus(409)->assertExactJson(['error' => 'copy_removed']);
        $token = app(TerminalTokens::class)->issue($other, $this->copy, COPY_ORIGIN);
        redeemCopyShell($token)->assertForbidden();
        checkCopyShell($this->copy, $other)->assertForbidden();
    }
});

test('a token works once and only from the page it was made for', function (): void {
    $token = copyShellToken($this->copy);
    redeemCopyShell($token)->assertOk();
    redeemCopyShell($token)->assertForbidden();

    $stolen = (string) askForCopyShell($this->person)->json('token');
    redeemCopyShell($stolen, 'https://evil.example.test')->assertForbidden();
    askForCopyShell($this->person, origin: 'https://evil.example.test')->assertForbidden()->assertExactJson(['error' => 'origin_not_allowed']);
});

test('a token for a copy opens no thread and a token for a thread opens no copy, also with the same number', function (): void {
    shellsReadyForNewThreads();
    $thread = Thread::factory()->create(['id' => $this->copy->id, 'owner_user_id' => $this->person->id, 'sandbox_state' => ThreadSandboxState::Running]);
    copyShellToken($this->copy);
    $ofCopy = fn (): string => app(TerminalTokens::class)->issue($this->person, $this->copy, COPY_ORIGIN);
    $ofThread = fn (): string => app(TerminalTokens::class)->issue($this->person, $thread, COPY_ORIGIN);

    redeemCopyShell($ofCopy())->assertJsonPath('thread_id', -$this->copy->id)->assertJsonPath('container', $this->copy->container_name);
    redeemCopyShell($ofThread())->assertJsonPath('thread_id', $thread->id)->assertJsonPath('address', SandboxSshAddress::for($thread));

    // With one of the two gone, its token does not fall back to the other.
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    redeemCopyShell($ofThread())->assertForbidden();
    $thread->forceFill(['status' => ThreadStatus::Open])->save();
    $this->copy->delete();
    redeemCopyShell($ofCopy())->assertForbidden();
    checkCopyShell($this->copy, $this->person)->assertForbidden();
});

test('a token without a type that Yak knows opens nothing', function (?string $type): void {
    $token = copyShellToken($this->copy);
    $key = 'ssh:terminal-token:' . hash('sha256', $token);
    Cache::put($key, [...Cache::get($key), 'type' => $type], 60);

    redeemCopyShell($token)->assertForbidden();
})->with([null, 'preview']);

test('an open shell ends when the person loses the repository or the copy goes away', function (Closure $change): void {
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    checkCopyShell($this->copy, $this->person)->assertOk();
    tellHost('activity', $this->copy)->assertOk();

    $change($this);

    checkCopyShell($this->copy, $this->person)->assertForbidden();
    tellHost('activity', $this->copy)->assertStatus(410);
    tellHost('wake', $this->copy)->assertOk()->assertJsonPath('state', 'no_sandbox');
})->with([
    'the repository is lost' => [function (object $test): void {
        app()->instance(RepositoryPeople::class, Mockery::mock(RepositoryPeople::class, fn ($mock) => $mock->shouldReceive('canSee')->andReturnFalse()));
        app()->forgetInstance(ReviewCopies::class);
    }],
    'the copy is on its way out' => [fn (object $test) => $test->copy->forceFill(['status' => DeploymentStatus::Destroying])->save()],
    'the copy is gone' => [fn (object $test) => $test->copy->delete()],
    'the pull request closed' => [function (object $test): void {
        $test->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
        $test->copy->putState(['code' => 'closed', 'awake' => 1]);
    }],
]);

test('a copy that is asleep ends its shells but keeps its address', function (): void {
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    app(ReviewCopies::class)->sleep($this->copy);

    checkCopyShell($this->copy, $this->person)->assertForbidden();
    tellHost('activity', $this->copy)->assertStatus(410);
    tellHost('wake', $this->copy)->assertJsonPath('state', 'waiting');

    askForCopyShell($this->person)->assertStatus(202);
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->action === 'wake');
});

test('a pull request that Yak does not run gives no shell', function (string $code, string $error): void {
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => $code]);

    askForCopyShell($this->person)->assertStatus(409)->assertExactJson(['error' => $error]);
    redeemCopyShell(app(TerminalTokens::class)->issue($this->person, $this->copy, COPY_ORIGIN))->assertForbidden();
    Queue::assertNothingPushed();
})->with([['closed', 'copy_closed'], ['refused', 'copy_refused'], ['no_recipe', 'no_sandbox']]);

test('no GitHub token and no Claude account reaches the sandbox when a shell opens', function (): void {
    $this->person->forceFill(['github_login' => 'sam'])->save();
    $sent = [];
    Process::fake(function (PendingProcess $process) use (&$sent) {
        $sent[] = (is_array($process->command) ? implode(' ', $process->command) : $process->command) . "\n" . $process->input;

        return Process::result('');
    });

    redeemCopyShell(copyShellToken($this->copy))->assertOk();

    $all = implode("\n", $sent);
    expect($all)->toContain('Changes in this copy are not saved to the pull request.')
        ->toContain('usermod -aG docker ' . SandboxShellUser::nameFor($this->person))
        ->not->toMatch('/gh[opsu]_|github_pat_|sk-ant|\.credentials\.json|CLAUDE_CODE|GH_TOKEN|GITHUB_TOKEN/');
    Queue::assertNotPushed(PlaceShellGitHubTokenJob::class);
});

test('a shell opens as soon as the sandbox runs, before the app in it is ready', function (): void {
    $this->copy->delete();
    $this->copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'status' => DeploymentStatus::Starting, 'review_state' => ['step' => 'copy']]);
    askForCopyShell($this->person)->assertStatus(202);
    Queue::assertNotPushed(PrepareCopyShellJob::class);

    // A copy that the previous release still builds does not say whether the checkout is over.
    $this->copy->putState(['step' => 'start']);
    askForCopyShell($this->person)->assertStatus(202);
    Queue::assertNotPushed(PrepareCopyShellJob::class);

    $this->copy->putState(['builds' => false]);
    redeemCopyShell(copyShellToken($this->copy->refresh()))->assertOk();
});

test('no shell opens while the build uses the GitHub token of Yak, and that token is out before the first key goes in', function (): void {
    $this->copy->delete();
    $this->copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'template_version' => 4]);
    $during = null;
    $after = null;
    $this->commandAnswers = [
        'git checkout --force' => function () use (&$during) {
            $during = $this->copy->fresh()->isSandboxUp();

            return Process::result('');
        },
        'incus list' => function () use (&$after) {
            $after ??= $this->copy->fresh()->isSandboxUp();

            return Process::result("{$this->copy->container_name},10.0.0.5 (eth0)");
        },
    ];

    runReviewCopyJob($this->copy, 'start');
    expect([$during, $after])->toBe([false, true]);

    $this->ran = [];
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    $at = fn (string $part): int => array_find_key($this->ran, fn (string $command): bool => str_contains($command, $part)) ?? -1;
    $firstKey = $at('keys.d');

    foreach (['gh-token', 'mcp-config.json', '.docker/config.json'] as $secret) {
        expect($at($secret))->toBeGreaterThanOrEqual(0)->toBeLessThan($firstKey);
    }
});

test('a sandbox that ran with the variables of the operator restarts once without them before a shell opens', function (): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
    $prepare = fn () => app()->call([new PrepareCopyShellJob($this->copy->id), 'handle']);
    askForCopyShell($this->person)->assertStatus(202);
    $prepare();
    $prepare();
    Queue::assertPushed(RunReviewCopyJob::class, 1);
    runReviewCopyJob($this->copy, 'variables');

    $at = fn (string $part): int => array_find_key($this->ran, fn (string $command): bool => str_contains($command, $part)) ?? -1;
    expect($at('environment.NPM_TOKEN'))->toBeGreaterThanOrEqual(0)->toBeLessThan($at("incus stop {$this->copy->container_name}"));
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->action === 'wake');
    askForCopyShell($this->person)->assertStatus(202);

    runReviewCopyJob($this->copy->refresh(), 'wake');
    $this->ran = [];
    // A second job can have been queued while the first one waited for its turn.
    runReviewCopyJob($this->copy, 'variables');
    expect($this->copy->status)->toBe(DeploymentStatus::Running);
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    expect(implode("\n", $this->ran))->not->toContain('incus stop');
});

test('a running copy keeps its place while it restarts for its first shell', function (): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN', 'yak.review_app.running_cap' => ReviewStartLimit::STARTS_AT_ONCE + 1]);
    ReviewCopy::factory()->count(ReviewStartLimit::STARTS_AT_ONCE)->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Starting]);
    $newcomer = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Pending]);

    runReviewCopyJob($this->copy, 'variables');
    ReviewCopy::query()->withoutGlobalScopes()->where('status', DeploymentStatus::Starting->value)->update(['status' => DeploymentStatus::Running->value]);
    expect($this->copy->refresh()->status)->toBe(DeploymentStatus::Pending)
        ->and(app(ReviewCopies::class)->takePlace($newcomer))->toBeFalse();

    ReviewCopy::query()->withoutGlobalScopes()->where('status', DeploymentStatus::Running->value)->update(['status' => DeploymentStatus::Starting->value]);
    runReviewCopyJob($this->copy, 'wake');
    expect($this->copy->refresh()->status)->toBe(DeploymentStatus::Running);

    // Only that one restart keeps the place: a later wake waits its turn.
    app(ReviewCopies::class)->sleep($this->copy);
    app(ReviewCopies::class)->wake($this->copy);
    runReviewCopyJob($this->copy, 'wake');
    expect($this->copy->refresh()->review_state['code'])->toBe('waiting');
});

test('a restart for the first shell that fails before it takes its place leaves a failed copy that a shell can open', function (): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
    runReviewCopyJob($this->copy, 'variables');
    (new RunReviewCopyJob($this->copy->id, 'wake'))->failed(new RuntimeException('The lock is busy.'));
    expect($this->copy->refresh()->status)->toBe(DeploymentStatus::Failed);

    runReviewCopyJob($this->copy, 'shell');

    expect($this->copy->refresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($this->copy->runsForShell())->toBeTrue();
});

test('a copy that failed while a case was chosen also gets its shell without the variables of the operator', function (): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => 'start_failed', 'awake' => 1, 'case' => ['set' => 1, 'key' => 'a', 'status' => 'setting', 'run' => 'run']]);

    app()->call([new PrepareCopyShellJob($this->copy->id), 'handle']);
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->action === 'variables');
    runReviewCopyJob($this->copy, 'variables');
    expect(implode("\n", $this->ran))->toContain("incus stop {$this->copy->container_name}")
        ->and($this->copy->status)->toBe(DeploymentStatus::Failed)
        ->and($this->copy->runsForShell())->toBeFalse();

    runReviewCopyJob($this->copy, 'shell');
    $this->ran = [];
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    expect(implode("\n", $this->ran))->not->toContain('incus stop');
});

test('a sandbox that is new since the restart was asked for loses the variables of the operator too', function (): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
    app()->call([new PrepareCopyShellJob($this->copy->id), 'handle']);
    $this->ran = [];
    $this->commandFailures = ['environment.NPM_TOKEN' => 'busy'];
    rescue(fn () => runReviewCopyJob($this->copy, 'variables'), report: false);
    expect($this->copy->refresh()->review_state['variables_out'] ?? null)->toBeNull()
        ->and(implode("\n", $this->ran))->not->toContain('incus stop');

    $this->commandFailures = [];
    $this->ran = [];
    runReviewCopyJob($this->copy, 'variables');
    $ran = implode("\n", $this->ran);
    expect(strpos($ran, 'environment.NPM_TOKEN'))->toBeInt()->toBeLessThan(strpos($ran, 'incus stop'));
});

test('a start or a case is not interrupted to take the variables of the operator out', function (DeploymentStatus $status, array $state): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
    $this->copy->delete();
    $this->copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'status' => $status, 'review_state' => $state]);

    app()->call([new PrepareCopyShellJob($this->copy->id), 'handle']);

    Queue::assertNotPushed(RunReviewCopyJob::class);
    expect(implode("\n", $this->ran))->not->toContain('incus stop');
    askForCopyShell($this->person)->assertStatus(202);
})->with([
    'a start' => [DeploymentStatus::Starting, ['step' => 'data']],
    'a case' => [DeploymentStatus::Running, ['case' => ['set' => 1, 'key' => 'a', 'status' => 'setting', 'run' => 'run']]],
]);

test('a sandbox that keeps the credentials of the build lets nobody in', function (): void {
    $this->commandFailures = ['gh-token' => 'read-only file system'];
    $prepare = fn () => app()->call([new PrepareCopyShellJob($this->copy->id), 'handle']);

    expect($prepare)->toThrow(RuntimeException::class);
    askForCopyShell($this->person)->assertStatus(202);
});

test('a sandbox that still boots is asked again later', function (): void {
    $this->commandFailures = ['true' => 'not running'];

    app()->call([new PrepareCopyShellJob($this->copy->id), 'handle']);

    askForCopyShell($this->person)->assertStatus(202);
});

test('a copy whose app failed gets its sandbox back for a shell, and the app stays failed', function (): void {
    $this->copy->forceFill(['status' => DeploymentStatus::Failed, 'failure_reason' => 'No answer on port 8000'])->save();
    $this->copy->putState(['code' => 'start_failed']);

    askForCopyShell($this->person)->assertStatus(202);
    askForCopyShell($this->person)->assertStatus(202);
    Queue::assertPushed(RunReviewCopyJob::class, 1);
    runReviewCopyJob($this->copy, 'shell');

    expect(implode("\n", $this->ran))->toContain("incus start {$this->copy->container_name}")
        ->and($this->copy->status)->toBe(DeploymentStatus::Failed);
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
});

test('a start that fails under an open shell leaves the sandbox and its place to that shell', function (bool $hasShell): void {
    $this->copy->delete();
    $this->copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'template_version' => 4]);
    // The shell opens while the start waits for the app.
    $this->commandAnswers = ['incus list' => function () use ($hasShell) {
        if ($hasShell) {
            redeemCopyShell(copyShellToken($this->copy->fresh()))->assertOk();
        }

        throw new RuntimeException('No answer on port 8000');
    }];

    runReviewCopyJob($this->copy, 'start');

    expect($this->copy->status)->toBe(DeploymentStatus::Failed)
        ->and($this->copy->runsForShell())->toBe($hasShell)
        ->and(str_contains(implode("\n", $this->ran), "incus stop {$this->copy->container_name}"))->toBe(! $hasShell);
    checkCopyShell($this->copy, $this->person)->assertStatus($hasShell ? 200 : 403);
})->with(['with a shell' => true, 'without a shell' => false]);

test('a shell of the deleted sandbox does not count for a restart that fails', function (): void {
    $this->copy->putState(['started_at' => now()->subHour()->getTimestamp()]);
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    $this->commandFailures = ['incus copy' => 'no space left'];

    app(ReviewCopies::class)->restart($this->copy);
    runReviewCopyJob($this->copy, 'restart');

    expect($this->copy->status)->toBe(DeploymentStatus::Failed)
        ->and($this->copy->runsForShell())->toBeFalse();
});

test('a failed copy of a repository that became public starts for a shell without its private data', function (): void {
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    dataCloneDataset($this->repository);
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => 'start_failed']);
    $incus = simulateIncus();
    app(DatasetClones::class)->attach($this->copy, $this->repository, $this->copy->container_name);
    expect($incus->disk)->not->toBeNull();

    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $incus->failOn = ['device remove'];
    runReviewCopyJob($this->copy, 'shell');
    expect(implode("\n", $incus->commands))->not->toContain('incus start')
        ->and($this->copy->runsForShell())->toBeFalse();

    $incus->failOn = [];
    runReviewCopyJob($this->copy, 'shell');
    expect($incus->commands)->toContain("incus start {$this->copy->container_name}")
        ->and($incus->disk)->toBeNull()
        ->and($this->copy->runsForShell())->toBeTrue();
});

test('a shell in a failed copy needs a free place like every running copy', function (): void {
    config(['yak.review_app.running_cap' => 1]);
    ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id]);
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => 'start_failed']);

    runReviewCopyJob($this->copy, 'shell');

    askForCopyShell($this->person)->assertStatus(202)->assertJsonPath('limit', 'review_places');
    expect(implode("\n", $this->ran))->not->toContain('incus start');
});

test('a shell in a failed copy does not wait for the starts of other copies', function (): void {
    ReviewCopy::factory()->count(ReviewStartLimit::STARTS_AT_ONCE)->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Starting]);
    config(['yak.review_app.running_cap' => ReviewStartLimit::STARTS_AT_ONCE + 1]);
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => 'too_slow']);

    runReviewCopyJob($this->copy, 'shell');

    expect($this->copy->runsForShell())->toBeTrue();
});

test('a failed copy that runs for a shell takes a place until nobody uses it', function (): void {
    config(['yak.review_app.running_cap' => 1]);
    $this->copy->forceFill(['status' => DeploymentStatus::Failed, 'last_accessed_at' => now()])->save();
    $this->copy->putState(['code' => 'start_failed']);
    runReviewCopyJob($this->copy, 'shell');
    $other = ReviewCopy::factory()->create(['repository_id' => $this->repository->id]);
    expect(app(ReviewCopies::class)->takePlace($other))->toBeFalse();

    $this->travel((int) config('yak.review_app.idle_minutes') + 1)->minutes();
    app(ReviewCopies::class)->sweep();
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $this->copy->id && $job->action === 'sleep');
    runReviewCopyJob($this->copy, 'sleep');

    expect($this->copy->status)->toBe(DeploymentStatus::Failed)
        ->and($this->copy->runsForShell())->toBeFalse()
        ->and(implode("\n", $this->ran))->toContain("incus stop {$this->copy->container_name}")
        ->and(app(ReviewCopies::class)->takePlace($other))->toBeTrue();
});

test('a copy without a sandbox says so', function (): void {
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => 'start_failed']);
    $this->commandFailures = ['incus start' => 'Error: Instance not found', 'incus info' => 'Error: Failed to fetch instance "deploy" in project "default": Instance not found'];

    runReviewCopyJob($this->copy, 'shell');

    askForCopyShell($this->person)->assertStatus(409)->assertExactJson(['error' => 'no_sandbox']);
});

test('a sandbox that did not start this time is tried again', function (): void {
    $this->copy->forceFill(['status' => DeploymentStatus::Failed])->save();
    $this->copy->putState(['code' => 'start_failed']);
    $this->commandFailures = ['incus start' => 'Error: the storage pool is busy'];
    runReviewCopyJob($this->copy, 'shell');
    expect($this->copy->runsForShell())->toBeFalse();

    $this->commandFailures = [];
    askForCopyShell($this->person)->assertStatus(202);
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->action === 'shell');
    runReviewCopyJob($this->copy, 'shell');
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
});

test('an open shell keeps the copy awake, and a copy without one goes to sleep', function (): void {
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    $this->travel(14)->minutes();
    tellHost('activity', $this->copy)->assertOk();
    $this->travel(14)->minutes();

    app(ReviewCopies::class)->sweep();
    Queue::assertNotPushed(RunReviewCopyJob::class);

    $this->travel(2)->minutes();
    app(ReviewCopies::class)->sweep();
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $this->copy->id && $job->action === 'sleep');
});

test('the host listens for copies beside the threads, on addresses that never meet', function (): void {
    $thread = Thread::factory()->paused()->create(['id' => $this->copy->id]);
    $gone = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'status' => DeploymentStatus::Destroyed]);

    $addresses = array_column($this->withToken('secret-token')->getJson('/internal/ssh/listeners')->assertOk()->json('listeners'), 'address');

    expect($addresses)->toContain(SandboxSshAddress::for($thread), SandboxSshAddress::for($this->copy))
        ->not->toContain(SandboxSshAddress::for($gone))
        ->and(array_unique($addresses))->toHaveCount(count($addresses))
        ->and(SandboxSshAddress::threadFor(SandboxSshAddress::for($this->copy)))->toBeNull()
        ->and(SandboxSshAddress::copyFor(SandboxSshAddress::for($thread)))->toBeNull();
    tellHost('wake', $this->copy)->assertJsonPath('state', 'ready')->assertJsonPath('container', $this->copy->container_name);
});

test('the key of a shell leaves the sandbox when its time is over', function (): void {
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    $this->ran = [];
    $this->artisan('yak:ssh-sweep')->assertSuccessful();
    expect($this->ran)->toBe([]);

    $this->travel(16)->minutes();
    $this->artisan('yak:ssh-sweep')->assertSuccessful();
    expect($this->ran)->toHaveCount(1);
});

test('the sweep forgets the keys of a sandbox that is gone, without an error', function (): void {
    Exceptions::fake();
    redeemCopyShell(copyShellToken($this->copy))->assertOk();
    $this->travel(16)->minutes();
    $this->commandAnswers = ['keys.d' => fn () => Process::result('', '', SandboxShellUser::NOT_READY)];

    $this->artisan('yak:ssh-sweep')->assertSuccessful();
    $this->ran = [];
    $this->artisan('yak:ssh-sweep')->assertSuccessful();

    Exceptions::assertNothingReported();
    expect($this->ran)->toBe([]);
});

test('the side is one of the two copies', function (): void {
    askForCopyShell($this->person, 'other')->assertUnprocessable();
    askForCopyShell($this->person, 'base')->assertStatus(409)->assertExactJson(['error' => 'copy_removed']);
});
