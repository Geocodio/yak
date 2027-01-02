<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

/** An override replaces the answer with the same pattern. */
function appDecisionGitHub(array $overrides = [], string $role = 'write'): void
{
    Http::fake($overrides + gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'test-person']),
        'api.github.com/user/777' => Http::response(['login' => 'second-person']),
        'api.github.com/repos/example/api/collaborators/*/permission' => Http::response(['role_name' => $role]),
        'api.github.com/repos/example/api/pulls?*' => Http::response([]),
        'api.github.com/repos/example/api/pulls' => Http::response(['number' => 41, 'html_url' => 'https://github.com/example/api/pull/41']),
        'api.github.com/repos/example/api/issues/*/labels' => Http::response([]),
        'api.github.com/repos/example/api/issues/*/assignees' => Http::response([], 201),
        'api.github.com/repos/example/api/assignees/*' => Http::response([], 204),
        'api.github.com/repos/example/api/compare/*' => Http::response(['files' => [['filename' => 'app/Upload.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => '@@']], 'commits' => []]),
        'api.github.com/repos/example/api/pulls/41' => Http::response(['number' => 41, 'html_url' => 'https://github.com/example/api/pull/41']),
        'api.github.com/app' => Http::response(['slug' => 'yak']),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewDecision' => null, 'baseRef' => null]]]]),
        'api.github.com/repos/example/api/pulls/*/requested_reviewers' => Http::response([]),
        'api.github.com/repos/example/api/git/refs/*' => Http::response([], 204),
    ]);
}

function appDecisionRun(string $kind): ActionRun
{
    return ActionRun::query()->where('kind', 'like', "{$kind}:%")->latest('id')->firstOrFail();
}

function appDecide(string $decision, array $body = [], ?array $headers = null): void
{
    test()->postJson(appTaskPath(test()->task, "/co-owner/{$decision}"), $body, $headers ?? test()->headers)->assertStatus(202);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class, RunFollowUpJob::class]);
    $this->repository = Repository::factory()->create(['slug' => 'example-api', 'github_full_name' => 'example/api', 'default_branch' => 'main']);
    $this->user = User::factory()->withGitHub()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
    $this->task = YakTask::factory()->awaitingCoOwner()->create([
        'public_id' => 'k3m9p2qa', 'repo' => 'example-api', 'branch_name' => 'yak/retry-uploads', 'source' => 'slack',
        'description' => 'Retry failed uploads', 'started_by_user_id' => $this->user->id, 'thread_id' => null,
    ]);
    $this->coOwnerRequest = CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id]);
});

it('queues each decision once and calls nobody in the request', function () {
    Queue::fake();
    $body = ['feedback' => 'Please keep the old webhook path.'];

    foreach (['approve', 'request-changes', 'reject', 'withdraw'] as $decision) {
        $path = appTaskPath($this->task, "/co-owner/{$decision}");
        $first = $this->postJson($path, $body, $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued')->assertJsonPath('run.status', 'pending');
        expect($first->json('run.kind'))->toStartWith("co-owner.{$decision}:u");
        $this->postJson($path, $body, $this->headers)->assertJsonPath('run.id', $first->json('run.id'));
    }

    Queue::assertPushed(ApplyThreadCoOwnerDecisionJob::class, 4);
    expect($this->coOwnerRequest->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});

it('approves a held change in the background, once, and fails the run of a later decision', function () {
    appDecisionGitHub();
    $first = $this->postJson(appTaskPath($this->task, '/co-owner/approve'), [], $this->headers)->assertStatus(202);
    ContractFixture::assertMatches('app', 'task-co-owner-approve', $first->json(), ['run.id', 'run.kind', 'run.startedAt', 'run.finishedAt']);
    expect(appDecisionRun('co-owner.approve'))->status->toBe('done');
    appDecide('approve');

    expect($this->coOwnerRequest->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($this->task->fresh()->pr_url)->toBe('https://github.com/example/api/pull/41');
    expect(Http::recorded(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls')))->toHaveCount(1);

    $second = User::factory()->withGitHub(777, 'second-person')->create(['name' => 'Second person']);
    appDecide('approve', headers: phoneHeadersFor($second));
    expect(appDecisionRun('co-owner.approve'))->status->toBe('failed')->message->toBe('Someone already decided this request.')
        ->and(appDecisionRun('co-owner.approve')->result['reason'])->toBe('already_resolved');

    appDecide('reject');
    expect(appDecisionRun('co-owner.reject')->result['reason'])->toBe('already_resolved')
        ->and($this->coOwnerRequest->fresh()->status)->toBe(CoOwnerRequestStatus::Approved);
});

it('requests changes, rejects and withdraws', function (string $decision, string $status, array $body) {
    appDecisionGitHub();
    $first = $this->postJson(appTaskPath($this->task, "/co-owner/{$decision}"), $body, $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
    ContractFixture::assertMatches('app', "task-co-owner-{$decision}", $first->json(), ['run.id', 'run.kind', 'run.startedAt', 'run.finishedAt']);
    expect(appDecisionRun("co-owner.{$decision}"))->status->toBe('done');
    appDecide($decision, $body);

    expect($this->coOwnerRequest->fresh()->status->value)->toBe($status)
        ->and(YakTask::where('parent_task_id', $this->task->id)->count())->toBe($decision === 'request-changes' ? 1 : 0);
})->with([
    'request changes' => ['request-changes', 'changes_requested', ['feedback' => 'Please keep the old webhook path.']],
    'reject' => ['reject', 'rejected', []],
    'withdraw' => ['withdraw', 'withdrawn', []],
]);

// When GitHub cannot be reached the approval stands, so that the next try opens the pull request.
it('puts every refusal in the run with its reason', function (string $case, string $reason) {
    $decision = 'approve';
    $pulls = 'api.github.com/repos/example/api/pulls';
    $overrides = match ($case) {
        'access check error' => ['api.github.com/user/4242' => Http::response([], 500)],
        'github refusal' => [$pulls => Http::response(['message' => 'secret Validation Failed'], 422)],
        'runtime exception' => [$pulls => fn () => throw new RuntimeException('{"secret":"body"}')],
        'connection exception' => [$pulls => fn () => throw new ConnectionException('secret cURL error 28 for https://api.github.com/repos/example/api/pulls')],
        default => [],
    };
    appDecisionGitHub($overrides, $case === 'read access' ? 'read' : 'write');
    if ($case === 'not linked') {
        $this->user->update(['github_id' => null, 'github_login' => null, 'github_linked_at' => null]);
    }
    if ($case === 'not the requester') {
        $decision = 'withdraw';
        $this->task->update(['started_by_user_id' => User::factory()->create()->id]);
    }

    appDecide($decision);

    $run = appDecisionRun("co-owner.{$decision}");
    expect($run)->status->toBe('failed')
        ->and($run->result['reason'])->toBe($reason)
        ->and($this->coOwnerRequest->fresh()->status)->toBe($reason === 'github_unreachable' ? CoOwnerRequestStatus::Approved : CoOwnerRequestStatus::Pending);
    $shown = (string) json_encode($run->toArray(), JSON_UNESCAPED_SLASHES);
    expect($shown)->not->toContain('secret');
    expect($shown)->not->toContain('api.github.com');
    if ($case === 'not linked') {
        expect($run->result['connectUrl'])->toBe(route('settings.github.connect'));
    }
})->with([
    'not linked' => ['not linked', 'not_linked'],
    'read access' => ['read access', 'no_write_access'],
    'not the requester' => ['not the requester', 'not_requester'],
    'access check error' => ['access check error', 'access_check_failed'],
    'github refusal' => ['github refusal', 'github_failed'],
    'runtime exception' => ['runtime exception', 'github_failed'],
    'connection exception' => ['connection exception', 'github_unreachable'],
]);

it('answers 422 for bad feedback and 404 for a task with no co-owner request', function () {
    foreach ([[], ['feedback' => str_repeat('a', 5001)]] as $body) {
        $response = $this->postJson(appTaskPath($this->task, '/co-owner/request-changes'), $body, $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        expect($response->json('details.errors'))->toHaveKey('feedback');
    }
    expect($this->coOwnerRequest->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    $this->coOwnerRequest->delete();
    foreach (['approve', 'request-changes', 'reject', 'withdraw'] as $decision) {
        $this->postJson(appTaskPath($this->task, "/co-owner/{$decision}"), ['feedback' => 'x'], $this->headers)->assertNotFound()->assertJsonPath('error', 'not_found');
    }
});

it('lets a share recipient reach every decision, which still needs the requester or co-owner', function () {
    appDecisionGitHub();
    $thread = privateThreadOf($this->user);
    $this->task->update(['thread_id' => $thread->id]);
    $headers = phoneHeadersFor(shareThreadWith($thread, $this->user));

    foreach (['approve', 'request-changes', 'reject', 'withdraw'] as $decision) {
        appDecide($decision, ['feedback' => 'Please keep the old webhook path.'], $headers);
    }

    expect($this->coOwnerRequest->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    Bus::assertNotDispatched(SendCoOwnerMessagesJob::class);
    Bus::assertNotDispatched(RunFollowUpJob::class);
    Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/pulls'));
});
