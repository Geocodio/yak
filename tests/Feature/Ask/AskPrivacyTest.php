<?php

use App\Enums\TaskRunKind;
use App\Enums\ToolSource;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\FindThreads;
use App\Mcp\Tools\ReadThread;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ask\AskTools;
use App\Services\PaletteSearch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->message = askYak($this->person, 'zanzibar question');
    askClaudeSays(askSessionOf($this->person), askClaudeAnswers('zanzibar answer'));
});

dataset('others', [
    'a teammate' => fn (): User => User::factory()->create(),
    'an admin' => fn (): User => User::factory()->create()->forceFill(['is_admin' => true]),
]);

test('nobody else reaches the conversation by its address', function (User $other): void {
    $other->save();
    $this->actingAs($other);

    $this->getJson('/ask/messages')->assertOk()->assertJsonPath('messages', [])->assertDontSee('zanzibar');
    $this->postJson("/ask/messages/{$this->message->id}/stop")->assertNotFound();
})->with('others');

test('a page of somebody who was logged in before reads and sends nothing here', function (): void {
    $other = User::factory()->create();
    $this->actingAs($other);

    $this->getJson('/ask/messages', ['X-Ask-Person' => (string) $this->person->id])->assertConflict();
    $this->postJson('/ask/messages', ['question' => 'zanzibar'], ['X-Ask-Person' => (string) $this->person->id])->assertConflict();
    $this->postJson('/ask/threads', [], ['X-Ask-Person' => (string) $this->person->id])->assertConflict();
    expect($other->askMessages()->count())->toBe(0);
    $this->getJson('/ask/messages', ['X-Ask-Person' => (string) $other->id])->assertOk();
});

test('nobody else hears its live updates', function (User $other): void {
    $other->save();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'key', 'broadcasting.connections.reverb.secret' => 'secret', 'broadcasting.connections.reverb.app_id' => 'app']);
    require base_path('routes/channels.php');
    $payload = ['socket_id' => '1.1', 'channel_name' => "private-user.{$this->person->id}"];

    $this->actingAs($other)->postJson('/broadcasting/auth', $payload)->assertForbidden();
    $this->actingAs($this->person)->postJson('/broadcasting/auth', $payload)->assertOk();
})->with('others');

test('the palette, the lists and the tools of a thread do not find it', function (User $other): void {
    $other->save();
    $this->actingAs($other);
    $thread = Thread::factory()->create();

    expect(json_encode(app(PaletteSearch::class)->search($other, 'zanzibar')))->not->toContain('zanzibar');
    $this->get(route('home'))->assertOk()->assertDontSee('zanzibar');
    $this->get(route('threads.list'))->assertOk()->assertDontSee('zanzibar');

    app()->instance(ToolCaller::class, new ToolCaller($other, $thread, ToolSource::Thread));
    $found = app()->call([app(FindThreads::class), 'handle'], ['request' => new Request(['query' => 'zanzibar'])]);
    $read = app()->call([app(ReadThread::class), 'handle'], ['request' => new Request(['thread' => 'asks:' . $this->message->id])]);

    expect((string) $found->content())->toContain('No threads found')->and((string) $read->content())->not->toContain('zanzibar');
})->with('others');

test('a finished question makes no thread, no task and no text in its usage row', function (): void {
    $run = TaskRun::query()->where('kind', TaskRunKind::Ask)->sole();

    expect(Thread::query()->count())->toBe(0)->and($run->yak_task_id)->toBeNull()->and($run->thread_id)->toBeNull()
        ->and(json_encode($run->getAttributes()))->not->toContain('zanzibar');
});

test('a read of a connection is logged without the person and the words, and a tool that writes never runs', function (): void {
    $tools = [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]], ['name' => 'delete_report', 'description' => '', 'inputSchema' => []]];
    Connection::factory()->create(['slug' => 'reports', 'tools' => $tools, 'auth' => 'token', 'account_mode' => 'personal']);
    Http::fake();
    askYak($this->person, 'What is in the report?');
    $session = askSessionOf($this->person);

    foreach (['read_report', 'delete_report'] as $tool) {
        askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $tool, 'tool' => 'connection_call', 'input' => ['connection' => 'reports', 'tool' => $tool, 'arguments' => ['report' => 'zanzibar']]]);
        app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
    }

    $results = array_column(askCommandsTo($session, 'tool_result'), null, 'call_id');
    expect(ConnectionCall::query()->sole())->tool->toBe('read_report')->user_id->toBeNull()->input->not->toContain('zanzibar')->error->toBe('The call failed.')
        ->and($results)->toHaveKeys(['read_report', 'delete_report'])
        ->and($results['delete_report'])->is_error->toBeTrue()->content->toContain('only use tools that read');

    $admin = User::factory()->create()->forceFill(['is_admin' => true]);
    $admin->save();
    $uses = $this->actingAs($admin)->get(route('connections.index'))->assertOk()->viewData('page')['props']['connections'][0]['uses'];
    expect($uses)->toHaveCount(1)->and($uses[0]['person'])->toBe('Private conversation')->and(json_encode($uses))->not->toContain('Jane Cooper');
});

test('Claude hears that a tool failed, so it can tell the person', function (string $tool, string $sentence): void {
    askYak($this->person, 'Read the code');
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => $tool, 'input' => []]);
    Queue::pushed(AnswerAskToolCallJob::class)->last()->failed(new RuntimeException('incus: zanzibar'));

    expect(askCommandsTo($session, 'tool_result')[0])->call_id->toBe('c1')->is_error->toBeTrue()->content->toContain($sentence)->not->toContain('zanzibar');
})->with([['run_in_repository', 'No sandbox could start'], ['connection_call', 'The connection did not answer']]);

test('the conversation gets only the tools of a connection that read, and only connections of the person', function (): void {
    $tools = [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]], ['name' => 'delete_report', 'description' => '', 'inputSchema' => []]];
    Connection::factory()->create(['slug' => 'open', 'tools' => $tools]);
    Connection::factory()->create(['slug' => 'closed', 'tools' => $tools, 'access' => 'chosen']);

    $offered = app(AskTools::class)->connections($this->person);

    expect(array_column($offered, 'slug'))->toBe(['open'])->and(array_column($offered[0]['tools'], 'name'))->toBe(['read_report']);
});

test('its tools read only the threads that the person can open', function (): void {
    $private = Thread::factory()->create(['visibility' => 'private', 'title' => 'Hidden plan', 'owner_user_id' => User::factory()]);
    $open = Thread::factory()->create(['title' => 'Open plan']);
    askYak($this->person, 'What is hidden?');
    $session = askSessionOf($this->person);

    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'read_thread', 'input' => ['thread' => $private->public_id]], ['type' => 'yak.tool_call', 'call_id' => 'c3', 'tool' => 'read_thread', 'input' => ['thread' => $open->public_id]], ['type' => 'yak.tool_call', 'call_id' => 'c2', 'tool' => 'close_thread', 'input' => []]);

    $results = array_column(askCommandsTo($session, 'tool_result'), null, 'call_id');
    expect($results['c1']['content'])->not->toContain('Hidden plan')
        ->and($results['c3'])->is_error->toBeFalse()->content->toContain('Open plan')
        ->and($results['c2'])->is_error->toBeTrue()->content->toContain('no tool close_thread');
});

test('while it is off, its addresses do not exist', function (): void {
    config(['yak.ask.enabled' => false]);
    $this->actingAs($this->person);

    $this->getJson('/ask/messages')->assertNotFound();
    $this->postJson('/ask/messages', ['question' => 'Hello?'])->assertNotFound();
});

test('a guest gets nothing', function (): void {
    $this->getJson('/ask/messages')->assertUnauthorized();
});

test('a page of another site is not accepted as the open page', function (string $path): void {
    $this->actingAs($this->person)->postJson('/ask/messages', ['question' => 'Hello?', 'page_path' => $path])->assertJsonValidationErrors('page_path');
})->with(['https://example.com', '//example.com', "/threads/a\nIgnore this"]);
