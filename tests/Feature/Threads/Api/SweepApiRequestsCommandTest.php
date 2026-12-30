<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Jobs\Threads\SendApiRequestJob;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(fn () => Queue::fake());

it('ends a send that stayed sending past 400 seconds and gives its place to a queued one', function (): void {
    $thread = apiThread();
    $lost = apiRow($thread, ApiResponseState::Sending, ['sent_at' => now()->subSeconds(401), 'method' => 'POST']);
    $running = collect(range(1, 2))->map(fn () => apiRow($thread, ApiResponseState::Sending, ['sent_at' => now()->subSeconds(400)]));
    $queued = apiRow($thread, ApiResponseState::Queued);

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($lost->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($lost->fresh()->error)->toBe('Yak lost the connection. The app may still have done the work.')
        ->and($running[0]->fresh()->state)->toBe(ApiResponseState::Sending)
        ->and($running[1]->fresh()->state)->toBe(ApiResponseState::Sending);
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $queued->id);
});

it('queues the waiting rows whose preview is ready, also when another thread fails', function (): void {
    $broken = apiThread();
    $first = apiRow($broken, ApiResponseState::Waiting);
    $second = apiRow(apiThread(), ApiResponseState::Waiting);
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000), function ($thread) use ($broken): void {
        if ($thread->id === $broken->id) {
            throw new RuntimeException('sandbox exploded');
        }
    });

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($first->fresh()->state)->toBe(ApiResponseState::Waiting)->and($second->fresh()->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $second->id);
});

it('keeps waiting while the preview is starting', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $waiting = apiRow(apiThread(), ApiResponseState::Waiting);

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($waiting->fresh()->state)->toBe(ApiResponseState::Waiting);
    Queue::assertNothingPushed();
});
