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
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixture;

function earlyWarningPath(YakTask $task, string $suffix): string
{
    return appTaskPath($task, "/co-owner/{$suffix}");
}

function earlyWarningGitHubFakes(array $overrides = []): void
{
    Http::swap(new Factory);
    Http::fake($overrides + gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'test-person']),
        'api.github.com/user/777' => Http::response(['login' => 'second-person']),
        'api.github.com/user/888' => Http::response(['login' => 'third-person']),
        'api.github.com/repos/example/api/collaborators/*/permission' => Http::response(['role_name' => 'write']),
    ]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    configureFakeGitHubApp();
    config()->set('app.url', 'https://yak.example.com');
    $this->repository = Repository::factory()->create(['slug' => 'example-api', 'github_full_name' => 'example/api']);
    $this->user = User::factory()->withGitHub()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
    $this->second = User::factory()->withGitHub(777, 'second-person')->create(['name' => 'Second person']);
    $this->task = YakTask::factory()->create([
        'public_id' => 'k3m9p2qa', 'repo' => 'example-api', 'source' => 'slack', 'description' => 'Retry failed uploads',
        'started_by_user_id' => $this->user->id, 'thread_id' => null, 'status' => TaskStatus::Running,
        'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown'],
    ]);
    earlyWarningGitHubFakes();
});

function earlyWarningRun(string $kind): ActionRun
{
    return ActionRun::query()->where('kind', 'like', "{$kind}:%")->latest('id')->firstOrFail();
}

/**
 * The scan runs in the background: the first answer is "loading", the second carries the people.
 */
function earlyWarningCandidates(YakTask $task, array $headers): TestResponse
{
    test()->getJson(earlyWarningPath($task, 'candidates'), $headers)->assertOk();

    return test()->getJson(earlyWarningPath($task, 'candidates'), $headers)->assertOk();
}

it('lists the people who can co-own, read in the background', function () {
    User::factory()->withGitHub(888, 'third-person')->create(['name' => 'Third person']);
    User::factory()->create(['name' => 'Unlinked person']);
    Queue::fake();
    Http::preventStrayRequests();

    $this->getJson(earlyWarningPath($this->task, 'candidates'), $this->headers)->assertOk()
        ->assertJsonPath('state', 'loading')->assertJsonPath('candidates', [])->assertJsonPath('isComplete', false);
    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('lists the people who can co-own once the scan finished', function () {
    User::factory()->withGitHub(888, 'third-person')->create(['name' => 'Third person']);
    User::factory()->create(['name' => 'Unlinked person']);

    $response = earlyWarningCandidates($this->task, $this->headers)
        ->assertJsonPath('state', 'ready')->assertJsonPath('isComplete', true)->assertJsonCount(2, 'candidates')
        ->assertJsonPath('candidates.0.name', 'Second person')->assertJsonPath('candidates.1.name', 'Third person')
        ->assertJsonPath('data.candidates.0.name', 'Second person');

    ContractFixture::assertMatches('app', 'task-co-owner-candidates', $response->json(), ['candidates.*.id', 'data.candidates.*.id', 'updatedAt']);
});

it('answers an empty complete list when the task has no early warning or nobody else is linked', function () {
    $this->task->update(['early_warning' => null]);
    earlyWarningCandidates($this->task, $this->headers)->assertJsonPath('candidates', [])->assertJsonPath('isComplete', true);
});

it('answers an empty list when the viewer may not pick', function () {
    earlyWarningCandidates($this->task, phoneHeadersFor($this->second))->assertJsonPath('candidates', [])->assertJsonPath('isComplete', true);
});

it('marks the list incomplete when GitHub fails', function () {
    earlyWarningGitHubFakes(['api.github.com/user/777' => fn () => throw new ConnectionException('Operation timed out')]);

    earlyWarningCandidates($this->task, $this->headers)->assertJsonPath('candidates', [])->assertJsonPath('isComplete', false);
});

it('answers 202 and calls neither GitHub nor Slack in the request', function (string $action) {
    Queue::fake();
    Http::preventStrayRequests();
    $body = $action === 'tag' ? ['user_id' => $this->second->id] : [];

    $first = $this->postJson(earlyWarningPath($this->task, $action), $body, $this->headers)->assertStatus(202)
        ->assertJsonPath('status', 'queued')->assertJson(fn ($json) => $json->where('run.kind', fn (string $kind): bool => str_starts_with($kind, "early-warning.{$action}:u"))->etc())->assertJsonPath('run.status', 'pending');
    $this->postJson(earlyWarningPath($this->task, $action), $body, $this->headers)->assertStatus(202)->assertJsonPath('run.id', $first->json('run.id'));

    Queue::assertPushed(AnswerThreadEarlyWarningJob::class, 1);
    expect($this->task->fresh()->early_warning['state'])->toBe('shown');
})->with(['tag', 'decline']);

it('tags a co-owner and answers a repeat the same', function () {
    $tag = $this->postJson(earlyWarningPath($this->task, 'tag'), ['user_id' => $this->second->id], $this->headers)->assertStatus(202);
    $this->postJson(earlyWarningPath($this->task, 'tag'), ['user_id' => $this->second->id], $this->headers)->assertStatus(202);

    expect($this->task->fresh()->tagged_co_owner_user_id)->toBe($this->second->id)
        ->and($this->task->fresh()->early_warning['state'])->toBe('tagged')
        ->and(earlyWarningRun('early-warning.tag'))->status->toBe('done');
    ContractFixture::assertMatches('app', 'task-co-owner-tag', $tag->json(), ['run.id', 'run.kind', 'run.startedAt', 'run.finishedAt']);
});

it('declines and answers a repeat the same', function () {
    $decline = $this->postJson(earlyWarningPath($this->task, 'decline'), [], $this->headers)->assertStatus(202);
    $this->postJson(earlyWarningPath($this->task, 'decline'), [], $this->headers)->assertStatus(202);

    expect($this->task->fresh()->early_warning['state'])->toBe('declined')
        ->and(earlyWarningRun('early-warning.decline'))->status->toBe('done');
    ContractFixture::assertMatches('app', 'task-co-owner-decline', $decline->json(), ['run.id', 'run.kind', 'run.startedAt', 'run.finishedAt']);
});

it('fails the other answer after the first', function () {
    $this->postJson(earlyWarningPath($this->task, 'decline'), [], $this->headers)->assertStatus(202);

    $this->postJson(earlyWarningPath($this->task, 'tag'), ['user_id' => $this->second->id], $this->headers)->assertStatus(202);

    expect(earlyWarningRun('early-warning.tag'))->status->toBe('failed')
        ->and(earlyWarningRun('early-warning.tag')->result['reason'])->toBe('already_decided')
        ->and($this->task->fresh()->tagged_co_owner_user_id)->toBeNull();
});

it('puts every refusal in the run with its reason', function (string $case, string $code) {
    $body = ['user_id' => $this->second->id];

    match ($case) {
        'not requester' => $this->task->update(['started_by_user_id' => User::factory()->create()->id]),
        'not linked' => $this->second->update(['github_id' => null, 'github_login' => null, 'github_linked_at' => null]),
        'read access' => earlyWarningGitHubFakes(['api.github.com/repos/example/api/collaborators/*/permission' => Http::response(['role_name' => 'read'])]),
        'access check error' => earlyWarningGitHubFakes(['api.github.com/user/777' => fn () => throw new ConnectionException('Operation timed out')]),
        'already decided' => CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id]),
    };

    $this->postJson(earlyWarningPath($this->task, 'tag'), $body, $this->headers)->assertStatus(202);

    $run = earlyWarningRun('early-warning.tag');
    expect($run)->status->toBe('failed')->and($run->result['reason'])->toBe($code)->and($run->message)->not->toBeEmpty()
        ->and($this->task->fresh()->early_warning['state'])->toBe('shown');
})->with([
    'not requester' => ['not requester', 'not_requester'],
    'not linked' => ['not linked', 'not_linked'],
    'read access' => ['read access', 'no_write_access'],
    'access check error' => ['access check error', 'access_check_failed'],
    'already decided' => ['already decided', 'already_decided'],
]);

it('fails a decline from someone who is not the requester', function () {
    $this->postJson(earlyWarningPath($this->task, 'decline'), [], phoneHeadersFor($this->second))->assertStatus(202);
    expect(earlyWarningRun('early-warning.decline')->result['reason'])->toBe('not_requester');

    expect($this->task->fresh()->early_warning['state'])->toBe('shown');
});

it('validates the user id', function (mixed $userId) {
    $response = $this->postJson(earlyWarningPath($this->task, 'tag'), ['user_id' => $userId], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');

    expect($response->json('details.errors'))->toHaveKey('user_id');
})->with(['missing' => [null], 'unknown' => [999999], 'not a number' => ['x']]);

describe('who may answer', function () {
    beforeEach(function () {
        $this->thread = privateThreadOf($this->user, ['public_id' => 'd0e515ef']);
        $this->task->update(['thread_id' => $this->thread->id]);
        $this->routes = [
            ['POST', 'tag', ['user_id' => 1]],
            ['POST', 'decline', []],
            ['GET', 'candidates', []],
        ];
    });

    it('lets a share recipient reach tag and decline, which still need the requester, and read candidates', function () {
        $headers = phoneHeadersFor(shareThreadWith($this->thread, $this->user));

        $this->postJson(earlyWarningPath($this->task, 'tag'), ['user_id' => $this->second->id], $headers)->assertStatus(202);
        expect(earlyWarningRun('early-warning.tag')->result['reason'])->toBe('not_requester');
        $this->postJson(earlyWarningPath($this->task, 'decline'), [], $headers)->assertStatus(202);
        expect(earlyWarningRun('early-warning.decline')->result['reason'])->toBe('not_requester');
        earlyWarningCandidates($this->task, $headers)->assertJsonPath('candidates', []);

        expect($this->task->fresh()->early_warning['state'])->toBe('shown');
    });

    it('answers a hidden task exactly like a missing one', function () {
        $stranger = phoneHeadersFor(User::factory()->create());
        $missing = (clone $this->task)->forceFill(['public_id' => 'nope0000']);

        foreach ($this->routes as [$method, $route, $body]) {
            $hidden = $this->json($method, earlyWarningPath($this->task, $route), $body, $stranger)->assertNotFound();
            $unknown = $this->json($method, earlyWarningPath($missing, $route), $body, $stranger)->assertNotFound();
            expect($hidden->json())->toBe($unknown->json());
            $numeric = $this->json($method, str_replace($this->task->public_id, (string) $this->task->id, earlyWarningPath($this->task, $route)), $body, $stranger)->assertNotFound();
            expect($numeric->json())->toBe($unknown->json());
        }
    });

    it('refuses without a token, with a revoked phone and with a computer token', function () {
        foreach ($this->routes as [$method, $route, $body]) {
            $this->json($method, earlyWarningPath($this->task, $route), $body, ['X-Yak-Protocol' => '1'])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
        }

        [$device, $headers] = phoneWithHeaders(['user_id' => $this->user->id]);
        $device->update(['revoked_at' => now()]);
        $this->getJson(earlyWarningPath($this->task, 'candidates'), $headers)->assertUnauthorized()->assertJsonPath('error', 'device_revoked');

        [, $computerHeaders] = phoneWithHeaders(['user_id' => $this->user->id], isPhone: false);
        $this->getJson(earlyWarningPath($this->task, 'candidates'), $computerHeaders)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    });
});
