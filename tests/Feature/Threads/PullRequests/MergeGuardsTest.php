<?php

use App\Channels\GitHub\AppService;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\CleanMergeCheck;
use App\Services\Threads\PullRequests\HeldWork;
use App\Services\Threads\PullRequests\OptionalCheckFailures;
use App\Services\Threads\PullRequests\PullRequestMerger;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    freezeTestClock();
    Queue::fake();
});

/** A thread with two pull requests that are clean to merge, #8 to be merged before #7. */
function mergeGuardWorld(array $first = [], array $second = []): array
{
    $person = User::factory()->withGitHub()->create(['github_access_token' => 'gho_person']);
    $thread = Thread::factory()->create(['owner_user_id' => $person->id]);
    $clean = ['pull_request_head_sha' => 'abc123', 'pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing'];
    $seven = ThreadRepository::factory()->for($thread)->withPullRequest(7)->create(['repo' => 'acme/api', 'merge_position' => 2, ...$clean, ...$first]);
    $eight = ThreadRepository::factory()->for($thread)->withPullRequest(8)->create(['repo' => 'acme/web', 'merge_position' => 1, ...$clean, 'pull_request_head_sha' => 'def456', ...$second]);

    return ['user' => $person, 'thread' => $thread, 'seven' => $seven, 'eight' => $eight];
}

it('gives the head of every open pull request when all are clean', function (array $first, array $heads) {
    $world = mergeGuardWorld($first);

    $result = app(CleanMergeCheck::class)->headShasOrRefuse($world['thread'], $world['user']);

    expect($result)->toBe([$world['eight']->id => 'def456'] + ($heads === [] ? [] : [$world['seven']->id => $heads[0]]));
})->with([
    'both clean' => [[], ['abc123']],
    'only an optional check fails' => [['ci_status' => 'failing', 'pull_request_mergeable_state' => 'unstable', 'base_has_required_checks' => true], ['abc123']],
    'a merged one is left out' => [['pull_request_state' => 'merged', 'pull_request_is_draft' => true], []],
]);

it('refuses the merge of all when one pull request is not clean', function (array $first) {
    $world = mergeGuardWorld($first);

    expect(fn () => app(CleanMergeCheck::class)->headShasOrRefuse($world['thread'], $world['user']))
        ->toThrow(ThreadActionRefused::class, 'Pull request #7 is not ready to merge. Open the thread to see why.');
})->with([
    'draft' => [['pull_request_is_draft' => true]],
    'head unknown' => [['pull_request_head_sha' => null]],
    'conflicts' => [['pull_request_mergeable_state' => 'dirty']],
    'blocked' => [['pull_request_mergeable_state' => 'blocked']],
    'state unknown' => [['pull_request_mergeable_state' => null]],
    'failing where no check is required' => [['ci_status' => 'failing', 'pull_request_mergeable_state' => 'unstable']],
    'failing although the state says clean' => [['ci_status' => 'failing', 'base_has_required_checks' => true]],
    'checks run' => [['ci_status' => 'running']],
]);

it('refuses the merge of all without a GitHub account or an open pull request', function (bool $hasToken, string $message) {
    $world = mergeGuardWorld(['pull_request_state' => 'merged'], ['pull_request_state' => 'closed']);
    $person = $hasToken ? $world['user'] : User::factory()->create();

    expect(fn () => app(CleanMergeCheck::class)->headShasOrRefuse($world['thread'], $person))->toThrow(ThreadActionRefused::class, $message);
})->with([
    [false, 'Connect your GitHub account to merge as yourself.'],
    [true, 'There is no open pull request to merge.'],
]);

it('counts failing checks as optional only when GitHub names the required ones and all of those passed', function (array $checks, array $required, ?string $base, bool $expected, bool $doesThrow = false, int $installationId = 1) {
    config(['yak.channels.github.installation_id' => $installationId]);
    $repository = Repository::factory()->make(['slug' => 'acme/api', 'default_branch' => 'main']);
    $github = Mockery::mock(AppService::class);
    $isAsked = $installationId !== 0 && in_array('failing', array_column($checks, 1), true);
    $read = $github->shouldReceive('getPullRequest')->times($isAsked && $base !== null ? 1 : 0);
    $base === 'unreadable' ? $read->andThrow(new RuntimeException('down')) : $read->andReturn($base === 'unnamed' ? [] : ['base' => ['ref' => $base]]);
    $expectation = $github->shouldReceive('requiredStatusChecks')->times($isAsked && ($base === null || $base === 'main') ? 1 : 0);
    $doesThrow ? $expectation->andThrow(new RuntimeException('down')) : $expectation->andReturn(['present' => $required[0], 'names' => $required[1]]);

    $result = (new OptionalCheckFailures($github))->areAllOptional($repository, array_map(fn (array $check): array => ['name' => $check[0], 'state' => $check[1]], $checks), $base === null ? null : 7);

    expect($result)->toBe($expected);
})->with(function () {
    $optional = [['tests', 'passing'], ['lint', 'failing']];

    return [
        'optional, before a pull request opens' => [$optional, [true, ['tests']], null, true],
        'optional, into the default branch' => [$optional, [true, ['tests']], 'main', true],
        'another base' => [$optional, [true, ['tests']], 'release', false],
        'a base GitHub does not name' => [$optional, [true, ['tests']], 'unnamed', false],
        'the pull request cannot be read' => [$optional, [true, ['tests']], 'unreadable', false],
        'GitHub fails' => [$optional, [true, ['tests']], null, false, true],
        'nothing required' => [$optional, [false, ['tests']], null, false],
        'required without names' => [$optional, [true, []], null, false],
        'a required one fails' => [$optional, [true, ['lint']], null, false],
        'a required one is not among the runs' => [$optional, [true, ['tests', 'deploy']], null, false],
        'a required one still runs' => [[['tests', 'running'], ['lint', 'failing']], [true, ['tests']], null, false],
        'two runs share the name of a required one' => [[['tests', 'passing'], ['tests', 'failing']], [true, ['tests']], null, false],
        'nothing fails' => [[['tests', 'passing']], [true, ['tests']], null, false],
        'no installation' => [$optional, [true, ['tests']], null, false, false, 0],
    ];
});

it('lists the open threads of a private family whose commits wait for the owner', function () {
    $held = ['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE];
    $root = Thread::factory()->private()->create($held);
    $child = Thread::factory()->child($root)->create($held);
    Thread::factory()->child($root)->create([...$held, 'status' => ThreadStatus::Closed]);
    Thread::factory()->child($root)->create([...$held, 'publish_acknowledged_at' => now()]);
    Thread::factory()->child($root)->create(['unpushed_commits_error' => 'push failed']);
    Thread::factory()->child($root)->create();
    Thread::factory()->private()->create($held);
    $waiting = fn (Thread $thread): array => app(HeldWork::class)->waitingFor($thread)->pluck('id')->all();

    expect($waiting($root))->toBe([$root->id, $child->id])
        ->and($waiting($child))->toBe([$child->id]);

    $root->update(['publish_acknowledged_at' => now()]);

    expect($waiting($root->fresh()))->toBe([])->and($waiting($child->fresh()))->toBe([]);
});

it('holds no work back for a team thread', function () {
    $thread = Thread::factory()->create(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);

    expect(app(HeldWork::class)->waitingFor($thread))->toHaveCount(0);
});

it('gives a page the cached merge settings and never asks GitHub from it', function () {
    $thread = Thread::factory()->create();

    expect(RepositoryMergeSettings::forPage('acme/api', $thread))->toBeNull();
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
    Http::assertNothingSent();

    RemoteRead::put('merge-settings:acme/api', ['squash' => false]);

    expect(RepositoryMergeSettings::forPage('acme/api', $thread))->toBe(['squash' => false]);
});

it('reads the merge settings from GitHub once, with GitHub\'s defaults', function (array $answer, array $settings) {
    Http::fake(['api.github.com/repos/acme/api' => Http::response($answer)]);
    app()->instance(AppService::class, Mockery::mock(AppService::class)->shouldReceive('installationClient')->andReturnUsing(fn () => Http::acceptJson())->getMock());

    expect(app(RepositoryMergeSettings::class)->forJob('acme/api'))->toBe($settings)
        ->and(app(RepositoryMergeSettings::class)->forJob('acme/api'))->toBe($settings);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/api');
})->with([
    'nothing said' => [[], ['squash' => true, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false]],
    'all said' => [['allow_squash_merge' => false, 'allow_merge_commit' => true, 'allow_rebase_merge' => false, 'delete_branch_on_merge' => true], ['squash' => false, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]],
    'only rebase off' => [['allow_rebase_merge' => false], ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => false]],
]);

it('knows no merge settings when GitHub cannot say, and stores nothing', function () {
    Http::fake(['api.github.com/repos/acme/api' => Http::response([], 500)]);
    app()->instance(AppService::class, Mockery::mock(AppService::class)->shouldReceive('installationClient')->andReturnUsing(fn () => Http::acceptJson())->getMock());

    expect(app(RepositoryMergeSettings::class)->forJob('acme/api'))->toBeNull()
        ->and(RemoteRead::lastGood('merge-settings:acme/api'))->toBeNull();
});

/** @param  list<string>  $outcomes  one for each pull request that the job is to try */
function mergeGuardMerger(array $outcomes, array &$calls, array &$progress = []): void
{
    $merger = Mockery::mock(PullRequestMerger::class);
    $merger->shouldReceive('attempt')->times(count($outcomes))->andReturnUsing(function (User $user, ThreadRepository $row, string $sha, ?string $method, bool $bypass, bool $force = false, ?bool $keepsOpen = null) use (&$calls, &$progress, $outcomes): array {
        $progress[] = ActionRun::query()->sole()->message;
        $calls[] = [$row->pull_request_number, $sha, $method, $bypass, $force, $keepsOpen];

        return ['outcome' => $outcomes[count($calls) - 1], 'method' => 'squash', 'branchDeleted' => true, 'closesThread' => count($calls) === 2];
    });
    app()->instance(PullRequestMerger::class, $merger);
}

it('merges one pull request as asked and ends the run with what the merger said', function (?bool $keepsOpen) {
    $world = mergeGuardWorld();
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['seven']->id), $world['user']);
    $calls = [];
    $progress = [];
    mergeGuardMerger(['blocked'], $calls, $progress);
    $job = new MergePullRequestJob($run->id, $world['user']->id, $world['seven']->id, 'abc123', 'rebase', true, true, $keepsOpen);
    $job->handle();

    expect($run->kind)->toBe("pull-request.merge:{$world['seven']->id}")
        ->and($calls)->toBe([[7, 'abc123', 'rebase', true, true, $keepsOpen]])
        ->and($progress)->toBe(['Asking GitHub'])
        ->and($run->refresh())->status->toBe('done')->and($run->result['outcome'])->toBe('blocked');
})->with([true, null]);

it('reads no thread choice from a job that an older release queued', function (string $job) {
    expect((new ReflectionClass($job))->newInstanceWithoutConstructor()->keepsOpen)->toBeNull();
})->with([MergePullRequestJob::class, MergeAllPullRequestsJob::class]);

it('merges all in the stored order, without bypass, and stops at the first that does not merge', function (array $outcomes, string $outcome, ?int $stoppedAt) {
    $world = mergeGuardWorld();
    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);
    $calls = [];
    $progress = [];
    mergeGuardMerger($outcomes, $calls, $progress);

    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['seven']->id => 'abc123', $world['eight']->id => 'def456'], 'merge', false))->handle();

    expect($calls)->toBe(array_slice([[8, 'def456', 'merge', false, false, false], [7, 'abc123', 'merge', false, false, false]], 0, count($outcomes)));
    expect($progress)->toBe(array_slice(['Merging #8', 'Merging #7'], 0, count($outcomes)));
    $result = $run->refresh()->result;
    $done = [
        ['rowId' => $world['eight']->id, 'number' => 8, 'repo' => 'acme/web', 'method' => 'squash', 'branchDeleted' => true],
        ['rowId' => $world['seven']->id, 'number' => 7, 'repo' => 'acme/api', 'method' => 'squash', 'branchDeleted' => true],
    ];
    expect($result['outcome'])->toBe($outcome)
        ->and($result['merged'])->toEqual(array_slice($done, 0, count(array_keys($outcomes, 'merged', true))))
        ->and($result['stoppedAt']['number'] ?? null)->toBe($stoppedAt)
        ->and($result['closesThread'] ?? null)->toBe($outcome === 'merged' ? true : null);
})->with([
    'all merge' => [['merged', 'merged'], 'merged', null],
    'the first is blocked' => [['blocked'], 'stopped', 8],
    'the second moved' => [['merged', 'head_moved'], 'stopped', 7],
    'the token is gone' => [['needs_token'], 'needs_token', 8],
]);

it('merges only open pull requests that the person saw', function () {
    $world = mergeGuardWorld(second: ['pull_request_state' => 'merged']);
    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);
    $calls = [];
    mergeGuardMerger([], $calls);

    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['eight']->id => 'def456'], null))->handle();

    expect($run->refresh()->result)->toEqual(['outcome' => 'merged', 'merged' => [], 'stoppedAt' => null, 'closesThread' => false]);
});

it('ends a run as failed when the merge breaks', function (string $job, string $message) {
    $world = mergeGuardWorld();
    $run = ActionRuns::start($world['thread'], 'merge', $world['user']);
    app()->instance(PullRequestMerger::class, Mockery::mock(PullRequestMerger::class)->shouldReceive('attempt')->andThrow(new RuntimeException('broken'))->getMock());

    $job === MergePullRequestJob::class
        ? (new MergePullRequestJob($run->id, $world['user']->id, $world['seven']->id, 'abc123', null, false))->handle()
        : (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['seven']->id => 'abc123'], null))->handle();

    expect($run->refresh())->status->toBe('failed')->message->toBe($message);
})->with([
    [MergePullRequestJob::class, 'Yak could not merge the pull request. Try again in a moment.'],
    [MergeAllPullRequestsJob::class, 'Yak could not merge the pull requests. Try again in a moment.'],
]);
