<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Jobs\Threads\SendApiRequestJob;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(fn () => Queue::fake());

it('ends a send that stayed sending past 400 seconds', function () {
    $thread = apiThread();
    $lost = apiRow($thread, ApiResponseState::Sending, ['sent_at' => now()->subSeconds(401), 'method' => 'POST']);
    $running = apiRow($thread, ApiResponseState::Sending, ['sent_at' => now()->subSeconds(399)]);

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($lost->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($lost->fresh()->error)->toBe('Yak lost the connection. The app may still have done the work.')
        ->and($running->fresh()->state)->toBe(ApiResponseState::Sending);
});

it('resumes waiting rows whose preview is ready and leaves the others waiting', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $waiting = apiRow(apiThread(), ApiResponseState::Waiting);

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($waiting->fresh()->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $waiting->id);
});

it('keeps waiting while the preview is starting', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $waiting = apiRow(apiThread(), ApiResponseState::Waiting);

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($waiting->fresh()->state)->toBe(ApiResponseState::Waiting);
    Queue::assertNothingPushed();
});

it('starts queued rows that have a free place and a lost send frees one', function () {
    $thread = apiThread();
    $lost = collect(range(1, 3))->map(fn () => apiRow($thread, ApiResponseState::Sending, ['sent_at' => now()->subSeconds(500)]));
    $queued = apiRow($thread, ApiResponseState::Queued);

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $queued->id);
});

it('keeps sweeping the other threads when one fails', function () {
    $broken = apiThread();
    $fine = apiThread();
    $first = apiRow($broken, ApiResponseState::Waiting);
    $second = apiRow($fine, ApiResponseState::Waiting);
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000), function ($thread) use ($broken): void {
        if ($thread->id === $broken->id) {
            throw new RuntimeException('sandbox exploded');
        }
    });

    $this->artisan('yak:sweep-api-requests')->assertSuccessful();

    expect($first->fresh()->state)->toBe(ApiResponseState::Waiting)->and($second->fresh()->state)->toBe(ApiResponseState::Queued);
});
