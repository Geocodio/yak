<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ApiResponseState;
use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadApiRequestsData;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Api\ApiRequestCards;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiRequestToolRouter;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\YakToolRouter;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

const BASE_SHA = '0123456789abcdef0123456789abcdef01234567';

beforeEach(function (): void {
    Queue::fake();
    wakerAnswers(PreviewWakeOutcome::waking());
    $this->thread = apiThread();
    Repository::factory()->create(['slug' => $this->thread->repo, 'default_branch' => 'trunk']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace/app']);
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
});

function recordingTurn($run): void
{
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => WalkthroughTurn::SOURCE, 'intent' => WalkthroughTurn::INTENT]);
}

function routeBase(array $input = []): YakToolResult
{
    $thread = test()->thread;
    $call = new YakToolCall((string) Str::uuid(), 'send_api_request', ['name' => 'Lists orders', 'expected_status' => 200, 'path' => '/v1/orders', 'base_branch_port' => 3100, ...$input]);
    DB::table('thread_tool_calls')->insertOrIgnore(['thread_id' => $thread->id, 'call_id' => $call->callId, 'generation' => $thread->runner_generation, 'tool' => $call->tool, 'created_at' => now(), 'updated_at' => now()]);

    return app(ApiRequestToolRouter::class, ['inner' => app(YakToolRouter::class)])->handle($thread, $call);
}

function sendNormalAndAnswer(): ThreadApiResponse
{
    routeBase(['base_branch_port' => null]);
    $row = ThreadApiResponse::query()->latest('id')->firstOrFail();
    app(ApiRequests::class)->conclude($row, $row->state, ApiResponseState::Answered, ['status' => 200, 'response_body' => '{}', 'body_bytes' => 2, 'code_fingerprint' => 'new-code']);

    return $row->fresh();
}

function queueDefaultBranchSha(string $output = BASE_SHA . "\n", int $exitCode = 0): void
{
    app(SandboxManager::class)->queueExecResult(Process::result($output, '', $exitCode));
}

it('adds a queued base send to the same kept request with the default branch commit, outside the card and the panel', function (int $port) {
    recordingTurn($this->run);
    $normal = sendNormalAndAnswer();
    queueDefaultBranchSha();
    test()->mock(ThreadPreviewWaker::class)->shouldNotReceive('requestWake');

    $result = routeBase(['base_branch_port' => $port, 'keep' => false]);

    $base = ThreadApiResponse::query()->whereNotNull('base_branch_port')->sole();
    $exec = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->last();

    expect($result->isError)->toBeFalse()
        ->and($base->thread_api_request_id)->toBe($normal->thread_api_request_id)
        ->and($base->request->is_kept)->toBeTrue()
        ->and(ThreadApiRequest::query()->count())->toBe(1)
        ->and($base->code_fingerprint)->toBe('base:' . BASE_SHA)
        ->and($base->base_branch_port)->toBe($port)
        ->and($base->state)->toBe(ApiResponseState::Queued)
        ->and($normal->base_branch_port)->toBeNull()
        ->and($exec['arguments']['command'])->toContain('/workspace/app')
        ->and($exec['arguments']['command'])->toContain('origin/trunk^{commit}');
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $base->id);

    app(ApiRequests::class)->conclude($base, $base->state, ApiResponseState::Answered, ['status' => 500, 'response_body' => '{}', 'body_bytes' => 2]);
    $card = json_encode(app(ApiRequestCards::class)->cardFor($this->thread, $this->run->id));
    $panel = json_encode(ThreadApiRequestsData::for($this->thread));

    expect($card)->toContain('"status":200')
        ->and($card)->not->toContain($base->public_id)
        ->and($card)->not->toContain('"isStale":true')
        ->and($panel)->toContain($normal->public_id)
        ->and($panel)->not->toContain($base->public_id)
        ->and(ThreadApiResponse::query()->notBaseBranch()->count())->toBe(1);
})->with([1024, 65535]);

it('refuses a base send outside the recording turn', function () {
    $result = routeBase();

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Only the recording turn can send to the default branch.')
        ->and(ThreadApiResponse::query()->count())->toBe(0);
});

it('refuses a base send that changes data or names a port outside 1024 to 65535', function () {
    recordingTurn($this->run);

    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        expect(routeBase(['method' => $method])->content)->toBe('The default branch only gets GET requests in a recording.');
    }

    foreach ([80, 1023, 65536, '3100', 3100.5] as $port) {
        expect(routeBase(['base_branch_port' => $port])->content)->toBe('base_branch_port is a port between 1024 and 65535.');
    }

    expect(ThreadApiResponse::query()->count())->toBe(0);
});

it('refuses a base send until this thread has an answered send of that name', function () {
    recordingTurn($this->run);
    // Another thread has an answered request of the same name, and this thread only an unanswered one.
    $other = ThreadApiRequest::factory()->byYak()->create(['name' => 'Lists orders', 'is_kept' => true]);
    ThreadApiResponse::factory()->inState(ApiResponseState::Answered)->create(['thread_api_request_id' => $other->id]);
    $unanswered = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'name' => 'Lists orders', 'is_kept' => true]);
    ThreadApiResponse::factory()->inState(ApiResponseState::Failed)->create(['thread_api_request_id' => $unanswered->id]);

    $result = routeBase();

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Send this request to this branch first, then to the default branch.')
        ->and(ThreadApiResponse::query()->whereNotNull('base_branch_port')->count())->toBe(0);
});

it('sends nothing when the commit of the default branch cannot be read', function (Closure $break, string $sentence) {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    $break();

    $result = routeBase();

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe($sentence)
        ->and(ThreadApiResponse::query()->count())->toBe(1);
})->with([
    'git fails' => [fn () => queueDefaultBranchSha(BASE_SHA, 128), 'Yak could not read the commit of the default branch, so nothing was sent.'],
    'git prints no commit' => [fn () => queueDefaultBranchSha('unknown revision'), 'Yak could not read the commit of the default branch, so nothing was sent.'],
    'the sandbox is gone' => [fn () => test()->mock(SandboxManager::class)->shouldReceive('exec')->andThrow(new RuntimeException('gone')), 'Yak could not read the default branch in the sandbox, so nothing was sent.'],
    'no default branch is known' => [fn () => Repository::query()->delete(), 'Yak could not find the default branch of this repository, so nothing was sent.'],
]);

it('sends a base row to 127.0.0.1 on its port without a host and keeps its fingerprint', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    queueDefaultBranchSha();
    routeBase();
    $row = ThreadApiResponse::query()->whereNotNull('base_branch_port')->sole();
    $seen = [];
    test()->mock(SandboxCurl::class)->shouldReceive('send')->once()->andReturnUsing(function (...$arguments) use (&$seen) {
        $seen = [$arguments[2], $arguments[8]];

        return answered();
    });
    test()->mock(CodeFingerprint::class)->shouldNotReceive('take');
    test()->mock(ApiTestKey::class)->shouldReceive('value')->andReturn('key-value-1234')->shouldReceive('allStored')->andReturn([]);

    (new SendApiRequestJob($row->id))->handle(app(ApiRequests::class));

    expect($seen)->toBe([3100, null])
        ->and($row->fresh()->code_fingerprint)->toBe('base:' . BASE_SHA)
        ->and($row->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('fails a base row claimed while the sandbox is stopped, and never wakes the preview', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    queueDefaultBranchSha();
    routeBase();
    $row = ThreadApiResponse::query()->whereNotNull('base_branch_port')->sole();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    test()->mock(ThreadPreviewWaker::class)->shouldNotReceive('requestWake');

    (new SendApiRequestJob($row->id))->handle(app(ApiRequests::class));

    expect($row->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($row->fresh()->error)->toBe('The sandbox was not running, so the default branch could not be reached.');
});

it('fails a queued base row when a thread ends, and leaves a waiting one', function () {
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'is_kept' => true]);
    $queued = ThreadApiResponse::factory()->inState(ApiResponseState::Queued)->create(['thread_api_request_id' => $request->id, 'base_branch_port' => 3100]);
    $waiting = ThreadApiResponse::factory()->inState(ApiResponseState::Waiting)->create(['thread_api_request_id' => $request->id, 'base_branch_port' => 3100]);

    app(ApiRequests::class)->failWaiting($this->thread, 'The thread ended.');

    expect($queued->refresh()->state)->toBe(ApiResponseState::Failed)
        ->and($waiting->refresh()->state)->toBe(ApiResponseState::Waiting);
});
