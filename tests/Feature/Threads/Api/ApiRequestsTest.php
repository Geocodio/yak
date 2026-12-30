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
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    $this->requests = app(ApiRequests::class);
    $this->person = User::factory()->create();
    $this->send = fn (Thread $thread, array $input = [], ?User $person = null, ?ThreadApiRequest $request = null): ThreadApiResponse => app(ApiRequests::class)->send($thread, apiInput($input), $person ?? $this->person, (string) Str::uuid(), $request);
});

it('adds a response to a person own request, and to the request of another person when nothing changed', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $own = ($this->send)($thread)->request;
    ($this->send)($thread, ['path' => '/v2/other'], request: $own);
    $other = User::factory()->create();

    // The newest send and an earlier one both count as unchanged.
    ($this->send)($thread, ['path' => '/v2/other'], $other, $own->fresh());
    DB::enableQueryLog();
    ($this->send)($thread, person: $other, request: $own->fresh());
    $compared = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_starts_with($query, 'select') && preg_match('/[`"]thread_api_request_id[`"] = /', $query) === 1);
    DB::disableQueryLog();

    expect(ThreadApiRequest::count())->toBe(1)
        ->and($own->responses()->count())->toBe(4)
        ->and($compared)->not->toBeEmpty()
        ->and($compared->contains(fn (string $query): bool => str_contains($query, 'response_body') || str_contains($query, '*')))->toBeFalse();
});

it('makes a copy when a person changes the request of another sender and leaves the original alone', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $original = ($this->send)($thread)->request;
    $other = User::factory()->create();
    $this->travel(1)->minutes();

    $copy = ($this->send)($thread, ['path' => '/v2/changed', 'parameters' => [['name' => 'limit', 'value' => '5', 'isOn' => true], ['name' => 'off', 'value' => 'x', 'isOn' => false]]], $other, $original)->request;

    expect($copy->id)->not->toBe($original->id)
        ->and($copy->source_request_id)->toBe($original->id)
        ->and($copy->created_by_user_id)->toBe($other->id)
        ->and($copy->name)->toBe('/v2/changed, limit 5')
        ->and($original->responses()->count())->toBe(1)
        ->and($original->fresh()->updated_at->eq($original->updated_at))->toBeTrue();

    $named = $this->requests->send($thread, apiInput(), $this->person, (string) Str::uuid(), null, $original)->request;

    expect($named->source_request_id)->toBe($original->id)->and($named->id)->not->toBe($original->id);
});

it('returns the same response for the same client key and queues one job', function (): void {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $thread = apiThread();
    $key = '00000000-0000-4000-8000-000000000100';

    $first = $this->requests->send($thread, apiInput(), $this->person, $key);
    $second = $this->requests->send($thread, apiInput(), $this->person, $key);

    expect($second->id)->toBe($first->id)->and(ThreadApiResponse::count())->toBe(1)
        ->and(fn () => $this->requests->send($thread, apiInput(), $this->person, 'not-a-uuid'))->toThrow(InvalidArgumentException::class, 'The client key must be a UUID.');
    Queue::assertPushed(SendApiRequestJob::class, 1);
});

it('refuses the 201st request and still sends one of the 200', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    // One insert: 200 saved models are slow on MariaDB.
    ThreadApiRequest::query()->insert(array_map(fn (int $number): array => ['public_id' => sprintf('r%07d', $number), 'thread_id' => $thread->id, 'app' => 'default', 'name' => 'Filler', 'created_by' => 'person', 'created_by_user_id' => $this->person->id, 'created_at' => now(), 'updated_at' => now()], range(1, 200)));
    $own = ThreadApiRequest::query()->where('public_id', 'r0000001')->sole();

    expect(fn () => ($this->send)($thread))->toThrow(ApiRequestRefused::class, 'This thread has 200 requests. Delete some first.');

    ($this->send)($thread, request: $own);

    expect(ThreadApiRequest::count())->toBe(200)->and(ThreadApiResponse::count())->toBe(1);
});

it('refuses to send from a thread that cannot reach its app', function (Closure $make, string $sentence): void {
    wakerAnswers(PreviewWakeOutcome::waking());

    expect(fn () => ($this->send)($make()))->toThrow(ApiRequestRefused::class, $sentence);
    expect(ThreadApiResponse::count())->toBe(0);
})->with([
    'closed' => [fn () => Thread::factory()->closed()->create(), 'This thread is closed. You can read the responses, but not send.'],
    'on a computer' => [fn () => Thread::factory()->ownedByDevice()->create(), 'This thread runs on your computer. Teleport it up to send requests.'],
    'sandbox not created yet' => [fn () => Thread::factory()->create(['sandbox_state' => 'none']), 'The sandbox is not created yet. Send the request when the preview is ready.'],
    'sandbox being removed' => [fn () => Thread::factory()->create(['sandbox_state' => 'destroying']), 'Restoring starts with fresh data, so old ids may not work.'],
    'sandbox removed' => [fn () => Thread::factory()->destroyed()->create(), 'Restoring starts with fresh data, so old ids may not work.'],
]);

it('waits for a preview that is not ready and queues when the dev server becomes ready', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $response = ($this->send)($thread);

    expect($response->state)->toBe(ApiResponseState::Waiting);
    Queue::assertNothingPushed();

    queueHealthyPreview();
    app(ThreadPreviewDevServer::class)->ensureStarted($thread);

    expect($response->fresh()->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $response->id);
});

it('never leaves a row waiting when the dev server becomes ready while the row is created', function (bool $isReadyAtTheCheck): void {
    $thread = apiThread();
    wakerAnswers(
        $isReadyAtTheCheck ? PreviewWakeOutcome::ready('10.0.0.7', 3000) : PreviewWakeOutcome::waking(),
        $isReadyAtTheCheck ? null : fn () => ApiRequests::previewStateChanged($thread, 'ready'),
    );

    expect(($this->send)($thread)->state)->toBe(ApiResponseState::Queued);
    Queue::assertPushed(SendApiRequestJob::class, 1);
})->with(['ready before the check' => true, 'ready during the wake' => false]);

it('does not send a changing request that waited more than a minute, but sends a read of any age', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $tooOld = ($this->send)($thread, ['method' => 'POST']);
    $read = ($this->send)($thread);
    $this->travel(1)->seconds();
    $justInTime = ($this->send)($thread, ['method' => 'POST']);
    $this->travel(60)->seconds();

    $this->requests->resumeWaiting($thread);

    expect($justInTime->fresh()->state)->toBe(ApiResponseState::Queued)
        ->and($read->fresh()->state)->toBe(ApiResponseState::Queued)
        ->and($tooOld->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($tooOld->fresh()->error)->toBe('The app is ready now. Send this request again if you still want it.');
});

it('ends waiting rows when the preview cannot start', function (Closure $happen, string $sentence): void {
    $thread = apiThread();
    $response = apiRow($thread, ApiResponseState::Waiting);

    $happen($thread);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)->and($response->fresh()->error)->toBe($sentence);
})->with(function (): array {
    $state = fn (string $state): Closure => fn (Thread $thread) => ApiRequests::previewStateChanged($thread, $state);
    $wake = fn (Closure $outcome): Closure => function (Thread $thread) use ($outcome): void {
        wakerAnswers($outcome());
        app(ApiRequests::class)->advance($thread);
    };

    return [
        'the start fails' => [$state('failing'), 'The app did not start, so the request was not sent.'],
        'no settings' => [$state('no_manifest'), 'This branch has no preview settings, so the request was not sent.'],
        'bad settings' => [$state('invalid_manifest'), 'The preview settings are not valid, so the request was not sent.'],
        'the wake finds a closed thread' => [$wake(fn () => PreviewWakeOutcome::closed()), 'This thread is closed. The request was not sent.'],
        'the wake finds a computer' => [$wake(fn () => PreviewWakeOutcome::localMachine()), 'This thread runs on your computer. Teleport it up to send requests.'],
        'the wake finds no sandbox' => [$wake(fn () => PreviewWakeOutcome::destroyed()), 'Restoring starts with fresh data, so old ids may not work.'],
        'the wake finds no settings' => [$wake(fn () => PreviewWakeOutcome::noManifest()), 'This branch has no preview settings, so the request was not sent.'],
        'the wake finds a failing app' => [$wake(fn () => PreviewWakeOutcome::failing('boom')), 'The app did not start, so the request was not sent.'],
    ];
});

it('ends the row also when the change cannot be broadcast', function (): void {
    $thread = apiThread();
    $response = apiRow($thread, ApiResponseState::Waiting);
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andThrow(new RuntimeException('redis down'));

    ApiRequests::previewStateChanged($thread, 'failing');

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed);
});

it('ends every row of a closing thread and stops what was sending, whatever fails on the way', function (bool $isBroadcastDown): void {
    $thread = apiThread();
    $waiting = apiRow($thread, ApiResponseState::Waiting);
    $queued = apiRow($thread, ApiResponseState::Queued);
    $sending = apiRow($thread, ApiResponseState::Sending, ['method' => 'POST']);
    $reading = apiRow($thread, ApiResponseState::Sending);
    $curl = $this->mock(SandboxCurl::class);
    $curl->shouldReceive('cancel')->once()->with(Mockery::type(Thread::class), $sending->public_id, 5)->andThrow(new RuntimeException('sandbox gone'));
    $curl->shouldReceive('cancel')->once()->with(Mockery::type(Thread::class), $reading->public_id, 5);

    if ($isBroadcastDown) {
        $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andThrow(new RuntimeException('redis down'));
        app(ApiRequests::class)->failForClosedThread($thread);
    } else {
        app(ThreadCloser::class)->close($thread->fresh(), 'manual');
    }

    expect($waiting->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($queued->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($queued->fresh()->error)->toBe('This thread was closed before the request was sent.')
        ->and($sending->fresh()->error)->toBe('This thread was closed while the request was being sent. The app may still have done the work.')
        ->and($reading->fresh()->error)->toBe('This thread was closed while the request was being sent.');
})->with(['the thread is closed' => false, 'the broadcast is down' => true]);

it('cancels a send, stops curl for it and drops its late result', function (): void {
    $thread = apiThread();
    $sending = apiRow($thread, ApiResponseState::Sending, ['method' => 'DELETE']);
    $queued = apiRow($thread, ApiResponseState::Queued);
    $done = apiRow($thread, ApiResponseState::Answered);
    $this->mock(SandboxCurl::class)->shouldReceive('cancel')->once()->with(Mockery::type(Thread::class), $sending->public_id);
    $requests = app(ApiRequests::class);

    $requests->cancel($queued);
    $requests->cancel($sending);
    $requests->cancel($done);

    expect($queued->fresh()->error)->toBe('Canceled.')
        ->and($sending->fresh()->error)->toBe('Canceled. The app may still have done the work.')
        ->and($done->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and($requests->conclude($sending, ApiResponseState::Sending, ApiResponseState::Answered))->toBeFalse()
        ->and($sending->fresh()->state)->toBe(ApiResponseState::Canceled);
});

it('lets at most 3 sends run in a thread and starts the oldest queued row first', function (): void {
    $thread = apiThread();
    $queued = collect(range(1, 4))->map(fn () => apiRow($thread, ApiResponseState::Queued));
    $elsewhere = apiRow(apiThread(), ApiResponseState::Queued);

    expect($this->requests->claim($queued[3]))->toBeFalse()
        ->and($this->requests->claim($elsewhere))->toBeTrue()
        ->and($this->requests->claim($queued[2]))->toBeTrue()
        ->and($this->requests->claim($queued[3]))->toBeFalse()
        ->and($this->requests->claim($queued[0]))->toBeTrue()
        ->and($this->requests->claim($queued[1]))->toBeTrue()
        ->and($queued[3]->fresh()->state)->toBe(ApiResponseState::Queued);
});

it('starts only the queued rows that fit when a send frees a place', function (): void {
    $thread = apiThread();
    $sending = collect(range(1, 3))->map(fn () => apiRow($thread, ApiResponseState::Sending));
    $queued = collect(range(1, 3))->map(fn () => apiRow($thread, ApiResponseState::Queued));
    $this->mock(SandboxCurl::class)->shouldReceive('cancel');

    app(ApiRequests::class)->cancel($sending[0]);
    app(ApiRequests::class)->cancel($sending[1]);

    $pushed = Queue::pushed(SendApiRequestJob::class)->map(fn (SendApiRequestJob $job): int => $job->responseId)->unique()->sort()->values()->all();

    expect($pushed)->toBe([$queued[0]->id, $queued[1]->id]);
});

it('adds a send of Claude to its request with the same name and never to a request of a person', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $thread = apiThread();
    $personRequest = ($this->send)($thread)->request;
    $run = TaskRun::factory()->create()->id;
    $send = fn () => $this->requests->sendForYak($thread, apiInput(), $personRequest->name, 200, $run, (string) Str::uuid());

    $first = $send();
    $second = $send();

    expect($first->thread_api_request_id)->not->toBe($personRequest->id)
        ->and($second->thread_api_request_id)->toBe($first->thread_api_request_id)
        ->and($first->expected_status)->toBe(200)
        ->and($first->task_run_id)->toBe($run)
        ->and($first->request->created_by->value)->toBe('yak')
        ->and($personRequest->responses()->count())->toBe(1);
});

it('cancels what is still going when it deletes a request', function (): void {
    $sending = apiRow(apiThread(), ApiResponseState::Sending);
    $this->mock(SandboxCurl::class)->shouldReceive('cancel')->once();

    app(ApiRequests::class)->delete($sending->request);

    expect(ThreadApiRequest::count())->toBe(0)->and(ThreadApiResponse::count())->toBe(0);
});

it('tells the thread and its parent that requests changed, without any of their content', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $parent = apiThread();
    $thread = apiThread();
    $thread->forceFill(['parent_thread_id' => $parent->id])->save();
    $published = [];
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andReturnUsing(function (int $threadId, string $type, array $data = []) use (&$published): array {
        $published[] = [$threadId, $type, $data];

        return ['sequence' => 0, 'type' => $type, 'data' => [], 'createdAt' => ''];
    });

    ($this->send)($thread);

    expect($published)->toBe([[$thread->id, 'api_requests.changed', []], [$parent->id, 'api_requests.changed', []]]);
});

it('leaves a request waiting while the expired health check of the app is renewed', function (): void {
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    $this->travel(31)->seconds();

    expect(($this->send)($thread)->state)->toBe(ApiResponseState::Waiting);
    Queue::assertNotPushed(SendApiRequestJob::class);
});
