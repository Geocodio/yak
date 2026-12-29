<?php

use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Models\AskMessage;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/AskHelpers.php';

/* What the pages of Ask Yak read and change: the account, what was seen, and the threads that start from the conversation. */
beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($this->person);
});

describe('the account of the conversation', function (): void {
    test('the next question runs on the account the person picked, and the conversation is still there', function (): void {
        askYak($this->person, 'First?');
        askClaudeSays(askSessionOf($this->person), askClaudeAnswers('One.'));
        $own = ClaudeAccount::factory()->create(['name' => 'Jane', 'owner_user_id' => $this->person->id, 'validated_at' => now()]);

        $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => $own->id])->assertRedirect()->assertSessionHasNoErrors();
        askYak($this->person, 'Second?');

        $start = askCommandsTo(askSessionOf($this->person), 'start_runner')[0];
        expect(app(AuthProxyPlaceholders::class)->resolve($start['start']['placeholder'], '10.30.0.9')?->name)->toBe('Jane');
        $this->getJson('/ask/messages')->assertJsonPath('messages.0.answer', 'One.')->assertJsonCount(2, 'messages')->assertJsonPath('setup.accountName', 'Jane');

        $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => null])->assertSessionHasNoErrors();
        $this->getJson('/ask/messages')->assertJsonPath('setup.accountName', 'Shared');
    });

    test('an account of somebody else, or one that cannot run, is refused', function (): void {
        $other = ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id, 'validated_at' => now()]);

        $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => $other->id])->assertSessionHasErrors('account_id');
        $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => 999])->assertSessionHasErrors('account_id');

        foreach (['invalid', 'expired'] as $state) {
            $own = ClaudeAccount::factory()->{$state}()->create(['name' => 'Jane', 'owner_user_id' => $this->person->id, 'validated_at' => now()]);
            $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => $own->id])->assertSessionHasErrors(['account_id' => 'Jane needs a new secret. Replace the secret, then pick it again.']);
        }

        expect($this->person->refresh()->ask_claude_account_id)->toBeNull();
    });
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
});

test('every signed-in person has Ask Yak without any setting', function (): void {
    $this->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('hasAsk', true));
});

test('a page of another person cannot write into this conversation', function (): void {
    $this->postJson('/ask/messages', ['question' => 'Hello?'], ['X-Ask-Person' => (string) ($this->person->id + 1)])->assertConflict();
});

test('a question with no Claude account at all says where to pick one', function (): void {
    ClaudeAccount::query()->delete();

    $this->postJson('/ask/messages', ['question' => 'Hello?'])->assertSuccessful();
    askNext($this->person);

    $this->getJson('/ask/messages')->assertOk()->assertJsonPath('messages.0.failure', AskFailure::NoAccount->sentence())->assertJsonPath('setup.accountName', null);
});

test('an answer is new until the person saw it, in every window', function (): void {
    $messages = AskMessage::factory()->answered()->count(2)->create(['user_id' => $this->person->id]);
    $other = AskMessage::factory()->answered()->create();
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.isNew', true);
    Event::fake([AskMessageChanged::class]);

    $this->postJson('/ask/seen', ['up_to' => $messages[0]->id])->assertNoContent();

    $this->getJson('/ask/messages')->assertJsonPath('messages.0.isNew', false)->assertJsonPath('messages.1.isNew', true);
    Event::assertDispatched(AskMessageChanged::class);
    $this->postJson('/ask/seen', ['up_to' => $other->id])->assertNoContent();
    expect($other->refresh()->seen_at)->toBeNull();
});

test('a question that failed is new until the person saw it, and one that waits or was stopped never is', function (): void {
    foreach ([AskMessageState::Failed, AskMessageState::Stopped, AskMessageState::Waiting] as $state) {
        AskMessage::factory()->create(['user_id' => $this->person->id, 'state' => $state, 'failure' => $state === AskMessageState::Failed ? AskFailure::Broke : null]);
    }
    $isNew = fn (): array => array_column($this->getJson('/ask/messages')->json('messages'), 'isNew');
    expect($isNew())->toBe([true, false, false]);

    $this->postJson('/ask/seen', ['up_to' => $this->person->askMessages()->max('id')])->assertNoContent();

    expect($isNew())->toBe([false, false, false])->and($this->person->askMessages()->whereNotNull('seen_at')->count())->toBe(1);
});

test('a question that is asked again takes the place of the one that failed, and never of an answer or of somebody else', function (): void {
    $failed = AskMessage::factory()->create(['user_id' => $this->person->id, 'state' => AskMessageState::Failed, 'failure' => AskFailure::Broke]);
    $answered = AskMessage::factory()->answered()->create(['user_id' => $this->person->id]);
    $other = AskMessage::factory()->create(['state' => AskMessageState::Failed, 'failure' => AskFailure::Broke]);

    foreach ([$failed, $answered, $other] as $message) {
        $this->postJson('/ask/messages', ['question' => 'Again?', 'instead_of' => $message->id])->assertCreated();
    }

    expect($failed->fresh())->toBeNull()->and($answered->fresh())->not->toBeNull()->and($other->fresh())->not->toBeNull();
});

describe('a thread from the conversation', function (): void {
    beforeEach(function (): void {
        Repository::factory()->create(['slug' => 'acme/app', 'name' => 'app', 'is_default' => true]);
        $this->message = AskMessage::factory()->answered('Two rules match. secret-plan stays here.')->create(['user_id' => $this->person->id, 'question' => 'Why does login redirect twice?']);
        $this->body = ['send_key' => (string) Str::uuid(), 'message_id' => $this->message->id, 'title' => 'Fix the login redirect', 'has_seen_title' => true, 'repo' => 'acme/app', 'mode' => 'fix', 'description' => "Fix the login redirect\n\nWhat we know:\n- Two rules match."];
    });

    test('is a normal thread with exactly the text the person saw', function (): void {
        $this->postJson('/ask/threads', $this->body)->assertCreated()->assertJsonPath('message.id', $this->message->id)->assertJsonPath('message.thread.title', 'Fix the login redirect');

        $thread = Thread::query()->sole();
        $task = $thread->tasks()->sole();
        expect($thread)->created_by_user_id->toBe($this->person->id)->title->toBe('Fix the login redirect')->title_source->toBe(ThreadTitleSource::Typed)->repo->toBe('acme/app')
            ->and($task->mode)->toBe(TaskMode::Fix)
            ->and($task->description)->toContain('Two rules match.')->not->toContain('secret-plan');

        // A teammate reads the thread and finds no way back to the conversation.
        $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertOk()->assertDontSee('secret-plan')->assertDontSee('Why does login redirect twice?');
        $this->getJson('/ask/messages')->assertJsonPath('messages', []);
    });

    test('starts once, also after a double click or a lost answer', function (): void {
        $this->postJson('/ask/threads', $this->body)->assertCreated();
        $this->postJson('/ask/threads', $this->body)->assertCreated();
        $this->postJson('/ask/threads', [...$this->body, 'message_id' => null, 'send_key' => $key = (string) Str::uuid()])->assertCreated()->assertJsonPath('message.answer', null);
        $this->postJson('/ask/threads', [...$this->body, 'message_id' => null, 'send_key' => $key])->assertCreated();

        expect(Thread::query()->count())->toBe(2)->and($this->person->askMessages()->count())->toBe(2);
    });

    test('that was saved without its line in the conversation gets the line on the next try', function (?int $messageId): void {
        $body = [...$this->body, ...($messageId === null ? ['message_id' => null] : [])];
        $thread = Thread::factory()->create(['title' => 'Fix the login redirect', 'created_by_user_id' => $this->person->id, 'send_key' => $this->body['send_key']]);

        $this->postJson('/ask/threads', $body)->assertCreated()->assertJsonPath('message.thread.id', $thread->public_id);
        $this->postJson('/ask/threads', $body)->assertCreated();

        expect(Thread::query()->count())->toBe(1)->and($this->person->askMessages()->count())->toBe($messageId === null ? 2 : 1);
    })->with(['from an answer' => [1], 'from the palette' => [null]]);

    test('becomes private when the person chose so before the second try, and a second try never opens it', function (bool $hasLine): void {
        $this->postJson('/ask/threads', [...$this->body, 'visibility' => 'team'])->assertCreated();
        $hasLine ?: $this->message->update(['thread_id' => null]);

        $this->postJson('/ask/threads', [...$this->body, 'visibility' => 'private'])->assertCreated()->assertJsonPath('message.thread.isPrivate', true);
        $this->postJson('/ask/threads', [...$this->body, 'visibility' => 'team'])->assertCreated()->assertJsonPath('message.thread.isPrivate', true);

        expect(Thread::query()->sole()->visibility)->toBe(ThreadVisibility::Private);
    })->with(['the answer got lost' => [true], 'the line got lost' => [false]]);

    test('started at once from the palette still gets a better title', function (): void {
        $this->postJson('/ask/threads', [...$this->body, 'message_id' => null, 'has_seen_title' => 0])->assertCreated();

        expect(Thread::query()->sole()->title_source)->toBe(ThreadTitleSource::FirstLine);
    });

    test('is private when the threads of this person start private', function (): void {
        $this->person->forceFill(['default_thread_visibility' => ThreadVisibility::Private])->save();
        $this->getJson('/ask/messages')->assertJsonPath('setup.isPrivateByDefault', true);

        $this->postJson('/ask/threads', $this->body)->assertCreated();

        expect(Thread::query()->sole()->visibility)->toBe(ThreadVisibility::Private);
    });

    test('that cannot start says why and leaves nothing behind', function (): void {
        $this->mock(ThreadStarter::class)->shouldReceive('start')->andThrow(new ThreadAccountUnavailable('No Claude account can run this.'));

        $this->postJson('/ask/threads', $this->body)->assertUnprocessable()->assertJsonPath('errors.account.0', 'No Claude account can run this.');
        $this->postJson('/ask/threads', [...$this->body, 'repo' => 'acme/unknown'])->assertUnprocessable()->assertJsonValidationErrors('repo');
        expect(Thread::query()->count())->toBe(0)->and($this->message->refresh()->thread_id)->toBeNull();
    });

    test('from an answer that can hold data of a sensitive connection is private, and only for people who may use it', function (): void {
        $connection = Connection::factory()->sensitive()->create(['name' => 'Billing', 'slug' => 'billing', 'access' => 'chosen', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]]]]);
        $connection->users()->attach($this->person);
        Http::fake();
        askYak($this->person, 'What does Acme pay?');
        $session = askSessionOf($this->person);
        askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'connection_call', 'input' => ['connection' => 'billing', 'tool' => 'read_report', 'arguments' => []]]);
        app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
        askClaudeSays($session, askClaudeAnswers('It pays 900 a month.'));
        // The next answer reads nothing, but Claude remembers.
        $later = askYak($this->person, 'Is that a lot?');
        askClaudeSays($session, askClaudeAnswers('Yes, 900 is a lot.'));
        $this->getJson('/ask/messages')->assertJsonPath('messages.0.sensitiveConnections', [])->assertJsonPath('messages.2.sensitiveConnections', ['Billing']);

        $this->postJson('/ask/threads', [...$this->body, 'message_id' => $later->id, 'visibility' => 'team', 'description' => '900 is a lot'])->assertCreated();

        $thread = Thread::query()->sole();
        expect($thread)->visibility->toBe(ThreadVisibility::Private)->publish_acknowledged_at->toBeNull()
            ->and(ThreadConnectionUse::query()->sole())->root_thread_id->toBe($thread->id)->connection_id->toBe($connection->id);
        $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertForbidden()->assertDontSee(['900 is a lot', '900 a month']);
    });

    test('from an answer that read a thread with sensitive data is private too, also when the question was asked again', function (string $tool): void {
        $source = Thread::factory()->create(['title' => 'Billing report', 'visibility' => ThreadVisibility::Private, 'created_by_user_id' => $this->person->id, 'owner_user_id' => $this->person->id]);
        ThreadConnectionUse::factory()->create(['root_thread_id' => $source->id, 'connection_id' => Connection::factory()->sensitive()->create()->id]);
        $asked = askYak($this->person, 'What did the report say?');
        askClaudeSays(askSessionOf($this->person), ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => $tool, 'input' => $tool === 'read_thread' ? ['thread' => $source->public_id] : ['query' => 'report']]);
        expect($asked->refresh()->sensitive_connection_ids)->toHaveCount(1);
        app(AskConversation::class)->stop($asked);

        $this->postJson('/ask/messages', ['question' => 'What did the report say?', 'instead_of' => $asked->id])->assertCreated();
        $again = $this->person->askMessages()->latest('id')->first();
        $this->postJson('/ask/threads', [...$this->body, 'message_id' => $again->id, 'visibility' => 'team'])->assertCreated();

        expect(Thread::query()->latest('id')->first()->visibility)->toBe(ThreadVisibility::Private);
    })->with(['read_thread', 'find_threads']);

    test('is not held private by a thread that the person was refused', function (): void {
        $hidden = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'created_by_user_id' => User::factory(), 'owner_user_id' => User::factory()]);
        ThreadConnectionUse::factory()->create(['root_thread_id' => $hidden->id, 'connection_id' => Connection::factory()->sensitive()->create(['name' => 'Payroll'])->id]);
        $asked = askYak($this->person, 'What did they do?');
        askClaudeSays(askSessionOf($this->person), ['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'read_thread', 'input' => ['thread' => $hidden->public_id]]);

        expect($asked->refresh()->sensitive_connection_ids)->toBeNull();
        $this->getJson('/ask/messages')->assertOk()->assertDontSee('Payroll');
    });

    test('cannot start from a question of somebody else', function (): void {
        $this->actingAs(User::factory()->create())->postJson('/ask/threads', $this->body)->assertNotFound();
        expect(Thread::query()->count())->toBe(0);
    });

    test('is not named to a person who can no longer open it', function (): void {
        $thread = Thread::factory()->create(['title' => 'Hidden work', 'created_by_user_id' => User::factory()->create()->id, 'visibility' => ThreadVisibility::Private]);
        $this->message->update(['thread_id' => $thread->id]);

        $this->getJson('/ask/messages')->assertOk()->assertJsonPath('messages.0.thread', null)->assertDontSee('Hidden work');
    });
});

test('usage counts questions as their own work and lists only your own', function (): void {
    $this->travelTo('2026-12-17 12:00:00');
    $account = ClaudeAccount::query()->sole();
    $teammate = User::factory()->create(['name' => 'Priya Shah']);

    foreach ([[$this->person, 1, 0.5], [$this->person, 2, 0.25], [$teammate, 3, 2.0]] as [$user, $hoursAgo, $cost]) {
        TaskRun::factory()->create(['yak_task_id' => null, 'kind' => TaskRunKind::Ask, 'claude_account_id' => $account->id, 'driver_user_id' => $user->id, 'cost_usd' => 0, 'recorded_cost_usd' => $cost, 'started_at' => now()->subHours($hoursAgo)]);
    }

    $page = $this->get(route('usage'))->assertInertia(fn (Assert $page) => $page
        ->where('breakdown.0.groups.ask', ['runs' => 3, 'costUsd' => 2.75])
        ->where('breakdown.0.groups.thread', ['runs' => 0, 'costUsd' => 0]));
    $version = $page->viewData('page')['version'];

    $detail = $this->get(route('usage', ['detail' => ['account' => $account->id, 'group' => 'ask', 'days' => 14, 'limit' => 10]]), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'UsageLimits/Index', 'X-Inertia-Partial-Data' => 'usageDetail'])
        ->assertJsonPath('props.usageDetail.itemCount', 1)
        ->assertJsonPath('props.usageDetail.items.0.detail', '2 questions')
        ->assertJsonPath('props.usageDetail.items.0.costUsd', 0.75);
    expect($detail->getContent())->not->toContain('Priya');

    $this->get('/costs')->assertInertia(fn (Assert $page) => $page
        ->where('summary.claudeCode.amount', 2.75)->where('summary.claudeCode.questions', 3)->where('summary.claudeCode.tasks', 0)
        ->has('chart.buckets', 1)->where('chart.buckets.0.claudeCode', 2.75)
        ->has('breakdown', 1)->where('breakdown.0.sources.ask', 2.75)->where('breakdown.0.total', 2.75)->where('breakdown.0.tasks', 0)
        ->where('filters.sources', fn ($sources): bool => $sources->contains('ask')));
    $this->get('/costs?source=ask')->assertInertia(fn (Assert $page) => $page->where('summary.claudeCode.amount', 2.75));
    $this->get('/costs?repo=acme/app')->assertInertia(fn (Assert $page) => $page->where('summary.claudeCode.amount', 0)->has('breakdown', 0));
    $this->get('/costs?source=slack')->assertInertia(fn (Assert $page) => $page->where('summary.claudeCode.amount', 0)->has('breakdown', 0));
});

test('a session that goes on hears once about a thread that started meanwhile', function (): void {
    $message = askYak($this->person, 'Why does login redirect twice?');
    $session = askSessionOf($this->person);
    askClaudeSays($session, askClaudeAnswers('Two rules match.'));
    $this->travel(1)->minutes();
    $thread = Thread::factory()->create(['title' => 'Fix the login redirect', 'created_by_user_id' => $this->person->id]);
    app(AskConversation::class)->keepThread($this->person, $thread, $message->refresh(), 'Fix it');
    $this->travel(1)->minutes();

    askYak($this->person, 'How far is it?');
    askClaudeSays($session, askClaudeAnswers('It works on it.'));
    $this->travel(1)->minutes();
    askYak($this->person, 'And now?');

    $turns = askCommandsTo($session, 'turn');
    expect($turns)->toHaveCount(3)
        ->and($turns[1]['text'])->toContain("[Fix the login redirect](/threads/{$thread->public_id})")
        ->and($turns[2]['text'])->not->toContain('Fix the login redirect');
});

test('a thread that starts while the next question waits is told once', function (): void {
    $start = function (string $title): Thread {
        $thread = Thread::factory()->create(['title' => $title, 'created_by_user_id' => $this->person->id]);
        app(AskConversation::class)->keepThread($this->person, $thread, null, $title);

        return $thread;
    };
    askYak($this->person, 'First?');
    $session = askSessionOf($this->person);
    app(AskConversation::class)->ask($this->person, 'Second?');
    $thread = $start('Started while it waits');
    askClaudeSays($session, askClaudeAnswers('One.'));
    askNext($this->person);
    askClaudeSays($session, askClaudeAnswers('Two.'));
    askYak($this->person, 'Third?');
    $texts = array_column(askCommandsTo($session, 'turn'), 'text');

    expect(substr_count(implode($texts), "/threads/{$thread->public_id}"))->toBe(1)->and($texts[1])->toContain("/threads/{$thread->public_id}");
});

test('Claude does not hear of a thread that the person can no longer open', function (): void {
    $thread = Thread::factory()->create(['title' => 'Hidden work', 'created_by_user_id' => User::factory()->create()->id, 'visibility' => ThreadVisibility::Private]);
    AskMessage::factory()->answered('Two rules match.')->create(['user_id' => $this->person->id, 'thread_id' => $thread->id]);
    askYak($this->person, 'How far is it?');

    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('Two rules match.')->not->toContain('Hidden work')->not->toContain($thread->public_id);
});

test('Claude hears that a question became a thread', function (): void {
    $thread = Thread::factory()->create(['title' => 'Fix the login redirect', 'created_by_user_id' => $this->person->id]);
    $message = AskMessage::factory()->answered('Two rules match.')->create(['user_id' => $this->person->id]);
    app(AskConversation::class)->keepThread($this->person, $thread, $message, 'Fix it');
    askYak($this->person, 'How far is it?');

    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain($thread->public_id);
});
