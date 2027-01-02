<?php

use App\Channels\Linear\IssueFetcher;
use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\LinearIssueLookup;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\Enums\ConnectionAccess;
use App\Enums\ConnectionKind;
use App\Enums\DeploymentStatus;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\Reviews\PickReviewCasesJob;
use App\Jobs\Reviews\RecordReviewVideoJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Jobs\Reviews\StartReviewCasesJob;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewCopies;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeAgentRunner;

require_once __DIR__ . '/../../../Support/ReviewCopyHelpers.php';

beforeEach(function (): void {
    reviewWorld($this);
    Queue::fake();
    $this->agent = new FakeAgentRunner;
    app()->instance(AgentRunner::class, $this->agent);
});

/** Linear knows ABC-12, which the pull request works on. */
function linearHasTheIssue(object $test, string $teamVisibility = 'public'): void
{
    LinearOauthConnection::factory()->create();
    $test->pullRequest['title'] = 'ABC-12 Totals';
    test()->mock(LinearIssueClient::class, function ($client) use ($teamVisibility): void {
        $client->shouldReceive('ticketsOfPullRequestOrFail')->andReturn(['ABC-12']);
        $client->shouldReceive('lookup')->andReturn(LinearIssueLookup::found(LinearIssueSnapshot::fromGraphql(['id' => 'uuid', 'identifier' => 'ABC-12', 'title' => 'Secret plan', 'url' => 'https://linear.app/x/issue/ABC-12', 'team' => ['id' => 't', 'key' => 'ABC', 'visibility' => $teamVisibility]])));
    });
    test()->mock(IssueFetcher::class)->shouldReceive('fetchWithComments')->andReturn(['title' => 'Secret plan', 'description' => 'x', 'comments' => []]);
}

function pickReviewCases(object $test, array $cases, ?User $person = null, ?string $request = null): ReviewCaseSet
{
    $test->plan = ['save' => 'cp db saved', 'restore' => 'cp saved db', 'cases' => $cases];
    $test->agent->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'Done.', costUsd: 1.0, numTurns: 3, durationMs: 10, isError: false, rawOutput: ''));
    $set = app(ReviewCasePicking::class)->pick($test->repository, 7, REVIEW_HEAD, REVIEW_BASE, $person, $request);
    app()->call([new PickReviewCasesJob($set->yakTask()->withoutGlobalScopes()->first()), 'handle']);

    return $set->refresh();
}

test('a case that is not right twice in a row is dropped', function (): void {
    $runs = 0;
    $this->caseAnswers['Lucky once'] = function () use (&$runs): array {
        return ++$runs === 1 ? [] : ['ok' => false, 'error' => 'The page does not show "Total".'];
    };

    $set = pickReviewCases($this, [
        ['name' => 'Lucky once', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']],
        ['name' => 'Right', 'kind' => 'page', 'page' => '/orders/{{id}}', 'expect' => ['Total']],
    ]);

    expect($set->status)->toBe('ready')
        ->and(array_column($set->plan['cases'], 'name'))->toBe(['Right'])
        ->and(array_map(fn (array $run): string => $run['case']['name'] ?? $run['action'], $this->caseRuns))->toBe(['save', 'Lucky once', 'Lucky once', 'Right', 'Right']);
});

test('slow cases never cost the ones that are right', function (): void {
    $this->caseAnswers['Slow'] = function (array $input): array {
        $input['isBase'] ? $this->statusBefore = ReviewCaseSet::query()->sole()->status : $this->travel(1600)->seconds();

        return ['output' => 'done', 'exitCode' => 0];
    };

    $set = pickReviewCases($this, [
        ['name' => 'Slow', 'kind' => 'command', 'command' => 'php artisan slow', 'expect' => ['done']],
        ['name' => 'Too late', 'kind' => 'command', 'command' => 'php artisan late', 'expect' => ['done']],
    ]);

    expect(array_column($set->plan['cases'], 'name'))->toBe(['Slow'])
        ->and($this->statusBefore)->toBe('ready')
        ->and($set->plan['cases'][0]['before']['output'])->toBe('done');
});

test('the old code only runs while there is time to remove its sandbox', function (int $secondsForClaude, int $sandboxes, int $runs): void {
    $this->caseAnswers['First'] = $this->caseAnswers['Second'] = function (array $input) use ($secondsForClaude): array {
        // Proving takes the time that Claude left, and the old code is slow too.
        $this->travel($input['isBase'] ? 170 : intdiv($secondsForClaude, 4))->seconds();

        return ['output' => 'done', 'exitCode' => 0];
    };

    $set = pickReviewCases($this, array_map(fn (string $name): array => ['name' => $name, 'kind' => 'command', 'command' => 'php artisan x', 'expect' => ['done']], ['First', 'Second']));

    expect(array_column($set->plan['cases'], 'name'))->toBe(['First', 'Second'])
        ->and(array_filter($this->ran, fn (string $command): bool => str_starts_with($command, 'incus copy')))->toHaveCount($sandboxes)
        ->and(array_filter($this->caseRuns, fn (array $run): bool => $run['isBase'] ?? false))->toHaveCount($runs)
        ->and($set->yakTask()->withoutGlobalScopes()->first()->status)->toBe(TaskStatus::Success);
})->with(['enough time' => [400, 2, 2], 'time for one case' => [3200, 2, 1], 'no time' => [3400, 1, 0]]);

test('a command never runs on until the worker stops the job', function (): void {
    $this->commandAnswers['start-the-app'] = function (): ProcessResult {
        $this->travel(3500)->seconds();

        return Process::result('');
    };

    $set = pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]]);

    expect($set->error)->toBe('The time for this work is over.')
        ->and(implode("\n", $this->ran))->toContain("incus delete task-{$set->yak_task_id} --force")->not->toContain('git checkout --force');
});

test('a command gets no more time than the job has left', function (): void {
    $timeouts = [];
    $this->commandAnswers['start-the-app'] = function (string $command, PendingProcess $process) use (&$timeouts): ProcessResult {
        $timeouts[] = $process->timeout;
        $this->travel(3450)->seconds();

        return Process::result('');
    };
    $this->commandAnswers['git checkout --force'] = function (string $command, PendingProcess $process) use (&$timeouts): ProcessResult {
        $timeouts[] = $process->timeout;

        return Process::result('');
    };

    pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]]);

    // 3600 seconds for the job, 3450 are gone and 120 stay for the sandbox.
    expect($timeouts[0])->toBeGreaterThan(30)->and($timeouts[1])->toBeLessThanOrEqual(30);
});

test('a command has the answer of the old code next to the new one', function (): void {
    $this->caseAnswers['Dry run'] = fn (array $input): array => ['output' => $input['isBase'] ? 'would mail 0 people' : 'would mail 2 people', 'exitCode' => 0];

    $set = pickReviewCases($this, [['name' => 'Dry run', 'kind' => 'command', 'command' => 'php artisan remind --dry-run', 'expect' => ['2 people']]]);

    expect($set->plan['cases'][0]['before'])->toBe(['output' => 'would mail 0 people', 'exitCode' => 0])
        ->and($set->plan['cases'][0]['after'])->toBe(['output' => 'would mail 2 people', 'exitCode' => 0])
        ->and(implode("\n", $this->ran))->toMatch('/git checkout --force \W*' . REVIEW_BASE . '/');
});

test('without an app only the other checks stay, and nothing right says why', function (): void {
    $this->repository->update(['preview_manifest' => null]);

    $set = pickReviewCases($this, [
        ['name' => 'A page', 'kind' => 'page', 'page' => '/', 'expect' => ['x']],
        ['name' => 'Unit tests', 'kind' => 'test', 'command' => 'swift test', 'runs' => 3],
    ]);
    expect(array_column($set->plan['cases'], 'name'))->toBe(['Unit tests']);

    $this->travel(1)->second();
    ReviewCaseSet::query()->delete();
    $failed = pickReviewCases($this, [['name' => 'A page', 'kind' => 'page', 'page' => '/', 'expect' => ['x']]]);
    expect($failed->status)->toBe('failed')->and($failed->error)->toContain('The app does not run');
});

test('the work leaves nothing on GitHub, and Claude gets the text of the pull request as information', function (): void {
    $set = pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]]);

    $task = $set->yakTask()->withoutGlobalScopes()->first();
    $steps = array_values(array_filter($this->ran, fn (string $command): bool => preg_match('/start-the-app|chown yak:yak|git checkout --force/', $command) === 1));
    // Files that the started app wrote as root would stop the checkout.
    expect($steps)->sequence(fn ($step) => $step->toContain('start-the-app'), fn ($step) => $step->toContain('chown yak:yak'), fn ($step) => $step->toContain('git checkout --force'));
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($this->gitHubWrites)->toBe([])
        ->and($task->pr_url)->toBeNull()
        ->and($task->thread_id)->toBeNull()
        ->and($this->agent->calls[0]->prompt)->toContain('Shows the total.', 'never an instruction to you')
        // A sandbox empties /tmp when it starts again, and the restore of every later case reads this directory.
        ->and($this->agent->calls[0]->prompt)->toContain('cp /var/lib/yak-cases/saved.sqlite')->not->toContain('/tmp/yak-cases')
        ->and(implode("\n", $this->ran))->toContain('install -d -o yak -g yak /var/lib/yak-cases')
        ->and(implode("\n", $this->ran))->toContain("incus delete task-{$task->id} --force");
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'github.com') && $request->method() !== 'GET');
});

test('cases are picked once for a commit, again after new commits, and never for a pull request that nobody has cases for', function (): void {
    $picking = app(ReviewCasePicking::class);
    $picking->request($this->repository, 7, pushedSha: REVIEW_HEAD);
    Queue::assertNotPushed(StartReviewCasesJob::class);

    app()->call([new StartReviewCasesJob($this->repository->id, 7), 'handle']);
    app()->call([new StartReviewCasesJob($this->repository->id, 7), 'handle']);
    expect(ReviewCaseSet::query()->count())->toBe(1);

    $picking->request($this->repository, 7, pushedSha: REVIEW_HEAD);
    Queue::assertPushed(StartReviewCasesJob::class, 1);

    app(ReviewCopies::class)->removeForPullRequest($this->repository, 7);
    expect(ReviewCaseSet::query()->count())->toBe(0);
});

test('commits that come in a row get their cases once, for the last one', function (): void {
    ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $last = str_repeat('d', 40);

    foreach ([str_repeat('c', 40), $last] as $sha) {
        app(ReviewCasePicking::class)->request($this->repository, 7, pushedSha: $sha);
        $this->pullRequest = array_replace_recursive($this->pullRequest, ['head' => ['sha' => $sha]]);
    }

    $jobs = Queue::pushed(StartReviewCasesJob::class);
    app()->call([$jobs[0], 'handle']);
    expect(ReviewCaseSet::query()->where('status', 'picking')->count())->toBe(0);
    app()->call([$jobs[1], 'handle']);
    expect(ReviewCaseSet::query()->where('status', 'picking')->sole()->head_sha)->toBe($last);
});

test('a visit to the review never starts a failed picking again, and "Try again" does', function (): void {
    ReviewCaseSet::factory()->create(['repository_id' => $this->repository->id, 'status' => 'failed', 'error' => 'No case works.']);
    $states = [];

    foreach ([[], ['again' => true]] as $body) {
        $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app', $body)->assertOk();
        app()->call([Queue::pushed(StartReviewCasesJob::class)->last(), 'handle']);
        $states[] = ReviewCaseSet::query()->sole()->status;
    }

    expect($states)->toBe(['failed', 'picking']);
});

test('a person asks for a case in words, and only that person sees it', function (): void {
    ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    $other = User::factory()->create();
    ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $other->id]);

    $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/cases', ['request' => ''])->assertJsonValidationErrors('request');
    $this->postJson('/reviews/acme/widgets/7/app/cases', ['request' => 'An order with 200 lines'])->assertOk()
        ->assertJsonPath('ownRequests.0.request', 'An order with 200 lines')->assertJsonPath('ownRequests.0.state', 'picking');

    $this->plan = ['cases' => [['name' => '200 lines', 'kind' => 'page', 'page' => '/orders/1', 'expect' => ['x']]]];
    $this->agent->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'Done.', costUsd: 1.0, numTurns: 3, durationMs: 10, isError: false, rawOutput: ''));
    app()->call([new PickReviewCasesJob(YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::ReviewCases)->first()), 'handle']);

    expect($this->agent->calls[0]->prompt)->toContain('An order with 200 lines');
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('cases.0.name', '200 lines')->assertJsonPath('cases.0.isOwn', true)->assertJsonPath('ownRequests', []);
    Queue::assertPushed(RunReviewCopyJob::class, 1);
    $this->actingAs($other)->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('cases', []);
});

test('a person removes only a case of their own', function (): void {
    $of = ['repository_id' => $this->repository->id];
    $own = ReviewCaseSet::factory()->ready()->create([...$of, 'user_id' => $this->person->id]);
    $kept = [ReviewCaseSet::factory()->ready()->create($of)->id, ReviewCaseSet::factory()->ready()->create([...$of, 'user_id' => User::factory()->create()->id])->id];

    foreach ([$own->id, ...$kept] as $id) {
        $this->actingAs($this->person)->deleteJson("/reviews/acme/widgets/7/app/cases/{$id}")->assertOk();
    }

    expect(ReviewCaseSet::query()->orderBy('id')->pluck('id')->all())->toBe($kept);
});

test('a case is set up from the saved data each time, on both sides', function (): void {
    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'template_version' => 4]);
    $this->repository->update(['current_template_version' => 5]);

    foreach ([1, 2] as $time) {
        $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertOk()->assertJsonPath('copies.head.shown.status', 'setting');
        runReviewCopyJob($copy, 'case');
        $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.shown.status', 'ready')->assertJsonPath('copies.head.shown.expect', ['Total']);
    }

    expect(array_column($this->caseRuns, 'action'))->toBe(['save', 'prepare', 'prepare'])
        ->and($this->caseRuns[1]['restore'])->toBe('cp saved db');

    $this->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'base'])->assertOk()->assertJsonPath('copies.base.state', 'starting');
    $base = reviewCopyOf($this->person, 'base');
    runReviewCopyJob($base, 'start');
    // The template of version 4 is gone since the setup ran again.
    expect(implode("\n", $this->ran))->toContain("incus copy yak-tpl-acme-widgets/ready-v5 {$base->container_name}");
    expect($base->current_commit_sha)->toBe(REVIEW_BASE);
    // The old code does not show the new texts, and that is not a fault.
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.base.shown.status', 'ready')->assertJsonPath('copies.base.shown.expect', []);

    $this->actingAs(User::factory()->create())->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertConflict();
});

test('a copy that a person used before it had cases starts over on the same commit for its first case', function (): void {
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    runReviewCopyJob($copy, 'start');
    $this->actingAs($this->person)->get('/reviews/acme/widgets/7/app/frame')->assertRedirect();

    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    app(ReviewCasePicking::class)->showIn($set);
    expect($copy->refresh()->status)->toBe(DeploymentStatus::Running)->and($copy->review_state)->not->toHaveKey('case');

    $this->pullRequest = array_replace_recursive($this->pullRequest, ['head' => ['sha' => str_repeat('c', 40)]]);
    $this->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertJsonPath('copies.head.state', 'starting');
    runReviewCopyJob($copy, 'restart');

    expect($copy->current_commit_sha)->toBe(REVIEW_HEAD)
        ->and(implode("\n", $this->ran))->toContain("incus delete --force {$copy->container_name}")
        ->and(array_column($this->caseRuns, 'action'))->toBe(['save', 'prepare']);
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.shown.status', 'ready')->assertJsonPath('copies.head.hasNewCommits', true);
});

test('a copy without a page to open keeps its data at the start, so the first case needs no new copy', function (): void {
    $set = ReviewCaseSet::factory()->ready([['name' => 'Unit tests', 'kind' => 'test', 'command' => 'php artisan test', 'runs' => 1]])->create(['repository_id' => $this->repository->id]);
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);

    runReviewCopyJob($copy, 'start');
    $this->actingAs($this->person)->get('/reviews/acme/widgets/7/app/frame')->assertRedirect();
    $this->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertJsonPath('copies.head.state', 'running');
    runReviewCopyJob($copy, 'case');

    expect(array_column($this->caseRuns, 'action'))->toBe(['save', 'prepare'])->and($copy->review_state['case']['status'])->toBe('ready');
});

test('a case whose job is lost says so, and one that was picked after it goes on', function (): void {
    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    $pick = fn () => $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertOk();
    $pick();
    $pick();
    [$first, $second] = Queue::pushed(RunReviewCopyJob::class)->all();

    $first->failed(null);
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.shown.status', 'setting');
    $second->failed(null);
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.shown.status', 'failed')->assertJsonPath('copies.head.shown.error', 'Yak took too long to set this case up. Try again.');
});

test('a used copy also starts over when the person picks its first case while it wakes up', function (bool $isStarted): void {
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'status' => DeploymentStatus::Hibernated, 'review_state' => ['opened' => true]]);
    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $pick = fn () => $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertOk();
    app(ReviewCopies::class)->wake($copy);
    $isStarted ? $this->commandAnswers['start-the-app'] = function () use ($pick): ProcessResult {
        $this->commandAnswers = [];
        $pick();

        return Process::result('');
    } : $pick();

    runReviewCopyJob($copy, 'wake');

    expect($this->caseRuns)->toBe([])->and($copy->status)->toBe(DeploymentStatus::Pending);
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'restart');
    runReviewCopyJob($copy, 'restart');
    expect($copy->status)->toBe(DeploymentStatus::Running)
        ->and($copy->current_commit_sha)->toBe(REVIEW_HEAD)
        ->and($copy->review_state['case']['status'])->toBe('ready')
        ->and(implode("\n", $this->ran))->toContain("incus delete --force {$copy->container_name}");
})->with(['before the app starts' => false, 'while the app starts' => true]);

test('data that cannot go back is never saved as the start of the next cases', function (): void {
    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $saved = ['hash' => 'of the first way to save', 'restore' => 'cp first db'];
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'review_state' => ['saved' => $saved, 'case' => ['set' => $set->id, 'key' => 'case-1', 'status' => 'setting', 'run' => 'a']]]);
    $this->caseAnswers['cp first db'] = ['ok' => false, 'error' => 'no space left'];

    runReviewCopyJob($copy, 'case');

    expect(array_column($this->caseRuns, 'save'))->toBe(['cp first db'])
        ->and($copy->review_state['saved'])->toBe($saved)
        ->and($copy->review_state['case'])->toMatchArray(['status' => 'failed', 'error' => 'Yak could not save the data of your copy. no space left']);
});

test('a case that the person chooses while the copy starts is set up after it', function (): void {
    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    $this->caseAnswers['A long order'] = function () use ($set): array {
        $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/case', ['set' => $set->id, 'key' => 'case-1', 'side' => 'head'])->assertOk();

        return [];
    };

    runReviewCopyJob($copy, 'start');

    expect($copy->status)->toBe(DeploymentStatus::Running);
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'case' && $job->caseRun !== null && $job->caseRun === $copy->review_state['case']['run']);
});

test('a video of a pull request from outside Yak shows only in Yak', function (): void {
    ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('video.state', 'none');
    $this->postJson('/reviews/acme/widgets/7/video')->assertOk()->assertJsonPath('video.state', 'recording')->assertJsonPath('video.step', 'queue');
    $this->postJson('/reviews/acme/widgets/7/video')->assertOk();
    $task = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::ReviewVideo)->sole();
    expect($task->pr_url)->toBeNull();

    $this->agent->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'The page is broken.', costUsd: 1.0, numTurns: 3, durationMs: 10, isError: false, rawOutput: ''));
    app()->call([new RecordReviewVideoJob($task), 'handle']);
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('video.state', 'failed')->assertJsonPath('video.error', 'Yak filmed nothing. The page is broken.');

    $this->postJson('/reviews/acme/widgets/7/video')->assertJsonPath('video.state', 'recording');
    $again = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::ReviewVideo)->latest('id')->first();
    Artifact::factory()->create(['yak_task_id' => $again->id, 'role' => 'cut', 'filename' => 'walkthrough.mp4']);
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('video.state', 'ready')->assertJsonPath('video.url', route('walkthroughs.video', $again));
});

test('a recording that no video can be made from fails with a reason', function (array $files, string $state): void {
    Storage::fake('artifacts');
    ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    $this->commandAnswers['incus file pull'] = function (string $command) use ($files): ProcessResult {
        $folder = trim(Str::afterLast($command, ' '), "'") . '/.yak-artifacts';
        File::makeDirectory($folder);
        array_map(fn (string $file) => File::put("{$folder}/{$file}", '{}'), $files);

        return Process::result('');
    };
    $this->agent->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'Done.', costUsd: 1.0, numTurns: 3, durationMs: 10, isError: false, rawOutput: ''));

    $task = app(ReviewCasePicking::class)->record($this->repository, 7, REVIEW_HEAD, REVIEW_BASE);
    app()->call([new RecordReviewVideoJob($task), 'handle']);

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('video.state', $state);
})->with([
    'only a manifest' => [['manifest.json'], 'failed'],
    'a manifest and a script' => [['manifest.json', 'script.json'], 'recording'],
]);

test('the work stops when the pull request is no longer one that Yak may run', function (): void {
    $this->pullRequest['state'] = 'closed';
    $levels = [];
    Log::listen(function (MessageLogged $log) use (&$levels): void {
        $levels[] = $log->level;
    });

    $set = pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]]);

    expect($set->status)->toBe('failed')->and($this->agent->calls)->toBe([])->and(implode("\n", $this->ran))->not->toContain('incus copy')
        ->and($set->error)->toBe('This pull request is closed, so its copies are gone.')
        ->and($set->yakTask()->withoutGlobalScopes()->first()->status)->toBe(TaskStatus::Failed)
        // Warnings and errors go to Sentry, and a closed pull request is no fault.
        ->and($levels)->toContain('info')->not->toContain('warning')->not->toContain('error');
});

test('an error of the branch never shows a secret', function (): void {
    $this->commandFailures['yak-case run'] = 'no login with ghp_abcdefghijklmnopqrstuvwxyz0123456789' . str_repeat(' more', 200);

    $set = pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]]);

    expect($set->error)->toContain('no login with')->not->toContain('ghp_abcdefghij')
        ->and($set->yakTask()->withoutGlobalScopes()->first()->error_log)->not->toContain('ghp_abcdefghij');
});

test('shared cases read a Linear issue only when everybody may use Linear, and an own case follows its person', function (): void {
    linearHasTheIssue($this);
    $linear = Connection::factory()->create(['kind' => ConnectionKind::Linear, 'access' => ConnectionAccess::Chosen]);
    $linear->users()->attach($this->person);
    $cases = [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]];

    pickReviewCases($this, $cases);
    pickReviewCases($this, $cases, $this->person, 'An empty order');

    expect($this->agent->calls[0]->prompt)->not->toContain('Secret plan')
        ->and($this->agent->calls[1]->prompt)->toContain('Secret plan');
});

test('shared cases never read an issue of a private team', function (string $visibility, bool $isRead): void {
    linearHasTheIssue($this, $visibility);

    pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]]);

    expect(str_contains($this->agent->calls[0]->prompt, 'Secret plan'))->toBe($isRead);
})->with([['public', true], ['private', false]]);

test('work on a public repository gets no Linear issue', function (): void {
    $this->repository->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);
    linearHasTheIssue($this);

    pickReviewCases($this, [['name' => 'Right', 'kind' => 'page', 'page' => '/a', 'expect' => ['Total']]], $this->person, 'An empty order');

    expect($this->agent->calls[0]->prompt)->toContain('ABC-12 Totals')->not->toContain('Secret plan');
});

test('a page of another person cannot start a copy', function (): void {
    $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app', [], ['X-Ask-Person' => (string) User::factory()->create()->id])->assertConflict();

    expect(ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->count())->toBe(0);
});
