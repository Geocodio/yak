<?php

use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixture;

/** An override replaces the answer with the same pattern. */
function appEarlyWarningGitHub(array $overrides = []): void
{
    Http::fake($overrides + gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'test-person']),
        'api.github.com/user/777' => Http::response(['login' => 'second-person']),
        'api.github.com/user/888' => Http::response(['login' => 'third-person']),
        'api.github.com/repos/example/api/collaborators/*/permission' => Http::response(['role_name' => 'write']),
    ]);
}

function appEarlyWarningRun(string $verb): ActionRun
{
    return ActionRun::query()->where('kind', 'like', "early-warning.{$verb}:%")->latest('id')->firstOrFail();
}

/** The scan runs in the background: the first answer is "loading", the second carries the people. */
function appCandidates(array $headers): TestResponse
{
    $path = appTaskPath(test()->task, '/co-owner/candidates');
    test()->getJson($path, $headers)->assertOk();

    return test()->getJson($path, $headers)->assertOk();
}

function appAnswerWarning(string $verb, array $headers, array $body = []): TestResponse
{
    return test()->postJson(appTaskPath(test()->task, "/co-owner/{$verb}"), $body, $headers)->assertStatus(202);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    configureFakeGitHubApp();
    Repository::factory()->create(['slug' => 'example-api', 'github_full_name' => 'example/api']);
    $this->user = User::factory()->withGitHub()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
    $this->second = User::factory()->withGitHub(777, 'second-person')->create(['name' => 'Second person']);
    $this->task = YakTask::factory()->create([
        'public_id' => 'k3m9p2qa', 'repo' => 'example-api', 'source' => 'slack', 'description' => 'Retry failed uploads',
        'started_by_user_id' => $this->user->id, 'thread_id' => null, 'status' => TaskStatus::Running,
        'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown'],
    ]);
});

it('lists the people who can co-own, read in the background', function () {
    User::factory()->withGitHub(888, 'third-person')->create(['name' => 'Third person']);
    User::factory()->create(['name' => 'Unlinked person']);
    User::factory()->withGitHub(999, 'read-person')->create(['name' => 'Read only person']);
    Queue::fake();
    $path = appTaskPath($this->task, '/co-owner/candidates');

    $this->getJson($path, $this->headers)->assertOk()
        ->assertJsonPath('state', 'loading')->assertJsonPath('candidates', [])->assertJsonPath('isComplete', false);
    appEarlyWarningGitHub([
        'api.github.com/user/999' => Http::response(['login' => 'read-person']),
        'api.github.com/repos/example/api/collaborators/read-person/permission' => Http::response(['role_name' => 'read']),
    ]);
    runPushedJobs(RefreshRemoteReadJob::class);

    $response = $this->getJson($path, $this->headers)->assertOk()
        ->assertJsonPath('state', 'ready')->assertJsonPath('isComplete', true)->assertJsonCount(2, 'candidates')
        ->assertJsonPath('candidates.0.name', 'Second person')->assertJsonPath('candidates.1.name', 'Third person')
        ->assertJsonPath('data.candidates.0.name', 'Second person');
    ContractFixture::assertMatches('app', 'task-co-owner-candidates', $response->json(), ['candidates.*.id', 'data.candidates.*.id', 'updatedAt']);
});

it('answers an empty list when there is nothing to pick', function (string $case, bool $isComplete) {
    appEarlyWarningGitHub($case === 'github fails' ? ['api.github.com/user/777' => fn () => throw new ConnectionException('Operation timed out')] : []);
    if ($case === 'no early warning') {
        $this->task->update(['early_warning' => null]);
    }

    appCandidates($case === 'viewer may not pick' ? phoneHeadersFor($this->second) : $this->headers)
        ->assertJsonPath('candidates', [])->assertJsonPath('isComplete', $isComplete);
})->with([
    ['no early warning', true],
    ['viewer may not pick', true],
    ['github fails', false],
]);

it('queues each answer once and calls nobody in the request', function () {
    Queue::fake();

    foreach (['tag' => ['user_id' => $this->second->id], 'decline' => []] as $verb => $body) {
        $first = appAnswerWarning($verb, $this->headers, $body)->assertJsonPath('status', 'queued')->assertJsonPath('run.status', 'pending');
        expect($first->json('run.kind'))->toStartWith("early-warning.{$verb}:u");
        appAnswerWarning($verb, $this->headers, $body)->assertJsonPath('run.id', $first->json('run.id'));
    }

    Queue::assertPushed(AnswerThreadEarlyWarningJob::class, 2);
    expect($this->task->fresh()->early_warning['state'])->toBe('shown');
});

it('saves one answer, answers a repeat the same and refuses the other answer', function (string $verb, string $other, string $state) {
    appEarlyWarningGitHub();
    $body = ['user_id' => $this->second->id];

    $first = appAnswerWarning($verb, $this->headers, $body);
    expect(appEarlyWarningRun($verb))->status->toBe('done');
    appAnswerWarning($verb, $this->headers, $body);
    expect(appEarlyWarningRun($verb))->status->toBe('done');
    ContractFixture::assertMatches('app', "task-co-owner-{$verb}", $first->json(), ['run.id', 'run.kind', 'run.startedAt', 'run.finishedAt']);

    appAnswerWarning($other, $this->headers, $body);

    expect(appEarlyWarningRun($other))->status->toBe('failed')
        ->and(appEarlyWarningRun($other)->result['reason'])->toBe('already_decided')
        ->and($this->task->fresh()->early_warning['state'])->toBe($state)
        ->and($this->task->fresh()->tagged_co_owner_user_id)->toBe($verb === 'tag' ? $this->second->id : null);
})->with([
    'tag' => ['tag', 'decline', 'tagged'],
    'decline' => ['decline', 'tag', 'declined'],
]);

it('puts every refusal of a tag in the run with its reason', function (string $case, string $reason) {
    appEarlyWarningGitHub(match ($case) {
        'read access' => ['api.github.com/repos/example/api/collaborators/*/permission' => Http::response(['role_name' => 'read'])],
        'access check error' => ['api.github.com/user/777' => fn () => throw new ConnectionException('Operation timed out')],
        default => [],
    });
    match ($case) {
        'not requester' => $this->task->update(['started_by_user_id' => User::factory()->create()->id]),
        'not linked' => $this->second->update(['github_id' => null, 'github_login' => null, 'github_linked_at' => null]),
        'already decided' => CoOwnerRequest::factory()->create(['task_id' => $this->task->id]),
        default => null,
    };

    appAnswerWarning('tag', $this->headers, ['user_id' => $this->second->id]);

    $run = appEarlyWarningRun('tag');
    expect($run)->status->toBe('failed')->and($run->result['reason'])->toBe($reason)->and($run->message)->not->toBeEmpty()
        ->and($this->task->fresh()->early_warning['state'])->toBe('shown');
})->with([
    'not requester' => ['not requester', 'not_requester'],
    'not linked' => ['not linked', 'not_linked'],
    'read access' => ['read access', 'no_write_access'],
    'access check error' => ['access check error', 'access_check_failed'],
    'already decided' => ['already decided', 'already_decided'],
]);

it('lets a share recipient reach tag, decline and candidates, which still need the requester', function () {
    appEarlyWarningGitHub();
    $thread = privateThreadOf($this->user);
    $this->task->update(['thread_id' => $thread->id]);
    $headers = phoneHeadersFor(shareThreadWith($thread, $this->user));

    foreach (['tag', 'decline'] as $verb) {
        appAnswerWarning($verb, $headers, ['user_id' => $this->second->id]);
        expect(appEarlyWarningRun($verb)->result['reason'])->toBe('not_requester');
    }
    appCandidates($headers)->assertJsonPath('candidates', []);

    expect($this->task->fresh()->early_warning['state'])->toBe('shown');
});

it('validates the user id', function () {
    foreach ([null, 999999, 'x'] as $userId) {
        $response = $this->postJson(appTaskPath($this->task, '/co-owner/tag'), ['user_id' => $userId], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');

        expect($response->json('details.errors'))->toHaveKey('user_id');
    }
});
