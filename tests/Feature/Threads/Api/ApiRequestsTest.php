<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Exceptions\ApiRequestRefused;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\User;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    $this->requests = app(ApiRequests::class);
    $this->person = User::factory()->create();
});

it('adds a response to a person own request and to an unchanged one', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $thread = apiThread();
    $first = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000001');
    $own = $first->request;

    $second = $this->requests->send($thread, apiInput(['path' => '/v2/other']), $this->person, '00000000-0000-4000-8000-000000000002', $own);

    expect($second->thread_api_request_id)->toBe($own->id)->and(ThreadApiRequest::count())->toBe(1);

    $other = User::factory()->create();
    $same = $this->requests->send($thread, apiInput(['path' => '/v2/other']), $other, '00000000-0000-4000-8000-000000000003', $own->fresh());

    expect($same->thread_api_request_id)->toBe($own->id)->and(ThreadApiRequest::count())->toBe(1);
});

it('makes a copy when a person changes another sender request and leaves the original alone', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $thread = apiThread();
    $original = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000001')->request;
    $other = User::factory()->create();

    $copy = $this->requests->send($thread, apiInput(['path' => '/v2/changed', 'parameters' => [['name' => 'limit', 'value' => '5', 'isOn' => true]]]), $other, '00000000-0000-4000-8000-000000000002', $original);

    expect($copy->request->id)->not->toBe($original->id)
        ->and($copy->request->source_request_id)->toBe($original->id)
        ->and($copy->request->created_by_user_id)->toBe($other->id)
        ->and($copy->request->name)->toBe('/v2/changed, limit 5')
        ->and($original->responses()->count())->toBe(1)
        ->and($original->fresh()->updated_at->eq($original->updated_at))->toBeTrue();
});

it('returns the same response for the same client key and queues one job', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $thread = apiThread();

    $first = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000100');
    $second = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000100');

    expect($second->id)->toBe($first->id)->and(ThreadApiResponse::count())->toBe(1);
    Queue::assertPushed(SendApiRequestJob::class, 1);
});

it('refuses the 201st request with the sentence of the design', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    ThreadApiRequest::factory()->count(199)->create(['thread_id' => $thread->id]);
    $own = ThreadApiRequest::factory()->create(['thread_id' => $thread->id, 'created_by_user_id' => $this->person->id]);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $own->id]);

    expect(fn () => $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000201'))->toThrow(ApiRequestRefused::class, 'This thread has 200 requests. Delete some first.');

    $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000101', $own);

    expect(ThreadApiRequest::count())->toBe(200);
});

it('refuses a closed thread, a thread on a computer and a sandbox that is not there', function (Closure $make, string $sentence) {
    wakerAnswers(PreviewWakeOutcome::waking());

    expect(fn () => $this->requests->send($make(), apiInput(), $this->person, '00000000-0000-4000-8000-000000000102'))->toThrow(ApiRequestRefused::class, $sentence);
    expect(ThreadApiResponse::count())->toBe(0);
})->with([
    'closed' => [fn () => Thread::factory()->closed()->create(), 'This thread is closed. You can read the responses, but not send.'],
    'on a computer' => [fn () => Thread::factory()->ownedByDevice()->create(), 'This thread runs on your computer. Teleport it up to send requests.'],
    'sandbox not created yet' => [fn () => Thread::factory()->create(['sandbox_state' => 'none']), 'The sandbox is not created yet. Send the request when the preview is ready.'],
    'sandbox removed' => [fn () => Thread::factory()->destroyed()->create(), 'Restoring starts with fresh data, so old ids may not work.'],
]);

it('waits for a preview that is not ready, wakes it once and queues no job', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();

    $response = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000102');

    expect($response->state)->toBe(ApiResponseState::Waiting);
    Queue::assertNothingPushed();
});

it('queues a waiting GET when the dev server becomes ready', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $response = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000102');
    queueHealthyPreview();

    app(ThreadPreviewDevServer::class)->ensureStarted($thread);

    expect($response->fresh()->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $response->id);
});

it('never leaves a row waiting when the dev server becomes ready while the row is created', function (string $when) {
    $thread = apiThread();
    $ready = fn () => ApiRequests::previewStateChanged($thread, 'ready');

    wakerAnswers($when === 'before the check' ? PreviewWakeOutcome::ready('10.0.0.7', 3000) : PreviewWakeOutcome::waking(), $when === 'during the wake' ? $ready : null);
    $response = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000102');

    expect($response->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class, 1);
})->with(['before the check', 'during the wake']);

it('sends a waiting POST that is 59 seconds old and fails one that is 61 seconds old', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $recent = $this->requests->send($thread, apiInput(['method' => 'POST']), $this->person, '00000000-0000-4000-8000-000000000103');
    $this->travel(2)->seconds();
    $old = $this->requests->send($thread, apiInput(['method' => 'POST']), $this->person, '00000000-0000-4000-8000-000000000202');
    $this->travelBack();
    // A slow runner must not let the 59 seconds pass the minute before the check.
    $this->freezeTime();
    ThreadApiResponse::query()->whereKey($old->id)->update(['created_at' => now()->subSeconds(61)]);
    ThreadApiResponse::query()->whereKey($recent->id)->update(['created_at' => now()->subSeconds(59)]);

    $this->requests->resumeWaiting($thread);

    expect($recent->fresh()->state)->toBe(ApiResponseState::Queued)
        ->and($old->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($old->fresh()->error)->toBe('The app is ready now. Send this request again if you still want it.');
});

it('fails waiting rows when the cold start fails or the settings are missing', function (string $state, string $sentence) {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $response = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000102');

    ApiRequests::previewStateChanged($thread, $state);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)->and($response->fresh()->error)->toBe($sentence);
})->with([
    ['failing', 'The app did not start, so the request was not sent.'],
    ['no_manifest', 'This branch has no preview settings, so the request was not sent.'],
    ['invalid_manifest', 'The preview settings are not valid, so the request was not sent.'],
]);

it('fails waiting and sending rows when the thread closes', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $waiting = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000104');
    $sending = apiRow($thread, ApiResponseState::Sending, ['method' => 'POST']);

    $this->mock(SandboxCurl::class)->shouldReceive('cancel')->once()->with(Mockery::type(Thread::class), $sending->public_id, 5)->andThrow(new RuntimeException('sandbox gone'));

    app(ThreadCloser::class)->close($thread->fresh(), 'manual');

    expect($waiting->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($sending->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($sending->fresh()->error)->toContain('The app may still have done the work.');
});

it('never breaks the state of the dev server when the waiting rows cannot follow it', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $response = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000102');
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andThrow(new RuntimeException('redis down'));

    ApiRequests::previewStateChanged($thread, 'failing');

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed);
});

it('ends every row and still stops curl when closing cannot broadcast', function () {
    $thread = apiThread();
    $queued = apiRow($thread, ApiResponseState::Queued);
    $sending = apiRow($thread, ApiResponseState::Sending);
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andThrow(new RuntimeException('redis down'));
    $this->mock(SandboxCurl::class)->shouldReceive('cancel')->once()->with(Mockery::type(Thread::class), $sending->public_id, 5);

    app(ApiRequests::class)->failForClosedThread($thread);

    expect($queued->fresh()->state)->toBe(ApiResponseState::Failed)->and($sending->fresh()->state)->toBe(ApiResponseState::Failed);
});

it('drops the result of a send that was canceled and does nothing for a final row', function () {
    $thread = apiThread();
    $mock = $this->mock(SandboxCurl::class);
    $mock->shouldReceive('cancel')->once()->with(Mockery::type(Thread::class), 'abcd1234');
    $sending = apiRow($thread, ApiResponseState::Sending, ['public_id' => 'abcd1234', 'method' => 'DELETE']);
    $done = apiRow($thread, ApiResponseState::Answered, ['status' => 200]);

    app(ApiRequests::class)->cancel($sending);
    app(ApiRequests::class)->cancel($done);

    expect($sending->fresh()->state)->toBe(ApiResponseState::Canceled)
        ->and($sending->fresh()->error)->toBe('Canceled. The app may still have done the work.')
        ->and($done->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and(app(ApiRequests::class)->conclude($sending, ApiResponseState::Sending, ApiResponseState::Answered))->toBeFalse()
        ->and($sending->fresh()->state)->toBe(ApiResponseState::Canceled);
});

it('does not stop curl for a row that never started', function () {
    $this->mock(SandboxCurl::class)->shouldNotReceive('cancel');
    $thread = apiThread();
    $queued = apiRow($thread, ApiResponseState::Queued);

    app(ApiRequests::class)->cancel($queued);

    expect($queued->fresh()->state)->toBe(ApiResponseState::Canceled)->and($queued->fresh()->error)->toBe('Canceled.');
});

it('lets at most 3 sends run in a thread and starts the oldest queued row first', function () {
    $thread = apiThread();
    $other = apiThread();
    $queued = collect(range(1, 4))->map(fn () => apiRow($thread, ApiResponseState::Queued));
    $elsewhere = apiRow($other, ApiResponseState::Queued);

    expect($this->requests->claim($queued[3]))->toBeFalse()
        ->and($this->requests->claim($elsewhere))->toBeTrue()
        ->and($this->requests->claim($queued[2]))->toBeTrue()
        ->and($this->requests->claim($queued[3]))->toBeFalse()
        ->and($this->requests->claim($queued[0]))->toBeTrue()
        ->and($this->requests->claim($queued[1]))->toBeTrue()
        ->and($queued[3]->fresh()->state)->toBe(ApiResponseState::Queued);
});

it('starts the queued rows that fit when sends end at the same time', function () {
    $thread = apiThread();
    $sending = collect(range(1, 3))->map(fn () => apiRow($thread, ApiResponseState::Sending));
    $queued = collect(range(1, 4))->map(fn () => apiRow($thread, ApiResponseState::Queued));
    $this->mock(SandboxCurl::class)->shouldReceive('cancel');

    app(ApiRequests::class)->cancel($sending[0]);
    app(ApiRequests::class)->cancel($sending[1]);

    $pushed = Queue::pushed(SendApiRequestJob::class)->map(fn (SendApiRequestJob $job): int => $job->responseId)->unique()->sort()->values()->all();

    expect($pushed)->toBe([$queued[0]->id, $queued[1]->id]);

    foreach ($queued as $row) {
        app(ApiRequests::class)->claim($row);
    }

    expect(ThreadApiResponse::query()->where('thread_id', $thread->id)->where('state', ApiResponseState::Sending->value)->count())->toBe(3);
});

it('adds a response to the request of Yak with the same name and never changes a request of a person', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $personRequest = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000105')->request;

    $run = TaskRun::factory()->create()->id;
    $first = $this->requests->sendForYak($thread, apiInput(), $personRequest->name, 200, $run, '00000000-0000-4000-8000-000000000106');
    $second = $this->requests->sendForYak($thread, apiInput(), $personRequest->name, 200, $run, '00000000-0000-4000-8000-000000000107');

    expect($first->thread_api_request_id)->not->toBe($personRequest->id)
        ->and($second->thread_api_request_id)->toBe($first->thread_api_request_id)
        ->and($first->expected_status)->toBe(200)
        ->and($first->task_run_id)->toBe($run)
        ->and($first->request->created_by->value)->toBe('yak')
        ->and($personRequest->responses()->count())->toBe(1);
});

it('cancels what is going and deletes a request, and renames one', function () {
    $thread = apiThread();
    $this->mock(SandboxCurl::class)->shouldReceive('cancel')->once();
    $sending = apiRow($thread, ApiResponseState::Sending);

    $this->requests->rename($sending->request, '  Look up  ');
    expect($sending->request->fresh()->name)->toBe('Look up');

    app(ApiRequests::class)->delete($sending->request);

    expect(ThreadApiRequest::count())->toBe(0)->and(ThreadApiResponse::count())->toBe(0);
});

it('sends again an earlier response of a request without making a copy', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $thread = apiThread();
    $own = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000001')->request;
    $this->requests->send($thread, apiInput(['path' => '/v2/other']), $this->person, '00000000-0000-4000-8000-000000000002', $own);
    $other = User::factory()->create();

    $again = $this->requests->send($thread, apiInput(), $other, '00000000-0000-4000-8000-000000000003', $own->fresh());

    expect($again->thread_api_request_id)->toBe($own->id)->and(ThreadApiRequest::count())->toBe(1);
});

it('compares an unchanged send without reading any response body', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $thread = apiThread();
    $original = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000001')->request;
    $original->responses()->update(['response_body' => str_repeat('x', 1000)]);
    $other = User::factory()->create();

    DB::enableQueryLog();
    $same = $this->requests->send($thread, apiInput(), $other, '00000000-0000-4000-8000-000000000002', $original->fresh());
    $selects = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_starts_with($query, 'select') && preg_match('/[`"]thread_api_request_id[`"] = /', $query) === 1);
    DB::disableQueryLog();

    expect($same->thread_api_request_id)->toBe($original->id)
        ->and($selects)->not->toBeEmpty()
        ->and($selects->contains(fn (string $query): bool => str_contains($query, 'response_body') || str_contains($query, '*')))->toBeFalse();
});

it('tells the parent thread too when a sub-thread request changes', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $parent = apiThread();
    $thread = apiThread();
    $thread->forceFill(['parent_thread_id' => $parent->id])->save();
    $published = [];
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andReturnUsing(function (int $threadId, string $type) use (&$published): array {
        $published[] = [$threadId, $type];

        return ['sequence' => 0, 'type' => $type, 'data' => [], 'createdAt' => ''];
    });

    app(ApiRequests::class)->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000001');

    expect($published)->toContain([$thread->id, 'api_requests.changed'], [$parent->id, 'api_requests.changed']);
});

it('leaves a request waiting while the expired health check of the app is renewed', function () {
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    $this->travel(31)->seconds();

    $response = $this->requests->send($thread, apiInput(), $this->person, '00000000-0000-4000-8000-000000000001');

    expect($response->state)->toBe(ApiResponseState::Waiting);
    Queue::assertNotPushed(SendApiRequestJob::class);
});
