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

it('stores a base send on the same request with the default branch sha', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));

    $normal = routeBase(['base_branch_port' => 3100]);

    $rows = ThreadApiResponse::query()->orderByDesc('id')->get();
    $exec = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->last();

    expect($normal->isError)->toBeFalse()
        ->and($rows)->toHaveCount(2)
        ->and($rows[0]->thread_api_request_id)->toBe($rows[1]->thread_api_request_id)
        ->and($rows[0]->code_fingerprint)->toBe('base:' . BASE_SHA)
        ->and($rows[0]->base_branch_port)->toBe(3100)
        ->and($rows[1]->base_branch_port)->toBeNull()
        ->and($exec['arguments']['command'])->toContain('/workspace/app')->toContain('origin/trunk^{commit}');
});

it('refuses outside the recording turn', function () {
    $result = routeBase();

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Only the recording turn can send to the default branch.')
        ->and(ThreadApiResponse::query()->count())->toBe(0);
});

it('refuses a request that changes data', function (string $method) {
    recordingTurn($this->run);

    $result = routeBase(['method' => $method]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('The default branch only gets GET requests in a recording.')
        ->and(ThreadApiResponse::query()->count())->toBe(0);
})->with(['POST', 'PUT', 'PATCH', 'DELETE']);

it('refuses a port outside 1024 to 65535', function (mixed $port) {
    recordingTurn($this->run);

    $result = routeBase(['base_branch_port' => $port]);

    expect($result->isError)->toBeTrue()->and(ThreadApiResponse::query()->count())->toBe(0);
})->with([80, 1023, 65536, '3100', 3100.5]);

it('refuses when the default branch sha cannot be found', function () {
    recordingTurn($this->run);
    app(SandboxManager::class)->queueExecResult(Process::result('', 'unknown revision', 128));

    $result = routeBase();

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('default branch')
        ->and(ThreadApiResponse::query()->count())->toBe(0);
});

it('the job sends a base row to 127.0.0.1 on its port and keeps its fingerprint', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));
    routeBase(['base_branch_port' => 3100]);
    $row = ThreadApiResponse::query()->latest('id')->firstOrFail();
    $row->update(['state' => ApiResponseState::Queued]);

    $seen = [];
    $curl = test()->mock(SandboxCurl::class);
    $curl->shouldReceive('send')->once()->andReturnUsing(function ($thread, $id, $port, $input, $keyConfig, $key, $secrets, $seconds, $host = null) use (&$seen) {
        $seen = compact('port', 'host');

        return answered();
    });
    test()->mock(CodeFingerprint::class)->shouldNotReceive('take');
    test()->mock(ApiTestKey::class, function ($mock) {
        $mock->shouldReceive('allStored')->andReturn([]);
        $mock->shouldReceive('value')->andReturn('key-value-1234');
    });

    (new SendApiRequestJob($row->id))->handle(app(ApiRequests::class));

    expect($seen)->toBe(['port' => 3100, 'host' => null])
        ->and($row->fresh()->code_fingerprint)->toBe('base:' . BASE_SHA)
        ->and($row->fresh()->state)->toBe(ApiResponseState::Answered);
});

function sendNormalAndAnswer(): ThreadApiResponse
{
    routeBase(['base_branch_port' => null]);
    $row = ThreadApiResponse::query()->latest('id')->firstOrFail();
    app(ApiRequests::class)->conclude($row, $row->state, ApiResponseState::Answered, ['status' => 200, 'response_body' => '{}', 'body_bytes' => 2, 'code_fingerprint' => 'new-code']);

    return $row->fresh();
}

it('refuses a base send under a name with no answered send on this branch', function () {
    recordingTurn($this->run);
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));

    $result = routeBase();

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Send this request to this branch first, then to the default branch.')
        ->and(ThreadApiRequest::query()->count())->toBe(0);
});

it('keeps the base response out of the card, the panel and the notes', function () {
    recordingTurn($this->run);
    $normal = sendNormalAndAnswer();
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));
    routeBase();
    $base = ThreadApiResponse::query()->latest('id')->firstOrFail();
    app(ApiRequests::class)->conclude($base, $base->state, ApiResponseState::Answered, ['status' => 500, 'response_body' => '{}', 'body_bytes' => 2]);

    $lines = app(ApiRequestCards::class)->cardFor($this->thread, $this->run->id);
    $panel = ThreadApiRequestsData::for($this->thread);

    expect(json_encode($lines))->not->toContain($base->public_id)->not->toContain('"isStale":true')->toContain('"status":200')
        ->and(json_encode($panel))->toContain($normal->public_id)->not->toContain($base->public_id)
        ->and(ThreadApiResponse::query()->notBaseBranch()->count())->toBe(1)
        ->and(ThreadApiResponse::query()->count())->toBe(2);
});

it('queues a base send at once without waking the preview', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));
    routeBase();

    expect(ThreadApiResponse::query()->latest('id')->firstOrFail()->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class);
});

it('fails a base row claimed while the sandbox is stopped, and never wakes the preview', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));
    routeBase();
    $row = ThreadApiResponse::query()->latest('id')->firstOrFail();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    test()->mock(ThreadPreviewWaker::class)->shouldNotReceive('wake');

    (new SendApiRequestJob($row->id))->handle(app(ApiRequests::class));

    expect($row->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($row->fresh()->error)->toBe('The sandbox was not running, so the default branch could not be reached.');
});

it('keeps a base send even when keep is false', function () {
    recordingTurn($this->run);
    sendNormalAndAnswer();
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));

    routeBase(['keep' => false]);

    $base = ThreadApiResponse::query()->whereNotNull('base_branch_port')->sole();
    expect($base->request->is_kept)->toBeTrue()
        ->and(ThreadApiRequest::query()->count())->toBe(1);
});

it('fails a queued base row when a thread ends, and leaves a waiting one', function () {
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'is_kept' => true]);
    $queued = ThreadApiResponse::factory()->inState(ApiResponseState::Queued)->create(['thread_api_request_id' => $request->id, 'base_branch_port' => 3100]);
    $waiting = ThreadApiResponse::factory()->inState(ApiResponseState::Waiting)->create(['thread_api_request_id' => $request->id, 'base_branch_port' => 3100]);

    app(ApiRequests::class)->failWaiting($this->thread, 'The thread ended.');

    expect($queued->refresh()->state)->toBe(ApiResponseState::Failed)
        ->and($waiting->refresh()->state)->toBe(ApiResponseState::Waiting);
});
