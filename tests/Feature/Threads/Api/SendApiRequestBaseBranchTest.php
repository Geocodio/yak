<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ApiResponseState;
use App\Enums\RepositoryRole;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadApiResponse;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiRequestToolRouter;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Contracts\SandboxManager;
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
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));

    routeBase(['base_branch_port' => 3100]);
    $normal = routeBase(['base_branch_port' => null]);

    $rows = ThreadApiResponse::query()->orderBy('id')->get();
    $exec = collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec');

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
    app(SandboxManager::class)->queueExecResult(Process::result(BASE_SHA . "\n"));
    routeBase(['base_branch_port' => 3100]);
    $row = ThreadApiResponse::query()->firstOrFail();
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
