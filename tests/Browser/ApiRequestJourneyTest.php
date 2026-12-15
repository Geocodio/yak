<?php

use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\PreviewWakeOutcome;
use App\DataTransferObjects\YakToolCall;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\ExpireApiRequestToolCallJob;
use App\Models\TaskRun;
use App\Models\ThreadApiRequest;
use App\Services\Threads\Api\ApiRequestToolRouter;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/RecapHelpers.php';
require_once __DIR__ . '/../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../Support/ApiRequestHelpers.php';

it('shows what Claude sent, lets a person change it, send it, compare it and leave a note that the next turn receives', function () {
    // The turn helpers push runner lines through the in-memory broker the feature suite binds.
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    [$thread, $priya] = recapWorld();
    app(ThreadSandbox::class)->shouldReceive('touch')->byDefault();
    $thread->forceFill(['sandbox_container' => 'yak-thread-orders', 'sandbox_state' => ThreadSandboxState::Running])->save();
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'port' => 3000,
        'api' => ['test_keys' => [['label' => 'Main', 'command' => 'make-key', 'in' => 'query', 'name' => 'api_key']]],
    ]));
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $this->mock(ApiTestKey::class)->shouldReceive('value')->andReturn('sk-test-orders-123456')->shouldReceive('allStored')->andReturn(['sk-test-orders-123456']);
    $answers = [
        answered(['body' => '{"orders":[{"id":1}],"limit":10}', 'bodyBytes' => 32]),
        answered(['body' => '{"orders":[],"limit":5}', 'bodyBytes' => 23]),
    ];
    $this->mock(SandboxCurl::class)->shouldReceive('send')->andReturnUsing(function () use (&$answers) {
        return array_shift($answers);
    });
    // The expiry job of a pending tool call is delayed; everything else runs on the sync queue.
    Queue::fake([ExpireApiRequestToolCallJob::class]);

    $run = recapAsk($thread, $priya, 'Add a limit to the orders list.');
    startRecapTurn($thread, $run);
    $call = new YakToolCall((string) Str::uuid(), 'send_api_request', ['name' => 'Lists orders', 'expected_status' => 200, 'path' => '/v1/orders', 'parameters' => [['name' => 'limit', 'value' => '10']]]);
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $call->callId, 'generation' => $thread->refresh()->runner_generation, 'tool' => $call->tool, 'created_at' => now(), 'updated_at' => now()]);
    app(ApiRequestToolRouter::class, ['inner' => app(YakToolRouter::class)])->handle($thread, $call);
    finishRecapTurn($thread, $run, 'The list takes a limit.');

    $this->actingAs($priya);
    $page = visit(route('threads.show', $thread))->resize(1300, 900);
    waitUntilPresent($page, '[data-testid="api-requests-card"]');
    $page->assertSeeIn('[data-testid="api-requests-card"]', 'Lists orders');

    $page->click('[data-testid^="api-requests-line-"] button');
    waitUntilPresent($page, '[data-testid="api-response-status"]');
    $page->assertSeeIn('[data-testid="api-response-status"]', '200');

    $page->fill('[aria-label="limit value"]', '5')->click('[data-testid="api-send"]');
    waitUntilPresent($page, '[data-testid="api-source-link"]');
    expect(ThreadApiRequest::query()->where('thread_id', $thread->id)->count())->toBe(2);

    $page->click('Compare');
    waitUntilPresent($page, '[data-testid="api-compare"]');
    // The second click turns Compare off again, so that Add note shows on the response.
    $page->click('Compare')
        ->click('[data-testid="api-response-add-note"]')
        ->type('[data-testid="note-editor-body"]', 'Why is the list empty with a limit of 5?')
        ->click('[data-testid="note-editor-send-now"]');
    waitUntilPresent($page, '[data-testid="note-editor-body"]', false);

    $next = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    // The editor closes after the server started the turn that carries the note.
    expect($next->id)->not->toBe($run->id)
        ->and($next->prompt)->toContain('Why is the list empty with a limit of 5?')
        ->toContain('Sent parameters: limit=5')
        ->toContain('{"orders":[],"limit":5}')
        ->not->toContain('sk-test-orders-123456');
    $page->assertNoJavaScriptErrors();
});
