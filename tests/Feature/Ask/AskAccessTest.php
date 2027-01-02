<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\TaskRunKind;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Facades\Prompts;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Jobs\Ask\PrepareAskSandboxJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\FindThreads;
use App\Mcp\Tools\ReadThread;
use App\Models\AskMessage;
use App\Models\AskSandbox;
use App\Models\AskSession;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskSandboxes;
use App\Services\Ask\AskSessions;
use App\Services\Ask\AskTools;
use App\Services\Connections\ConnectionCaller;
use App\Services\PaletteSearch;
use App\Services\Reviews\ReviewQuestionContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/AskHelpers.php';

/* Who may see what: the conversation belongs to one person, and Yak tells and reads only what that person can open. */
beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create();
});

/**
 * The real GitHub rule, with one repository the person can open and one they cannot.
 *
 * @return array{0: Repository, 1: Repository}
 */
function askTwoRepositories(User $person): array
{
    askGitHubWhoOpensRepositories();
    [$open, $closed] = array_map(fn (string $slug): Repository => Repository::factory()->create(['slug' => $slug, 'github_visibility' => GitHubVisibility::Private, 'is_active' => true, 'sandbox_snapshot' => 'yak-tpl/v1']), ['acme/open', 'acme/closed']);
    letOpen($open, RepositoryPermission::Read, $person);
    letOpen($closed, RepositoryPermission::Read, User::factory()->create());

    return [$open, $closed];
}

test('nobody else reaches the conversation, an admin neither', function (bool $isAdmin): void {
    $message = askYak($this->person, 'zanzibar question');
    $session = askSessionOf($this->person);
    askClaudeSays($session, askClaudeAnswers('zanzibar answer'));
    $waiting = AskMessage::factory()->create(['user_id' => $this->person->id]);
    $other = User::factory()->create();
    $other->forceFill(['is_admin' => $isAdmin])->save();
    $this->actingAs($other);

    $this->getJson('/ask/messages')->assertOk()->assertJsonPath('messages', [])->assertDontSee('zanzibar');
    $this->postJson("/ask/messages/{$message->id}/stop")->assertNotFound();
    $this->postJson("/ask/messages/{$waiting->id}/stop")->assertNotFound();
    $this->postJson('/ask/seen', ['up_to' => $waiting->id])->assertNoContent();
    $this->postJson('/ask/threads', ['send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'title' => 'A', 'repo' => Repository::factory()->create()->slug, 'mode' => 'fix', 'description' => 'Abc'])->assertNotFound();
    expect($waiting->refresh()->state)->toBe(AskMessageState::Waiting)->and($message->refresh()->seen_at)->toBeNull()->and(Thread::query()->count())->toBe(0);

    // Neither the palette, the lists nor the tools of a thread find it.
    $thread = Thread::factory()->create();
    expect(json_encode(app(PaletteSearch::class)->search($other, 'zanzibar')))->not->toContain('zanzibar');
    $this->get(route('home'))->assertOk()->assertDontSee('zanzibar');
    $this->get(route('threads.list'))->assertOk()->assertDontSee('zanzibar');
    app()->instance(ToolCaller::class, new ToolCaller($other, $thread, ToolSource::Thread));
    $found = app()->call([app(FindThreads::class), 'handle'], ['request' => new Request(['query' => 'zanzibar'])]);
    $read = app()->call([app(ReadThread::class), 'handle'], ['request' => new Request(['thread' => 'asks:' . $message->id])]);
    expect((string) $found->content())->toContain('No threads found')->and((string) $read->content())->not->toContain('zanzibar');

    // And the other person's own session starts without it.
    askYak($other, 'Mine?');
    expect(askCommandsTo(askSessionOf($other), 'turn')[0]['text'])->toBe("The person asks:\nMine?");
})->with(['a teammate' => false, 'an admin' => true]);

test('its live updates reach only the person', function (): void {
    $other = User::factory()->create();
    $other->forceFill(['is_admin' => true])->save();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'key', 'broadcasting.connections.reverb.secret' => 'secret', 'broadcasting.connections.reverb.app_id' => 'app']);
    require base_path('routes/channels.php');
    $payload = ['socket_id' => '1.1', 'channel_name' => "private-user.{$this->person->id}"];

    $this->actingAs($other)->postJson('/broadcasting/auth', $payload)->assertForbidden();
    $this->actingAs($this->person)->postJson('/broadcasting/auth', $payload)->assertOk();
});

test('a guest gets nothing, and a page of somebody who was logged in before reads and sends nothing', function (): void {
    $this->getJson('/ask/messages')->assertUnauthorized();
    $this->postJson('/ask/messages', ['question' => 'zanzibar'])->assertUnauthorized();

    $this->actingAs($this->person);
    $before = ['X-Ask-Person' => (string) ($this->person->id + 1)];
    $this->getJson('/ask/messages', $before)->assertConflict();
    $this->postJson('/ask/messages', ['question' => 'zanzibar'], $before)->assertConflict();
    $this->postJson('/ask/threads', [], $before)->assertConflict();
    $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => null], $before)->assertConflict();
    expect(AskMessage::query()->count())->toBe(0);
    $this->getJson('/ask/messages', ['X-Ask-Person' => (string) $this->person->id])->assertOk();
});

test('Claude and the page know only the repositories that the person can open', function (): void {
    askTwoRepositories($this->person);
    Repository::factory()->create(['slug' => 'acme/off', 'is_active' => false, 'github_visibility' => GitHubVisibility::Public]);

    askYak($this->person, 'How does acme/closed log in?');
    $prompt = askCommandsTo(askSessionOf($this->person), 'start_runner')[0]['start']['appendSystemPrompt'];

    expect($prompt)->toContain('Repositories the person can open: acme/open')->not->toContain('acme/closed')
        ->and($prompt)->not->toContain('acme/off')
        ->and(app(AskSandboxes::class)->repositoriesFor($this->person)->pluck('slug')->all())->toBe(['acme/open']);
    Queue::assertNotPushed(PrepareAskSandboxJob::class);
    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath('setup.repositories.*.slug', ['acme/open']);
});

test('no tool reads, shows or prepares work in a repository that the person cannot open', function (): void {
    askTwoRepositories($this->person);
    $message = askYak($this->person, 'Look at the code');
    $session = askSessionOf($this->person);
    $call = function (string $id, string $tool, array $input) use ($session): void {
        askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $id, 'tool' => $tool, 'input' => $input]);
        if ($tool !== 'prepare_thread') {
            app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
        }
    };

    $call('run', 'run_in_repository', ['repository' => 'acme/closed', 'command' => 'ls']);
    $call('file', 'show_picture', ['title' => 'A', 'repository' => 'acme/closed', 'path' => 'a.png']);
    $call('draft', 'prepare_thread', ['title' => 'A', 'description' => 'B', 'kind' => 'fix', 'repository' => 'acme/closed']);

    $results = array_column(askCommandsTo($session, 'tool_result'), null, 'call_id');
    expect($results['run'])->is_error->toBeTrue()->content->toContain('cannot open')
        ->and($results['file'])->is_error->toBeTrue()->content->toContain('the person can open')
        ->and($results['draft'])->is_error->toBeTrue()->content->toContain('cannot open')
        ->and($message->refresh()->thread_draft)->toBeNull()
        ->and(AskSandbox::query()->count())->toBe(0);
});

test('a thread cannot start in a repository that the person cannot open', function (): void {
    askTwoRepositories($this->person);

    $this->actingAs($this->person)->postJson('/ask/threads', ['send_key' => (string) Str::uuid(), 'title' => 'Fix it', 'repo' => 'acme/closed', 'mode' => 'fix', 'description' => 'Fix it'])->assertJsonValidationErrors(['repo' => 'Pick a repository that you can open.']);

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('a review question of a repository that the person cannot open reaches neither GitHub nor Claude', function (): void {
    [, $closed] = askTwoRepositories($this->person);
    $this->mock(ReviewQuestionContext::class)->shouldNotReceive('of');
    $message = AskMessage::factory()->create(['user_id' => $this->person->id, 'review_repository_id' => $closed->id, 'review_number' => 7, 'review_place' => 'all']);

    askHandOver($this->person);

    expect($message->refresh())->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::PullRequestUnreadable)
        ->and(AskSession::query()->count())->toBe(0);
});

test('a review question gets its pull request, its own earlier questions, and only the tool that reads code', function (): void {
    [$open] = askTwoRepositories($this->person);
    $second = Repository::factory()->create(['slug' => 'acme/second', 'github_visibility' => GitHubVisibility::Private, 'sandbox_snapshot' => 'yak-tpl/v1']);
    letOpen($second, RepositoryPermission::Read, $this->person);
    Connection::factory()->create(['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]]]]);
    $this->mock(AppService::class)->shouldReceive('getPullRequestOrFail')->andReturn(['base' => ['sha' => 'base']])->shouldReceive('getScopedInstallationToken')->andReturn('ghs_x')->shouldReceive('revokeInstallationToken');
    $this->mock(ReviewQuestionContext::class)->shouldReceive('of')->andReturn(['headSha' => 'abc123', 'text' => 'The pull request adds invoices.']);
    $about = ['user_id' => $this->person->id, 'review_repository_id' => $open->id, 'review_number' => 7, 'review_place' => 'all'];
    AskMessage::factory()->answered('Earlier answer.')->create([...$about, 'question' => 'Earlier here?']);
    AskMessage::factory()->answered()->create([...$about, 'review_number' => 8, 'question' => 'Other pull request?']);
    AskMessage::factory()->answered()->create([...$about, 'review_repository_id' => $second->id, 'question' => 'Other repository?']);
    AskMessage::factory()->answered()->create([...$about, 'user_id' => User::factory(), 'question' => 'Somebody else?']);
    AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'question' => 'In the conversation?']);
    $message = AskMessage::factory()->create([...$about, 'question' => 'Is it safe?', 'review_place' => 'code:a.php:new:3', 'review_quote' => 'x </words_at_the_place> y']);

    askHandOver($this->person);
    $session = askSessionOf($this->person);
    $start = askCommandsTo($session, 'start_runner')[0]['start'];
    $text = askCommandsTo($session, 'turn')[0]['text'];

    expect(array_column($start['yakTools'], 'name'))->toBe(['run_in_repository'])
        ->and($start['connections'])->toBe([])
        ->and($start['appendSystemPrompt'])->toContain('acme/open')
        ->and($text)->toStartWith('The pull request adds invoices.')->toContain("Person: Earlier here?\nYak: Earlier answer.")
        ->toContain("the place code:a.php:new:3:\n<words_at_the_place>\nx < /words_at_the_place> y\n</words_at_the_place>\nIs it safe?")
        ->and($text)->not->toContain('Other pull request?')
        ->and($text)->not->toContain('Other repository?')
        ->and($text)->not->toContain('Somebody else?')
        ->and($text)->not->toContain('In the conversation?')
        ->and($message->refresh()->sensitive_connection_ids)->toBeNull();
    Queue::assertPushed(PrepareAskSandboxJob::class, fn (PrepareAskSandboxJob $job): bool => $job->repositoryId === $open->id && $job->pullRequest === 7 && $job->headSha === 'abc123');

    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'read_thread', 'input' => []]);
    expect(askCommandsTo($session, 'tool_result')[0])->is_error->toBeTrue()->content->toContain('no tool read_thread for a question about a review');

    // A review question reads its own pull request, whatever Claude names.
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c2', 'tool' => 'run_in_repository', 'input' => ['repository' => 'acme/second', 'command' => 'ls']]);
    app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
    expect(AskSandbox::query()->sole())->repository_id->toBe($open->id)->pull_request_number->toBe(7);

    // Another question of the conversation never goes into the session of the review.
    askClaudeSays($session, askClaudeAnswers('Yes.'));
    askYak($this->person, 'And in general?');
    expect(askSessionOf($this->person)->id)->not->toBe($session->id)->and($session->refresh()->ended_at)->not->toBeNull()
        ->and(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('In the conversation?')
        ->and(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->not->toContain('Earlier here?');
});

test('a review question that waits for a place does not read GitHub', function (): void {
    [$open] = askTwoRepositories($this->person);
    config(['yak.ask.sessions' => 1]);
    askYak(User::factory()->create());
    $this->mock(ReviewQuestionContext::class)->shouldNotReceive('of');
    $message = AskMessage::factory()->create(['user_id' => $this->person->id, 'review_repository_id' => $open->id, 'review_number' => 7, 'review_place' => 'all']);

    askHandOver($this->person);

    expect($message->refresh())->state->toBe(AskMessageState::Waiting)->activity->toBe('Waiting for a free place');
});

test('its tools read only the threads that the person can open', function (): void {
    $private = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'title' => 'Hidden plan', 'owner_user_id' => User::factory()]);
    $open = Thread::factory()->create(['title' => 'Open plan']);
    askYak($this->person, 'What is hidden?');
    $session = askSessionOf($this->person);
    $call = fn (string $id, string $tool, array $input): array => ['type' => 'yak.tool_call', 'call_id' => $id, 'tool' => $tool, 'input' => $input];

    askClaudeSays($session, $call('c1', 'read_thread', ['thread' => $private->public_id]), $call('c2', 'find_threads', []), $call('c3', 'read_thread', ['thread' => $open->public_id]), $call('c4', 'close_thread', []));
    // The broker can deliver a line twice; the tool runs once.
    askClaudeSays($session, $call('c3', 'read_thread', ['thread' => $open->public_id]));

    $results = array_column(askCommandsTo($session, 'tool_result'), null, 'call_id');
    expect(askCommandsTo($session, 'tool_result'))->toHaveCount(4)
        ->and($results['c1']['content'])->not->toContain('Hidden plan')
        ->and($results['c2']['content'])->toContain('Open plan')->not->toContain('Hidden plan')
        ->and($results['c3'])->is_error->toBeFalse()->content->toContain('Open plan')
        ->and($results['c4'])->is_error->toBeTrue()->content->toContain('no tool close_thread');
});

test('Claude does not hear the name of a thread that the person can no longer open', function (bool $isNewSession): void {
    $thread = Thread::factory()->create(['title' => 'Hidden work', 'created_by_user_id' => User::factory()->create()->id, 'visibility' => ThreadVisibility::Private]);
    if (! $isNewSession) {
        askYak($this->person, 'First?');
        askClaudeSays(askSessionOf($this->person), askClaudeAnswers('One.'));
    }
    AskMessage::factory()->answered('Two rules match.')->create(['user_id' => $this->person->id, 'thread_id' => $thread->id]);

    askYak($this->person, 'How far is it?');
    $texts = array_column(askCommandsTo(askSessionOf($this->person), 'turn'), 'text');

    expect(end($texts))->not->toContain('Hidden work')
        ->and(end($texts))->not->toContain($thread->public_id);
    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath($isNewSession ? 'messages.0.thread' : 'messages.1.thread', null)->assertDontSee('Hidden work');
})->with(['in the earlier text' => true, 'as a new thread' => false]);

test('the page names no repository of a thread that the person cannot open', function (): void {
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'created_by_user_id' => $this->person->id]);
    $hidden = Thread::factory()->create(['repo' => 'acme/secret', 'visibility' => ThreadVisibility::Private, 'created_by_user_id' => User::factory()]);
    AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'page_path' => "/threads/{$thread->public_id}?panel=files"]);
    AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'page_path' => "/threads/{$hidden->public_id}"]);

    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath('messages.0.pageRepository', 'acme/app')->assertJsonPath('messages.1.pageRepository', null);
});

test('the conversation gets only the tools of a connection that read, and only connections of the person', function (): void {
    $tools = [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]], ['name' => 'delete_report', 'description' => '', 'inputSchema' => []]];
    Connection::factory()->create(['slug' => 'open', 'tools' => $tools]);
    Connection::factory()->create(['slug' => 'closed', 'tools' => $tools, 'access' => 'chosen']);

    $offered = app(AskTools::class)->connections($this->person);

    expect(array_column($offered, 'slug'))->toBe(['open'])->and(array_column($offered[0]['tools'], 'name'))->toBe(['read_report']);
});

test('a connection call runs only a tool that reads, of a connection of the person, and logs neither person nor words', function (): void {
    $tools = [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]], ['name' => 'delete_report', 'description' => '', 'inputSchema' => []]];
    Connection::factory()->create(['slug' => 'reports', 'tools' => $tools, 'auth' => 'token', 'account_mode' => 'personal']);
    Connection::factory()->create(['slug' => 'closed', 'name' => 'Closed', 'tools' => $tools, 'access' => 'chosen', 'is_sensitive' => true]);
    Http::fake();
    $this->person->forceFill(['name' => 'Jane Cooper'])->save();
    $message = askYak($this->person, 'What is in the report?');
    $session = askSessionOf($this->person);

    foreach (['read' => ['reports', 'read_report'], 'write' => ['reports', 'delete_report'], 'chosen' => ['closed', 'read_report'], 'none' => ['nothing', 'read_report']] as $id => [$connection, $tool]) {
        askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $id, 'tool' => 'connection_call', 'input' => ['connection' => $connection, 'tool' => $tool, 'arguments' => ['report' => 'zanzibar']]]);
        app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
    }

    $results = array_column(askCommandsTo($session, 'tool_result'), null, 'call_id');
    expect($results['write'])->is_error->toBeTrue()->content->toContain('only use tools that read')
        ->and($results['none'])->is_error->toBeTrue()->content->toContain('only use tools that read')
        ->and($results['chosen'])->is_error->toBeTrue()->content->toContain('You may not use Closed')
        ->and($message->refresh()->sensitive_connection_ids)->toBeNull()
        ->and(ConnectionCall::query()->where('tool', 'delete_report')->count())->toBe(0);
    $logged = ConnectionCall::query()->oldest('id')->first();
    expect($logged)->tool->toBe('read_report')->user_id->toBeNull()->input->not->toContain('zanzibar')->error->toBe('The call failed.');

    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $uses = collect($this->actingAs($admin)->get(route('connections.index'))->assertOk()->viewData('page')['props']['connections'])->flatMap(fn (array $connection): array => $connection['uses']);
    expect($uses->pluck('person')->unique()->all())->toBe(['Private conversation'])->and(json_encode($uses))->not->toContain('Jane Cooper');
});

test('data of a sensitive connection reaches Claude with a warning, and the call is private', function (bool $isSensitive, bool $isError): void {
    $connection = Connection::factory()->create(['slug' => 'billing', 'is_sensitive' => $isSensitive, 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]]]]);
    $this->mock(ConnectionCaller::class)->shouldReceive('call')->once()
        ->withArgs(fn (...$given): bool => $given[0]->is($connection) && $given[1]->is($this->person) && end($given) === true)
        ->andReturn(new ConnectionAnswer('900 a month', $isError, true));
    $message = askYak($this->person);
    $session = askSessionOf($this->person);

    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'connection_call', 'input' => ['connection' => 'billing', 'tool' => 'read_report']]);
    app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);

    $warning = $isSensitive && ! $isError ? Prompts::render('partials-sensitive-connections') . "\n\n" : '';
    expect(askCommandsTo($session, 'tool_result')[0]['content'])->toBe($warning . '900 a month')
        ->and($message->refresh()->sensitive_connection_ids)->toBe($isSensitive ? [$connection->id] : null);
})->with(['sensitive' => [true, false], 'sensitive and failed' => [true, true], 'not sensitive' => [false, false]]);

test('Claude hears that a tool failed, so it can tell the person', function (string $tool, string $sentence): void {
    askYak($this->person, 'Read the code');
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => $tool, 'input' => []]);
    Queue::pushed(AnswerAskToolCallJob::class)->last()->failed(new RuntimeException('incus: zanzibar'));

    expect(askCommandsTo($session, 'tool_result')[0])->call_id->toBe('c1')->is_error->toBeTrue()->content->toContain($sentence)->not->toContain('zanzibar');
})->with([['run_in_repository', 'No sandbox could start'], ['connection_call', 'The connection did not answer'], ['show_picture', 'picture could not be made'], ['open_attachment', 'file could not be opened']]);

test('usage counts questions as their own work and lists only your own', function (): void {
    $this->travelTo('2026-12-17 12:00:00');
    $account = ClaudeAccount::query()->sole();
    $teammate = User::factory()->create(['name' => 'Priya Shah']);

    foreach ([[$this->person, 1, 0.5], [$this->person, 2, 0.25], [$teammate, 3, 2.0]] as [$user, $hoursAgo, $cost]) {
        TaskRun::factory()->create(['yak_task_id' => null, 'kind' => TaskRunKind::Ask, 'claude_account_id' => $account->id, 'driver_user_id' => $user->id, 'cost_usd' => 0, 'recorded_cost_usd' => $cost, 'started_at' => now()->subHours($hoursAgo)]);
    }

    $page = $this->actingAs($this->person)->get(route('usage'))->assertInertia(fn ($page) => $page
        ->where('breakdown.0.groups.ask', ['runs' => 3, 'costUsd' => 2.75])
        ->where('breakdown.0.groups.thread', ['runs' => 0, 'costUsd' => 0]));
    $version = $page->viewData('page')['version'];

    $detail = $this->get(route('usage', ['detail' => ['account' => $account->id, 'group' => 'ask', 'days' => 14, 'limit' => 10]]), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'UsageLimits/Index', 'X-Inertia-Partial-Data' => 'usageDetail'])
        ->assertJsonPath('props.usageDetail.itemCount', 1)
        ->assertJsonPath('props.usageDetail.items.0.detail', '2 questions')
        ->assertJsonPath('props.usageDetail.items.0.costUsd', 0.75);
    expect($detail->getContent())->not->toContain('Priya');

    $this->get('/costs')->assertInertia(fn ($page) => $page
        ->where('summary.claudeCode.amount', 2.75)->where('summary.claudeCode.questions', 3)->where('summary.claudeCode.tasks', 0)
        ->has('chart.buckets', 1)->where('chart.buckets.0.claudeCode', 2.75)
        ->has('breakdown', 1)->where('breakdown.0.sources.ask', 2.75)->where('breakdown.0.total', 2.75)->where('breakdown.0.tasks', 0)
        ->where('filters.sources', fn ($sources): bool => $sources->contains('ask')));
    $this->get('/costs?source=ask')->assertInertia(fn ($page) => $page->where('summary.claudeCode.amount', 2.75));
    $this->get('/costs?repo=acme/app')->assertInertia(fn ($page) => $page->where('summary.claudeCode.amount', 0)->has('breakdown', 0));
    $this->get('/costs?source=slack')->assertInertia(fn ($page) => $page->where('summary.claudeCode.amount', 0)->has('breakdown', 0));
});

test('the next question knows the earlier answers that the person can still open', function (bool $canOpen, bool $isSessionOver): void {
    [$open, $changing] = askTwoRepositories($this->person);
    letOpen($changing, RepositoryPermission::Read, $this->person);
    $thread = Thread::factory()->create(['repo' => $changing->slug, 'title' => 'Some work']);
    AskMessage::factory()->answered('Answer of the open one.')->create(['user_id' => $this->person->id, 'repository_ids' => [$open->id]]);
    AskMessage::factory()->answered('Draft answer.')->create(['user_id' => $this->person->id, 'thread_draft' => ['title' => 'Draft title', 'description' => 'B', 'repo' => $changing->slug, 'kind' => 'fix']]);

    $read = askYak($this->person, 'What does the thread say?');
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'read_thread', 'input' => ['thread' => $thread->public_id]], askClaudeAnswers('Answer of the thread.'));
    $follow = askYak($this->person, 'And shorter?');
    askClaudeSays($session, askClaudeAnswers('Short answer.'));
    expect($read->refresh()->repository_ids)->toBe([$open->id, $changing->id])->and($follow->refresh()->repository_ids)->toBe([$open->id, $changing->id]);

    if (! $canOpen) {
        $changing->people()->where('github_id', $this->person->refresh()->github_id)->delete();
    }

    askGitHubWhoOpensRepositories();
    $isSessionOver && app(AskSessions::class)->end($session->refresh());
    $next = askYak($this->person, 'What else?');

    // While everything stays open, the session goes on and needs no earlier text.
    expect(askSessionOf($this->person)->id === $session->id)->toBe($canOpen && ! $isSessionOver);
    if ($canOpen && ! $isSessionOver) {
        return;
    }

    $text = askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'];
    expect($text)->toContain('Answer of the open one.')->toContain('Person: And shorter?');
    foreach (['Draft answer.', 'Draft title', 'Answer of the thread.', 'Short answer.'] as $words) {
        expect(str_contains($text, $words))->toBe($canOpen);
    }
    expect($next->refresh()->repository_ids)->toBe($canOpen ? [$open->id, $changing->id] : [$open->id]);
})->with([true, false])->with([true, false]);

test('a question that is asked again keeps to the repositories that the person can open', function (bool $isAnotherFirst): void {
    [, $changing] = askTwoRepositories($this->person);
    letOpen($changing, RepositoryPermission::Read, $this->person);
    $thread = Thread::factory()->create(['repo' => $changing->slug]);
    $asked = askYak($this->person, 'What does the thread say?');
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'read_thread', 'input' => ['thread' => $thread->public_id]]);
    app(AskConversation::class)->stop($asked);
    $isAnotherFirst && app(AskConversation::class)->ask($this->person, 'Something else?');
    askClaudeSays($session, askClaudeAnswers('Stopped.'));

    $changing->people()->where('github_id', $this->person->refresh()->github_id)->delete();
    askGitHubWhoOpensRepositories();
    app(AskConversation::class)->ask($this->person, 'What does the thread say?', insteadOf: $asked->id);
    askHandOver($this->person);

    expect($session->refresh()->ended_at)->not->toBeNull()->and(askSessionOf($this->person)->id)->not->toBe($session->id);
})->with([false, true]);

test('a prepared thread is carried on after its repository got another name', function (): void {
    [$open] = askTwoRepositories($this->person);
    $message = askYak($this->person, 'Prepare it');
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'prepare_thread', 'input' => ['title' => 'Draft title', 'description' => 'B', 'kind' => 'fix', 'repository' => 'acme/open']], askClaudeAnswers('It is ready.'));
    expect($message->refresh()->repository_ids)->toBe([$open->id]);

    $open->update(['slug' => 'acme/renamed']);
    askGitHubWhoOpensRepositories();
    app(AskSessions::class)->end($session->refresh());
    askYak($this->person, 'What did you prepare?');

    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('It is ready.')->toContain('Draft title');
});
