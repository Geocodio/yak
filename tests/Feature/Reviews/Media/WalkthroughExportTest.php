<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiToolAnswer;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolAnswers;
use App\Services\VideoThemeResolver;
use App\Services\Walkthroughs\WalkthroughExport;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    $this->thread = apiThread();
});

function reviewsG4KeptRequest($thread, array $request = []): ThreadApiRequest
{
    return ThreadApiRequest::factory()->byYak()->create(['thread_id' => $thread->id, 'name' => 'Lists orders', 'is_kept' => true, ...$request]);
}

function reviewsG4AnsweredResponse(ThreadApiRequest $request, array $attributes = []): ThreadApiResponse
{
    return ThreadApiResponse::factory()->create([
        'thread_api_request_id' => $request->id,
        'sent_by' => ApiRequestSender::Yak,
        'path' => '/v1/orders',
        'code_fingerprint' => 'aaaaaaa1111',
        'shown_paths' => ['data.0.status'],
        ...$attributes,
    ]);
}

function reviewsG4WrittenFile($sandboxes, string $name): mixed
{
    $calls = array_values(array_filter($sandboxes->calls, fn (array $call): bool => $call['operation'] === 'exec' && str_ends_with($call['arguments']['command'][2], "/{$name}")));

    return $calls === [] ? null : json_decode($calls[array_key_last($calls)]['arguments']['stdin'], true);
}

it('writes requests and theme in the shape the recorder reads', function (): void {
    $request = reviewsG4KeptRequest($this->thread);
    reviewsG4AnsweredResponse($request, ['parameters' => [['name' => 'status', 'value' => 'open', 'isOn' => true]], 'key_label' => 'Main']);

    app(WalkthroughExport::class)->write($this->thread);

    $sandboxes = app(SandboxManager::class);
    $requests = reviewsG4WrittenFile($sandboxes, 'requests.json');
    $theme = reviewsG4WrittenFile($sandboxes, 'theme.json');

    expect($requests)->toHaveCount(1)
        ->and($requests[0])->toMatchArray(['name' => 'Lists orders', 'method' => 'GET', 'path' => '/v1/orders', 'keyLabel' => 'Main', 'previous' => null])
        ->and($requests[0]['parameters'])->toBe([['name' => 'status', 'value' => 'open', 'isOn' => true]])
        ->and($requests[0]['newest'])->toMatchArray(['status' => 200, 'state' => 'answered', 'body' => '{"data":[]}', 'bodyBytes' => 11, 'isBodyCut' => false, 'contentType' => 'application/json', 'durationMs' => 42, 'codeFingerprint' => 'aaaaaaa1111', 'codeLabel' => 'this branch', 'shownPaths' => ['data.0.status']])
        ->and($requests[0]['newest']['headers'])->toBe([['name' => 'Content-Type', 'value' => 'application/json']])
        ->and($theme)->toHaveKeys(['colors', 'fonts'])
        ->and($theme['colors'])->toHaveKeys(['background', 'surface', 'ink', 'muted', 'accent', 'done'])
        ->and($theme['fonts'])->toHaveKeys(['display', 'body', 'mono']);

    $call = collect($sandboxes->calls)->firstWhere('operation', 'exec');
    expect($call['arguments']['command'])->toBe(['sh', '-c', 'install -d -m 700 ~/.yak/walkthrough && cat > ~/.yak/walkthrough/requests.json.tmp && mv ~/.yak/walkthrough/requests.json.tmp ~/.yak/walkthrough/requests.json'])
        ->and($call['arguments']['timeout'])->toBe(10);
});

it('leaves out requests of a person, hidden requests, other apps and requests nobody answered', function (): void {
    reviewsG4AnsweredResponse(ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id, 'name' => 'Person request', 'is_kept' => true]));
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread, ['name' => 'Hidden', 'is_kept' => false]));
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread, ['name' => 'Other app', 'app' => 'admin']));
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread, ['name' => 'Failed']), ['state' => ApiResponseState::Failed]);
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread, ['name' => 'Included']));

    expect(array_column(app(WalkthroughExport::class)->requests($this->thread), 'name'))->toBe(['Included']);
});

it('previous skips a response made with the same code', function (): void {
    $request = reviewsG4KeptRequest($this->thread);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'base:1234567890abcdef', 'response_body' => '{"old":true}']);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'bbbbbbb2222', 'response_body' => '{"same":1}']);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'bbbbbbb2222', 'response_body' => '{"newest":1}']);

    $exported = app(WalkthroughExport::class)->requests($this->thread)[0];

    expect($exported['newest']['body'])->toBe('{"newest":1}')
        ->and($exported['previous']['body'])->toBe('{"old":true}')
        ->and($exported['previous']['codeLabel'])->toBe('default branch 1234567');
});

it('labels the code by its fingerprint', function (?string $fingerprint, string $label): void {
    expect(app(WalkthroughExport::class)->codeLabel($fingerprint))->toBe($label);
})->with([
    ['base:abcdef0123456789', 'default branch abcdef0'],
    ['abcdef0123456789', 'this branch'],
    ['working tree', 'this branch'],
    [null, 'this branch'],
]);

it('exports a body that holds a redaction exactly as stored', function (): void {
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread), ['response_body' => '{"token":"[redacted]"}']);

    expect(app(WalkthroughExport::class)->requests($this->thread)[0]['newest']['body'])->toBe('{"token":"[redacted]"}');
});

it('never exports cookies, authorization headers or secret-looking query parameters', function (): void {
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread), [
        'path' => '/v1/orders?api_key=abc123&page=2&X-Signature=zzz',
        'parameters' => [
            ['name' => 'api_key', 'value' => 'abc123', 'isOn' => true],
            ['name' => 'Access_TOKEN', 'value' => 'tok', 'isOn' => true],
            ['name' => 'client-secret', 'value' => 's', 'isOn' => true],
            ['name' => 'password', 'value' => 'p', 'isOn' => true],
            ['name' => 'page', 'value' => '2', 'isOn' => true],
        ],
        'response_headers' => json_encode([
            ['name' => 'Content-Type', 'value' => 'application/json'],
            ['name' => 'Set-Cookie', 'value' => 'session=secret'],
            ['name' => 'cookie', 'value' => 'a=b'],
            ['name' => 'AUTHORIZATION', 'value' => 'Bearer x'],
            ['name' => 'Proxy-Authorization', 'value' => 'Basic y'],
        ]),
    ]);

    app(WalkthroughExport::class)->write($this->thread);
    $json = json_encode(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'));
    $exported = reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json')[0];

    expect($json)->not->toContain('abc123')->not->toContain('session=secret')->not->toContain('Bearer')->not->toContain('Basic y')
        ->and($exported['path'])->toBe('/v1/orders?api_key=[redacted]&page=2&X-Signature=[redacted]')
        ->and(array_column($exported['parameters'], 'value'))->toBe(['[redacted]', '[redacted]', '[redacted]', '[redacted]', '2'])
        ->and(array_column($exported['newest']['headers'], 'name'))->toBe(['Content-Type']);
});

it('reports a failed write and never raises it', function (): void {
    Log::spy();
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread));
    app(SandboxManager::class)->queueExecResult(new RuntimeException('sandbox is gone'));

    app(WalkthroughExport::class)->write($this->thread);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, "thread {$this->thread->id}") && str_contains($message, 'sandbox is gone'))->once();
});

it('writes before the recording turn starts, and a failed write does not stop the turn', function (bool $fails): void {
    Log::spy();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();
    [$thread, $task] = threadWithTask();
    $thread->update(['branch' => 'yak/work', 'sandbox_container' => 'yak-thread-x', 'sandbox_state' => ThreadSandboxState::Running, 'walkthrough_requested_at' => now()]);
    ThreadRepository::factory()->withPullRequest(5)->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'role' => RepositoryRole::Primary]);
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($thread));

    if ($fails) {
        app(SandboxManager::class)->queueExecResult(new RuntimeException('sandbox is gone'));
    }

    app(WalkthroughTurn::class)->startAfterPullRequest($thread);

    $execs = collect(app(SandboxManager::class)->calls)->where('operation', 'exec');
    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and($execs->count())->toBe(2)
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'pushRecorder')->count())->toBe(1)
        ->and(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toHaveCount(1);
})->with([false, true]);

it('a kept send that is answered during the recording rewrites the file', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => WalkthroughTurn::SOURCE, 'intent' => WalkthroughTurn::INTENT]);
    $response = reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread));

    app(ApiToolAnswer::class)->send($response);

    expect(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toHaveCount(1);
});

it('a kept send outside the recording writes nothing', function (): void {
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);

    app(ApiToolAnswer::class)->send(reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread)));

    expect(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toBeNull();
});

it('a recording turn that a person starts gets the export once its sandbox is awake, and its answers rewrite it', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn', 'interrupt')->byDefault();
    [$thread] = threadWithTask();
    $thread->update(['sandbox_container' => 'yak-thread-y', 'sandbox_state' => ThreadSandboxState::Running]);
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($thread));

    app(ThreadMessageSender::class)->send($thread->refresh(), User::factory()->create(), new ThreadMessageInput('Record', null, 'record_walkthrough', null, MessageDelivery::Steer, null));

    expect(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toBeNull();

    app(ThreadTurns::class)->prepare(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail());

    expect(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toHaveCount(1)
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'pushRecorder')->count())->toBe(1);

    $before = count(app(SandboxManager::class)->calls);
    app(ApiToolAnswer::class)->send(reviewsG4AnsweredResponse(reviewsG4KeptRequest($thread, ['name' => 'Second'])));

    expect(count(app(SandboxManager::class)->calls))->toBeGreaterThan($before)
        ->and(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toHaveCount(2);
});

it('writes the export before Claude is answered', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => WalkthroughTurn::SOURCE, 'intent' => WalkthroughTurn::INTENT]);
    $order = [];
    $this->mock(YakToolAnswers::class)->shouldReceive('answer')->once()->andReturnUsing(function () use (&$order): void {
        $order = [...$order, ...array_fill(0, collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->count(), 'export'), 'answer'];
    });
    $response = reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread));

    app(ApiToolAnswer::class)->send($response);

    expect($order)->toBe(['export', 'export', 'answer']);
});

it('a failing export never stops the answer, the discard or the turn', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => WalkthroughTurn::SOURCE, 'intent' => WalkthroughTurn::INTENT]);
    $this->mock(VideoThemeResolver::class)->shouldReceive('resolve')->andThrow(new RuntimeException('theme broke'));
    $this->mock(YakToolAnswers::class)->shouldReceive('answer')->twice();
    Log::spy();
    $hidden = reviewsG4KeptRequest($this->thread, ['name' => 'Hidden']);
    $hidden->update(['is_kept' => false]);
    $response = reviewsG4AnsweredResponse($hidden);

    app(ApiToolAnswer::class)->send($response);
    expect(ThreadApiRequest::query()->whereKey($hidden->id)->exists())->toBeFalse();

    $kept = reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread));
    app(ApiToolAnswer::class)->send($kept);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'theme broke'))->atLeast()->once();

    app(WalkthroughExport::class)->write($this->thread);
});

it('the real answer path rewrites the export during a recording', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => WalkthroughTurn::SOURCE, 'intent' => WalkthroughTurn::INTENT]);
    $response = ThreadApiResponse::factory()->inState(ApiResponseState::Sending)->create(['thread_api_request_id' => reviewsG4KeptRequest($this->thread)->id, 'sent_by' => ApiRequestSender::Yak, 'path' => '/v1/orders', 'client_key' => '00000000-0000-4000-8000-000000000009']);

    app(ApiRequests::class)->conclude($response, ApiResponseState::Sending, ApiResponseState::Answered, ['status' => 200, 'response_body' => '{}', 'body_bytes' => 2]);

    expect(reviewsG4WrittenFile(app(SandboxManager::class), 'requests.json'))->toHaveCount(1);
});

it('uses the default branch response as previous, also when it was sent after the new one', function (): void {
    $request = reviewsG4KeptRequest($this->thread);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'old-code', 'response_body' => 'older']);
    $new = reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'new-code', 'response_body' => 'new']);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'base:0123456789abcdef0123456789abcdef01234567', 'response_body' => 'base']);

    $exported = app(WalkthroughExport::class)->requests($this->thread)[0];

    expect($exported['newest']['body'])->toBe('new')
        ->and($exported['newest']['codeFingerprint'])->toBe($new->code_fingerprint)
        ->and($exported['previous']['body'])->toBe('base')
        ->and($exported['previous']['codeLabel'])->toBe('default branch 0123456');
});

it('uses the default branch response as previous when it was sent before the new one', function (): void {
    $request = reviewsG4KeptRequest($this->thread);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'base:0123456789abcdef0123456789abcdef01234567', 'response_body' => 'base']);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'new-code', 'response_body' => 'new']);

    $exported = app(WalkthroughExport::class)->requests($this->thread)[0];

    expect($exported['newest']['body'])->toBe('new')
        ->and($exported['previous']['body'])->toBe('base');
});

it('a request with only a default branch response is not exported', function (): void {
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread), ['code_fingerprint' => 'base:0123456789abcdef0123456789abcdef01234567']);

    expect(app(WalkthroughExport::class)->requests($this->thread))->toBe([]);
});

it('does not pair a default branch response with another method or path', function (): void {
    $request = reviewsG4KeptRequest($this->thread);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'base:0123456789abcdef0123456789abcdef01234567', 'path' => '/v1/other']);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'old-code', 'method' => 'POST']);
    reviewsG4AnsweredResponse($request, ['code_fingerprint' => 'new-code']);

    expect(app(WalkthroughExport::class)->requests($this->thread)[0]['previous'])->toBeNull();
});

it('a held lock logs and never throws', function (): void {
    Log::spy();
    reviewsG4AnsweredResponse(reviewsG4KeptRequest($this->thread));
    $lock = Cache::lock("walkthrough-export:{$this->thread->id}", 30);
    $lock->get();
    // The clock is faked, so the ten seconds of waiting pass at once.
    app(WalkthroughExport::class)->write($this->thread);
    $lock->release();

    expect(collect(app(SandboxManager::class)->calls)->where('operation', 'exec'))->toBeEmpty();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, "thread {$this->thread->id}"))->once();
});
