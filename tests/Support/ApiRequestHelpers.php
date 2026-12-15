<?php

use App\DataTransferObjects\ApiCallResult;
use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewWaker;

/** An open thread with a running sandbox and a cached manifest that has one app and one test key. */
function apiThread(array $manifest = []): Thread
{
    $thread = previewSandboxThread();
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'port' => 3000,
        'api' => ['test_keys' => [['label' => 'Main', 'command' => 'make-key', 'in' => 'query', 'name' => 'api_key']]],
        ...$manifest,
    ]));

    return $thread;
}

function apiInput(array $data = []): ApiRequestInput
{
    return ApiRequestInput::fromArray(['method' => 'GET', 'path' => '/v2/widgets', ...$data]);
}

/** The waker answers every wake with this outcome, and counts them. */
function wakerAnswers(PreviewWakeOutcome $outcome, ?Closure $whileWaking = null): void
{
    test()->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturnUsing(function (Thread $thread) use ($outcome, $whileWaking): PreviewWakeOutcome {
        $whileWaking?->__invoke($thread);

        return $outcome;
    });
}

function apiRow(Thread $thread, ApiResponseState $state, array $attributes = [], array $request = []): ThreadApiResponse
{
    $apiRequest = ThreadApiRequest::query()->where('thread_id', $thread->id)->first() ?? ThreadApiRequest::factory()->create(['thread_id' => $thread->id, ...$request]);

    return ThreadApiResponse::factory()->inState($state)->create(['thread_api_request_id' => $apiRequest->id, ...$attributes]);
}

function answered(array $overrides = []): ApiCallResult
{
    return new ApiCallResult(...[
        'status' => 200,
        'headers' => [['name' => 'Content-Type', 'value' => 'application/json']],
        'body' => '{"ok":true}',
        'bodyBytes' => 11,
        'isBodyCut' => false,
        'contentType' => 'application/json',
        'durationMilliseconds' => 12,
        'error' => null,
        ...$overrides,
    ]);
}
