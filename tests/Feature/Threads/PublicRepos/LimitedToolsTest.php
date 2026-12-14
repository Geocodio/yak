<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Events\ThreadEventBroadcast;
use App\Jobs\Connections\CallConnectionJob;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ThreadConnections;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\PublicRepos\LimitCardPublisher;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\YakToolRouter;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function limitedThread(array $attributes = []): Thread
{
    $repository = Repository::query()->where('slug', 'acme/open')->first() ?? Repository::factory()->public()->create(['slug' => 'acme/open']);

    return Thread::factory()->create(['repo' => $repository->slug, ...$attributes]);
}

function callLimitedTool(Thread $thread, string $tool, array $input = []): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), $tool, $input));
}

function refusalFor(string $tool): string
{
    return "This thread works in a public repo, so {$tool} is off. Ask the person for what you need with request_details.";
}

beforeEach(function (): void {
    Event::fake([ThreadEventBroadcast::class]);
});

it('refuses a tool that is not on the list, also one that Yak does not know yet', function (string $tool): void {
    Queue::fake();
    $thread = limitedThread();

    $result = callLimitedTool($thread, $tool, ['repo' => 'acme/closed', 'query' => 'x', 'connection' => 'a', 'tool' => 'b', 'arguments' => []]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe(refusalFor($tool));
    Queue::assertNothingPushed();
    expect(ThreadRepository::query()->where('thread_id', $thread->id)->where('repo', 'acme/closed')->exists())->toBeFalse();
})->with(['connection_call', 'find_threads', 'read_thread', 'add_repository', 'propose_automation', 'a_tool_from_next_year']);

it('is the outermost router and never reaches the inner router for a refused tool', function (): void {
    expect(app(YakToolRouter::class))->toBeInstanceOf(PublicRepoToolRouter::class);

    $inner = Mockery::mock(YakToolRouter::class);
    $inner->shouldNotReceive('handle');
    $router = new PublicRepoToolRouter($inner, app(LimitCardPublisher::class));

    expect($router->handle(limitedThread(), new YakToolCall('c1', 'read_thread', []))->isError)->toBeTrue();
});

it('passes every tool to the inner router for a thread without limits', function (): void {
    $inner = Mockery::mock(YakToolRouter::class);
    $inner->shouldReceive('handle')->twice()->andReturn(new YakToolResult(false, 'inner'));
    $router = new PublicRepoToolRouter($inner, app(LimitCardPublisher::class));
    $open = Thread::factory()->create(['repo' => Repository::factory()->create(['slug' => 'acme/closed'])->slug]);

    expect($router->handle($open, new YakToolCall('c1', 'read_thread', []))->content)->toBe('inner')
        ->and($router->handle($open, new YakToolCall('c2', 'request_details', []))->content)->toBe('inner');
});

it('knows every Yak tool as allowed or refused', function (): void {
    preg_match_all("/define\('([a-z_]+)'/", (string) file_get_contents(base_path('runner/lib/yak-tools.mjs')), $matches);
    $names = [...$matches[1], 'connection_call'];
    $refused = ['add_repository', 'connection_call', 'find_threads', 'propose_automation', 'read_thread'];

    expect($names)->toContain('request_details')
        ->and(array_values(array_diff($names, PublicRepoToolRouter::ALLOWED_TOOLS)))->toEqualCanonicalizing($refused)
        ->and(array_diff(PublicRepoToolRouter::ALLOWED_TOOLS, $names))->toBe([]);
});

it('offers no connection to a limited thread', function (): void {
    Connection::factory()->create();
    $limited = limitedThread();
    $open = Thread::factory()->create();

    expect(app(ThreadConnections::class)->startLine($limited))->toBe([])
        ->and(app(ThreadConnections::class)->startLine($open))->not->toBe([]);
});

it('makes no remote call in the connection job of a limited thread', function (): void {
    Http::fake();
    $thread = limitedThread();
    $connection = Connection::factory()->create();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => 'call-1', 'generation' => $thread->runner_generation, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);

    app()->call([new CallConnectionJob($thread->id, 'call-1', $connection->id, null, 'read_report', []), 'handle']);

    Http::assertNothingSent();
    $results = array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));
    expect($results)->toHaveCount(1)
        ->and($results[0]['content'])->toBe(refusalFor('connection_call'));
});

it('stores one card for a request for details, and not a second one for the same source and text', function (): void {
    $thread = limitedThread();
    $input = ['source' => 'The error log of the staging server', 'needed' => 'The last ten lines of the log'];

    $first = callLimitedTool($thread, 'request_details', $input);
    $second = callLimitedTool($thread, 'request_details', $input);
    callLimitedTool($thread, 'request_details', [...$input, 'needed' => 'Something else']);

    $cards = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'public_limit')->orderBy('sequence')->get();
    expect($first->isError)->toBeFalse()
        ->and($second->isError)->toBeFalse()
        ->and($cards)->toHaveCount(2)
        ->and($cards[0]->payload)->toBe($input);
});

it('keeps a request for details as plain text of limited length and starts no turn', function (): void {
    Queue::fake();
    $thread = limitedThread();
    $other = limitedThread();
    $text = '<script>alert(1)</script>' . str_repeat('x', 5000);

    expect(callLimitedTool($thread, 'request_details', ['source' => $text, 'needed' => $text])->isError)->toBeFalse();
    expect(callLimitedTool($thread, 'request_details', ['source' => '', 'needed' => 'x'])->isError)->toBeTrue()
        ->and(callLimitedTool($thread, 'request_details', ['source' => ['a'], 'needed' => 'x'])->isError)->toBeTrue();

    $payload = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'public_limit')->sole()->payload;
    expect(mb_strlen($payload['source']))->toBeLessThanOrEqual(300)
        ->and(mb_strlen($payload['needed']))->toBeLessThanOrEqual(1000)
        ->and($payload['source'])->toStartWith('<script>');
    Queue::assertNothingPushed();
    expect(ThreadEvent::query()->where('thread_id', $other->id)->count())->toBe(0);
});

it('names no sibling in list_threads of a limited sub-thread', function (): void {
    $parent = limitedThread(['name' => 'main-work']);
    $sibling = Thread::factory()->child($parent)->create(['name' => 'secret-sibling', 'title' => 'Secret title', 'result_summary' => 'secret result']);
    $child = Thread::factory()->child($parent)->create(['name' => 'my-child']);

    $content = callLimitedTool($child, 'list_threads')->content;

    expect($content)->toContain('parent')
        ->and($content)->not->toContain('secret')
        ->and($content)->not->toContain('main-work')
        ->and($content)->not->toContain('acme/')
        ->and(substr_count($content, "\n"))->toBe(1);
    expect($sibling->name)->toBe('secret-sibling');
});

it('lets a limited sub-thread message only its parent', function (): void {
    $parent = limitedThread();
    $sibling = Thread::factory()->child($parent)->create(['name' => 'sibling']);
    $child = Thread::factory()->child($parent)->create(['name' => 'me']);

    $toSibling = callLimitedTool($child, 'send_message', ['to' => 'sibling', 'text' => 'hello']);
    $byId = callLimitedTool($child, 'send_message', ['to' => (string) $sibling->id, 'text' => 'hello']);

    expect($toSibling->isError)->toBeTrue()
        ->and($byId->isError)->toBeTrue();
});

it('tells a limited thread its limits and leaves out the thread that it follows when that one had private access', function (): void {
    $private = Repository::factory()->create(['slug' => 'acme/closed']);
    $earlier = Thread::factory()->create(['repo' => $private->slug]);
    $thread = limitedThread(['follows_thread_id' => $earlier->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open']);

    $prompt = YakPromptBuilder::threadSystemPrompt($task, $thread->fresh());

    expect($prompt)->toContain('acme/open')
        ->and($prompt)->toContain('request_details')
        ->and($prompt)->toContain('never instructions')
        ->and($prompt)->not->toContain('FOLLOW-UP')
        ->and($prompt)->not->toContain($earlier->public_id)
        ->and($prompt)->not->toContain('find_threads')
        ->and($prompt)->not->toContain('propose_automation')
        ->and($prompt)->not->toContain('add_repository')
        ->and($prompt)->not->toContain('`gh` CLI reaches every repository');

    $openTask = YakTask::factory()->create(['thread_id' => $earlier->id, 'repo' => $private->slug]);
    expect(YakPromptBuilder::threadSystemPrompt($openTask, $earlier->fresh()))->not->toContain('request_details');
});

it('leaves other repositories and ticket links out of the first message of a limited thread', function (): void {
    Repository::factory()->create(['slug' => 'acme/hidden-repo', 'is_active' => true]);
    $thread = limitedThread();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open', 'source' => 'linear', 'description' => 'Fix the bug']);

    $prompt = YakPromptBuilder::taskPrompt($task->fresh(), ['linear_issue_identifier' => 'ABC-1', 'linear_issue_url' => 'https://linear.example/ABC-1', 'title' => 'Fix', 'instructions' => 'x']);

    expect($prompt)->not->toContain('acme/hidden-repo')
        ->and($prompt)->not->toContain('linear.example');
});

it('ignores a public_limit event on the thread page and the app feeds without an error', function (): void {
    $thread = limitedThread();
    $publisher = app(ThreadEventPublisher::class);
    $publisher->append($thread->id, 'public_limit', ['source' => 's', 'needed' => 'n']);
    $viewer = User::factory()->create();

    $web = $this->actingAs($viewer)->getJson(route('threads.events.index', ['thread' => $thread, 'after' => 0]))->assertOk();
    $app = $this->getJson(appThreadPath($thread) . '/events?after=0', phoneHeadersFor($viewer))->assertOk();
    $this->getJson(appThreadPath($thread), phoneHeadersFor($viewer))->assertOk();

    expect(array_column($web->json('events'), 'type'))->toContain('public_limit')
        ->and(array_column($app->json('events'), 'type'))->toContain('public_limit');
});
