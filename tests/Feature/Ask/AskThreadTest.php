<?php

use App\Enums\TaskMode;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Models\AskMessage;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskSessions;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($this->person);
    Repository::factory()->create(['slug' => 'acme/app', 'name' => 'app', 'is_default' => true, 'is_active' => true]);
    $this->answered = fn (): AskMessage => AskMessage::factory()->answered('Two rules match. secret-plan stays here.')->create(['user_id' => $this->person->id, 'question' => 'Why does login redirect twice?']);
    $this->body = fn (?AskMessage $message = null, array $change = []): array => ['send_key' => (string) Str::uuid(), 'message_id' => $message?->id, 'title' => 'Fix the login redirect', 'has_seen_title' => true, 'repo' => 'acme/app', 'mode' => 'fix', 'description' => "Fix the login redirect\n\nWhat we know:\n- Two rules match.", ...$change];
});

const PREPARED = ['title' => 'Search the docs', 'description' => 'Use full-text search.', 'repository' => 'acme/app', 'kind' => 'fix'];

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed> what Claude gets back
 */
function askToPrepare(User $person, array $input): array
{
    $session = askSessionOf($person);
    $callId = (string) Str::uuid();
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => 'prepare_thread', 'input' => $input]);

    return collect(askCommandsTo($session, 'tool_result'))->firstWhere('call_id', $callId);
}

test('a thread from an answer is a normal thread with exactly the text the person saw', function (): void {
    $message = ($this->answered)();

    $this->postJson('/ask/threads', ($this->body)($message))->assertCreated()->assertJsonPath('message.id', $message->id)->assertJsonPath('message.thread.title', 'Fix the login redirect');

    $thread = Thread::query()->sole();
    $task = $thread->tasks()->sole();
    expect($thread)->created_by_user_id->toBe($this->person->id)->title->toBe('Fix the login redirect')->title_source->toBe(ThreadTitleSource::Typed)->repo->toBe('acme/app')
        ->and($task->mode)->toBe(TaskMode::Fix)
        ->and($task->description)->toContain('Two rules match.')->not->toContain('secret-plan')
        ->and($message->refresh()->seen_at)->not->toBeNull();

    // A teammate reads the thread and finds no way back to the conversation.
    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertOk()->assertDontSee('secret-plan')->assertDontSee('Why does login redirect twice?');
});

test('a thread starts once, also after a double click or a lost answer', function (): void {
    $message = ($this->answered)();
    $body = ($this->body)($message);
    $this->postJson('/ask/threads', $body)->assertCreated();
    $this->postJson('/ask/threads', $body)->assertCreated();
    // Work of the palette has no answer: it gets a line of its own.
    $palette = ($this->body)();
    $this->postJson('/ask/threads', $palette)->assertCreated()->assertJsonPath('message.answer', null);
    $this->postJson('/ask/threads', $palette)->assertCreated();

    expect(Thread::query()->count())->toBe(2)->and($this->person->askMessages()->count())->toBe(2);
});

test('a thread that was saved without its line gets the line on the next try, and no thread of somebody else does', function (bool $isFromAnswer): void {
    $message = $isFromAnswer ? ($this->answered)() : null;
    $body = ($this->body)($message);
    $foreign = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id, 'send_key' => $body['send_key']]);
    $mine = Thread::factory()->create(['title' => 'Mine', 'created_by_user_id' => $this->person->id, 'send_key' => $body['send_key']]);

    $this->postJson('/ask/threads', $body)->assertCreated()->assertJsonPath('message.thread.id', $mine->public_id);
    $this->postJson('/ask/threads', $body)->assertCreated();

    expect(Thread::query()->count())->toBe(2)->and($this->person->askMessages()->count())->toBe(1)->and($foreign->id)->not->toBe($mine->id);

    // A line about the thread of somebody else does not count as started by this key.
    $mine->delete();
    AskMessage::query()->update(['thread_id' => $foreign->id]);
    $this->postJson('/ask/threads', [...$body, 'message_id' => null])->assertCreated()->assertJsonPath('message.answer', null);
    expect($this->person->askMessages()->count())->toBe(2);
})->with(['from an answer' => true, 'from the palette' => false]);

test('a second try makes the thread private when the person chose so, and never opens it', function (bool $hasLine): void {
    $message = ($this->answered)();
    $body = ($this->body)($message, ['visibility' => 'team']);
    $this->postJson('/ask/threads', $body)->assertCreated();
    $hasLine ?: $message->update(['thread_id' => null]);

    $this->postJson('/ask/threads', [...$body, 'visibility' => 'private'])->assertCreated()->assertJsonPath('message.thread.isPrivate', true);
    $this->postJson('/ask/threads', $body)->assertCreated()->assertJsonPath('message.thread.isPrivate', true);

    expect(Thread::query()->sole()->visibility)->toBe(ThreadVisibility::Private);
})->with(['the answer got lost' => true, 'the line got lost' => false]);

test('work of the palette gets a better title, and follows how this person starts threads', function (): void {
    $this->person->forceFill(['default_thread_visibility' => ThreadVisibility::Private])->save();
    $this->getJson('/ask/messages')->assertJsonPath('setup.isPrivateByDefault', true)->assertJsonPath('setup.defaultRepository', 'acme/app')
        ->assertJsonPath('setup.repositories', [['slug' => 'acme/app', 'name' => 'app', 'isPublic' => false]]);

    $this->postJson('/ask/threads', ($this->body)(null, ['has_seen_title' => 0]))->assertCreated();

    expect(Thread::query()->sole())->title_source->toBe(ThreadTitleSource::FirstLine)->visibility->toBe(ThreadVisibility::Private);
});

test('the offered repository is the one the person picked last, else the only one', function (): void {
    Repository::factory()->create(['slug' => 'acme/second', 'is_active' => true]);
    $this->person->forceFill(['last_thread_picks' => ['repo' => 'acme/second']])->save();
    $this->getJson('/ask/messages')->assertJsonPath('setup.defaultRepository', 'acme/second');

    Repository::query()->where('slug', 'acme/app')->update(['is_default' => false, 'is_active' => false]);
    $this->person->forceFill(['last_thread_picks' => []])->save();
    $this->getJson('/ask/messages')->assertJsonPath('setup.defaultRepository', 'acme/second');
});

test('a thread that cannot start says why and leaves nothing behind', function (): void {
    $message = ($this->answered)();
    $this->mock(ThreadStarter::class)->shouldReceive('start')->andThrow(new ThreadAccountUnavailable('No Claude account can run this.'));

    $this->postJson('/ask/threads', ($this->body)($message))->assertUnprocessable()->assertJsonPath('errors.account.0', 'No Claude account can run this.');
    $this->postJson('/ask/threads', ($this->body)($message, ['repo' => 'acme/unknown']))->assertUnprocessable()->assertJsonValidationErrors('repo');
    Repository::query()->update(['is_active' => false]);
    $this->postJson('/ask/threads', ($this->body)($message))->assertJsonValidationErrors('repo');
    expect(Thread::query()->count())->toBe(0)->and($message->refresh()->thread_id)->toBeNull();
});

test('a thread from an answer that can hold data of a sensitive connection is private, and only for its people', function (): void {
    $connection = Connection::factory()->sensitive()->create(['name' => 'Billing', 'slug' => 'billing', 'access' => 'chosen', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]]]]);
    $connection->users()->attach($this->person);
    Http::fake();
    AskMessage::factory()->answered()->create(['user_id' => $this->person->id]);
    askYak($this->person, 'What does Acme pay?');
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'connection_call', 'input' => ['connection' => 'billing', 'tool' => 'read_report', 'arguments' => []]]);
    app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
    askClaudeSays($session, askClaudeAnswers('It pays 900 a month.'));
    // The next answer reads nothing, but Claude remembers.
    $later = askYak($this->person, 'Is that a lot?');
    askClaudeSays($session, askClaudeAnswers('Yes, 900 is a lot.'));
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.sensitiveConnections', [])->assertJsonPath('messages.1.sensitiveConnections', ['Billing'])->assertJsonPath('messages.2.sensitiveConnections', ['Billing']);

    $this->postJson('/ask/threads', ($this->body)($later, ['visibility' => 'team', 'description' => '900 is a lot']))->assertCreated();

    $thread = Thread::query()->sole();
    expect($thread)->visibility->toBe(ThreadVisibility::Private)->publish_acknowledged_at->toBeNull()
        ->and(ThreadConnectionUse::query()->sole())->root_thread_id->toBe($thread->id)->connection_id->toBe($connection->id);
    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertForbidden()->assertDontSee(['900 is a lot', '900 a month']);
});

test('a thread from an answer that read a thread with sensitive data is private too, also when it was asked again', function (string $tool): void {
    $source = Thread::factory()->create(['title' => 'Billing report', 'visibility' => ThreadVisibility::Private, 'created_by_user_id' => $this->person->id, 'owner_user_id' => $this->person->id]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $source->id, 'connection_id' => Connection::factory()->sensitive()->create()->id]);
    $asked = askYak($this->person, 'What did the report say?');
    askClaudeSays(askSessionOf($this->person), ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => $tool, 'input' => $tool === 'read_thread' ? ['thread' => $source->public_id] : ['query' => 'report']]);
    expect($asked->refresh()->sensitive_connection_ids)->toHaveCount(1);
    app(AskConversation::class)->stop($asked);

    $this->postJson('/ask/messages', ['question' => 'What did the report say?', 'instead_of' => $asked->id])->assertCreated();
    $this->postJson('/ask/threads', ($this->body)($this->person->askMessages()->latest('id')->first(), ['visibility' => 'team']))->assertCreated();

    expect(Thread::query()->latest('id')->first()->visibility)->toBe(ThreadVisibility::Private);
})->with(['read_thread', 'find_threads']);

test('a thread that the person was refused holds nothing private and names no connection', function (): void {
    $hidden = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'created_by_user_id' => User::factory(), 'owner_user_id' => User::factory()]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $hidden->id, 'connection_id' => Connection::factory()->sensitive()->create(['name' => 'Payroll'])->id]);
    $asked = askYak($this->person, 'What did they do?');
    askClaudeSays(askSessionOf($this->person), ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'read_thread', 'input' => ['thread' => $hidden->public_id]]);

    expect($asked->refresh()->sensitive_connection_ids)->toBeNull();
    $this->getJson('/ask/messages')->assertOk()->assertDontSee('Payroll');
});

test('a longer conversation with more threads needs no more queries', function (): void {
    $read = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/ask/messages')->assertOk();

        return count(DB::getQueryLog());
    };
    $askAndStart = fn () => AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'thread_id' => Thread::factory()->create(['created_by_user_id' => $this->person->id])->id]);
    $askAndStart();
    $read();
    $withOne = $read();
    $askAndStart();
    $askAndStart();

    expect($read())->toBe($withOne);
    $this->getJson('/ask/messages')->assertJsonPath('messages.2.thread.label', 'Done');
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('hasAsk', true));
});

test('an answer or a failure is new until the person saw it, and one that waits or was stopped never is', function (): void {
    $mine = [];
    foreach (['answered', 'failed', 'stopped', 'waiting'] as $state) {
        $mine[] = AskMessage::factory()->create(['user_id' => $this->person->id, 'state' => $state]);
    }
    $later = AskMessage::factory()->answered()->create(['user_id' => $this->person->id]);
    $isNew = fn (): array => array_column($this->getJson('/ask/messages')->json('messages'), 'isNew');
    expect($isNew())->toBe([true, true, false, false, true]);
    Event::fake([AskMessageChanged::class]);

    $this->postJson('/ask/seen', ['up_to' => $mine[3]->id])->assertNoContent();
    $this->postJson('/ask/seen', ['up_to' => $mine[3]->id])->assertNoContent();
    $this->postJson('/ask/seen', ['up_to' => 0])->assertJsonValidationErrors('up_to');

    expect($isNew())->toBe([false, false, false, false, true])->and($later->refresh()->seen_at)->toBeNull()
        ->and($this->person->askMessages()->whereNotNull('seen_at')->count())->toBe(2);
    Event::assertDispatchedTimes(AskMessageChanged::class, 1);
});

test('a session that goes on hears once about a thread that started meanwhile', function (bool $startsWhileNextWaits): void {
    askYak($this->person, 'First?');
    $session = askSessionOf($this->person);
    $startsWhileNextWaits ? app(AskConversation::class)->ask($this->person, 'Second?') : askClaudeSays($session, askClaudeAnswers('One.'));
    $thread = Thread::factory()->create(['title' => 'Fix [the] <login>', 'created_by_user_id' => $this->person->id]);
    app(AskConversation::class)->keepThread($this->person, $thread, null, "Fix\nit");
    if ($startsWhileNextWaits) {
        askClaudeSays($session, askClaudeAnswers('One.'));
        askNext($this->person);
    } else {
        askYak($this->person, 'Second?');
    }
    askClaudeSays($session, askClaudeAnswers('Two.'));
    askYak($this->person, 'Third?');
    $texts = array_column(askCommandsTo($session, 'turn'), 'text');

    expect($texts)->toHaveCount(3)
        ->and($texts[1])->toContain("\"Fix it\" became [Fix (the) (login)](/threads/{$thread->public_id})")
        ->and($texts[2])->not->toContain($thread->public_id);
})->with(['between two questions' => false, 'while the next one waits' => true]);

test('Claude hears of no thread that somebody else started', function (): void {
    askYak($this->person, 'First?');
    $session = askSessionOf($this->person);
    askClaudeSays($session, askClaudeAnswers('One.'));
    $team = fn (): Thread => Thread::factory()->create();
    AskMessage::factory()->answered()->create(['question' => 'Somebody else?', 'thread_id' => $team()->id]);
    app(AskConversation::class)->keepThread($this->person, $team(), null, 'Mine');

    askYak($this->person, 'Second?');

    expect(askCommandsTo($session, 'turn')[1]['text'])->toContain('"Mine" became')->and(askCommandsTo($session, 'turn')[1]['text'])->not->toContain('Somebody else?');
});

test('a new session hears which question became a thread, once', function (): void {
    $thread = Thread::factory()->create(['title' => 'Fix the login redirect', 'created_by_user_id' => $this->person->id]);
    app(AskConversation::class)->keepThread($this->person, $thread, ($this->answered)(), 'Fix it');

    askYak($this->person, 'How far is it?');
    $text = askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'];

    expect($text)->toContain("(This became the thread [Fix the login redirect](/threads/{$thread->public_id}).)")
        ->and(substr_count($text, $thread->public_id))->toBe(1);
});

test('a new session gets only the newest part of a long conversation', function (): void {
    foreach (['Oldest?', 'Middle?', 'Newest?'] as $question) {
        AskMessage::factory()->answered(str_repeat('a', 19_900))->create(['user_id' => $this->person->id, 'question' => $question]);
    }

    askYak($this->person, 'Now?');
    $text = askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'];

    expect($text)->toContain('Middle?')->toContain('Newest?')->and($text)->not->toContain('Oldest?')
        ->and(strpos($text, 'Middle?'))->toBeLessThan(strpos($text, 'Newest?'));
});

test('a prepared thread waits in its answer, encrypted, without secrets, and nothing starts', function (): void {
    $message = askYak($this->person, 'Make a thread for that');
    $answer = askToPrepare($this->person, [...PREPARED, 'title' => "Search\nghp_abcdefghijklmnopqrstuvwxyz0123456789", 'description' => 'Use ghp_abcdefghijklmnopqrstuvwxyz0123456789.']);
    askClaudeSays(askSessionOf($this->person), askClaudeAnswers('The thread is ready.'));

    expect($answer['is_error'])->toBeFalse()
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('ask_messages')->value('thread_draft'))->not->toContain('Search');
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.id', $message->id)
        ->assertJsonPath('messages.0.threadDraft', ['title' => 'Search [redacted]', 'description' => 'Use [redacted].', 'repo' => 'acme/app', 'kind' => 'fix', 'files' => []]);
});

test('Claude hears what is wrong with a thread, and nothing is kept', function (): void {
    $message = askYak($this->person);

    foreach ([['repository' => 'acme/hidden'], ['title' => ''], ['title' => ['x']], ['title' => str_repeat('x', 121)], ['description' => str_repeat('x', 4001)], ['kind' => 'deploy'], ['files' => [1, 1]]] as $change) {
        expect(askToPrepare($this->person, [...PREPARED, ...$change])['is_error'])->toBeTrue(json_encode($change));
    }

    expect($message->refresh()->thread_draft)->toBeNull();
    $answer = askToPrepare($this->person, array_diff_key(PREPARED, ['repository' => null]));
    expect($answer['content'])->toContain('picks its repository')->and($message->refresh()->thread_draft['repo'])->toBeNull();
});

test('a new session knows the thread that was prepared and not started', function (): void {
    askYak($this->person);
    askToPrepare($this->person, PREPARED);
    $first = askSessionOf($this->person);
    askClaudeSays($first, askClaudeAnswers('The thread is ready.'));
    app(AskSessions::class)->end($first->refresh());

    askYak($this->person, 'Make the title shorter');

    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('did not start: Search the docs')->toContain('Use full-text search.');
});
