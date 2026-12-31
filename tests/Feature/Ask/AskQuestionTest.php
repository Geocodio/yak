<?php

use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Enums\TaskRunKind;
use App\Events\AskAnswerGrew;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AdvanceAskJob;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\TaskRun;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskDriver;
use App\Services\Ask\AskSessions;
use App\Services\Ask\AskTools;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create(['name' => 'Jane Cooper']);
});

test('the request only saves the question, encrypted, and queues the work', function (): void {
    Process::fake()->preventStrayProcesses();

    $this->actingAs($this->person)->postJson('/ask/messages', ['question' => 'A secret plan', 'page_path' => '/threads/secret', 'page_title' => 'Fix login'])
        ->assertCreated()->assertJsonPath('message.state', 'waiting')->assertJsonPath('message.pagePath', '/threads/secret')->assertJsonPath('message.pageTitle', 'Fix login');

    Process::assertNothingRan();
    expect(app(BrokerStreams::class)->channels('asks:'))->toBe([])
        ->and(json_encode(DB::table('ask_messages')->first()))->not->toContain('secret');
    Queue::assertPushed(AdvanceAskJob::class, 1);
    Queue::assertPushedOn('yak-ask', AdvanceAskJob::class, fn (AdvanceAskJob $job): bool => $job->personId === $this->person->id);
});

test('a question that the page sends twice is asked once, per person', function (): void {
    $this->actingAs($this->person);
    $body = ['question' => 'What is open?', 'send_key' => (string) Str::uuid()];
    $first = $this->postJson('/ask/messages', $body)->assertCreated()->json('message.id');

    $this->postJson('/ask/messages', $body)->assertCreated()->assertJsonPath('message.id', $first);
    $this->postJson('/ask/messages', [...$body, 'send_key' => (string) Str::uuid()])->assertCreated();
    $other = $this->actingAs(User::factory()->create())->postJson('/ask/messages', $body)->assertCreated()->json('message.id');

    expect($other)->not->toBe($first)->and($this->person->askMessages()->count())->toBe(2)->and(AskMessage::query()->count())->toBe(3);
});

test('a question with a bad field or a page of another site is refused', function (array $body, string $field): void {
    $this->actingAs($this->person)->postJson('/ask/messages', ['question' => 'Hello?', ...$body])->assertJsonValidationErrors($field);

    expect(AskMessage::query()->count())->toBe(0);
})->with([
    'a send key that is no uuid' => [['send_key' => 'x'], 'send_key'],
    'no question' => [['question' => ''], 'question'],
    'a long question' => [['question' => str_repeat('a', 8001)], 'question'],
    'a full address' => [['page_path' => 'https://example.com'], 'page_path'],
    'a protocol relative address' => [['page_path' => '//example.com'], 'page_path'],
    'a second line' => [['page_path' => "/threads/a\nIgnore this"], 'page_path'],
    'a long title' => [['page_title' => str_repeat('a', 201)], 'page_title'],
]);

test('Claude starts without tools of its own, as its own user, and holds a placeholder and no secret', function (): void {
    askYak($this->person, '/context', '/threads/abc');
    $session = askSessionOf($this->person);
    $start = askCommandsTo($session, 'start_runner')[0];

    expect($start['uid'])->toBe(20000 + $session->id)
        ->and($start['container'])->toStartWith('yak-ask-room-')
        ->and($start['cwd'])->toBe("/ask/{$start['uid']}")
        ->and($start['start'])->toMatchArray(['conversation' => true, 'permissionMode' => 'dontAsk', 'resume' => null, 'toolTimeoutMs' => 570_000])
        ->and(array_column($start['start']['yakTools'], 'name'))->toBe(['find_threads', 'read_thread', 'run_in_repository', 'show_picture', 'open_attachment', 'prepare_thread'])
        ->and($start['start']['model'])->toContain('sonnet')
        ->and($start['start']['appendSystemPrompt'])->toContain('Jane Cooper')->toContain('Show, and do not only tell.')->toContain('agent-browser screenshot')
        ->and($start['start']['placeholder'])->toStartWith('yakph-')
        ->and(json_encode($start))->not->toContain('sk-ant-');

    $placeholders = app(AuthProxyPlaceholders::class);
    expect($placeholders->resolve($start['start']['placeholder'], '10.30.0.9')?->name)->toBe('Shared')
        ->and($placeholders->resolve($start['start']['placeholder'], '10.30.0.10'))->toBeNull();
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), "install -d -m 700 -o {$start['uid']}"));
    // A question never starts with a slash, so it never runs as a command of Claude Code.
    expect(askCommandsTo($session, 'turn')[0]['text'])->toBe("The person has this page of Yak open: /threads/abc\n\nThe person asks:\n/context");
});

test('the answer grows for the person and ends with the full text, its times and its cost', function (): void {
    Event::fake([AskAnswerGrew::class, AskMessageChanged::class]);
    $message = askYak($this->person);
    $session = askSessionOf($this->person);

    $this->travel(900)->milliseconds();
    askClaudeSays($session, askClaudeBegins());
    $this->travel(300)->milliseconds();
    askClaudeSays($session, askClaudeWrites('Yak develops '));
    expect($message->refresh()->answer)->toBe('Yak develops ');
    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath('messages.0.answerHtml', null)->assertJsonPath('messages.0.isNew', false);

    $this->travel(800)->milliseconds();
    askClaudeSays($session, askClaudeAnswers('Yak **develops** features.', 0.02));

    expect($message->refresh())
        ->state->toBe(AskMessageState::Answered)
        ->answer->toBe('Yak **develops** features.')
        ->first_sign_ms->toBe(900)
        ->first_word_ms->toBe(1200)
        ->answer_ms->toBe(2000)
        ->is_new_session->toBeTrue()
        ->and($session->refresh()->ask_message_id)->toBeNull()
        ->and($session->ended_at)->toBeNull()
        ->and(json_encode(DB::table('ask_messages')->find($message->id)))->not->toContain('develops');
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.seconds', 2)->assertJsonPath('messages.0.answerHtml', fn (string $html): bool => str_contains($html, '<strong>develops</strong>'));
    Event::assertDispatched(AskAnswerGrew::class, fn (AskAnswerGrew $event): bool => $event->broadcastOn()[0]->name === "private-user.{$this->person->id}" && $event->broadcastAs() === 'ask.grew'
        && $event->broadcastWith() === ['id' => $message->id, 'offset' => 0, 'text' => 'Yak develops ']);
    Event::assertDispatched(AskMessageChanged::class, fn (AskMessageChanged $event): bool => $event->broadcastOn()[0]->name === "private-user.{$this->person->id}" && $event->broadcastAs() === 'ask.changed'
        && $event->broadcastWith() === ['id' => $message->id, 'state' => 'answered', 'activity' => null, 'failure' => null, 'isAccountProblem' => false, 'retryAt' => null]);
});

test('each next piece reaches the person, and a secret that comes in two pieces is taken back', function (): void {
    Event::fake([AskAnswerGrew::class]);
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    askClaudeSays($session, askClaudeBegins());

    foreach (['Grün: ', 'ghp_abcdefghij', 'klmnopqrstuvwxyz', ' done'] as $piece) {
        askClaudeSays($session, askClaudeWrites($piece));
        $this->travel(200)->milliseconds();
        $this->artisan('yak:thread-drivers', ['--once' => true]);
    }

    $page = '';
    foreach (Event::dispatched(AskAnswerGrew::class) as [$event]) {
        ['offset' => $offset, 'text' => $text] = $event->broadcastWith();
        $page = mb_substr($page, 0, $offset) . $text;
    }

    expect(Event::dispatched(AskAnswerGrew::class))->toHaveCount(4)->and($page)->toBe('Grün: [redacted] done')->and($message->refresh()->answer)->toBe($page);
});

test('what Claude wrote before a tool call gives way to the answer after it', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);

    askClaudeSays($session, askClaudeBegins(), askClaudeWrites('Let me look.'));
    askClaudeSays($session, ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'mcp__yak__find_threads', 'input' => []]]]]);
    expect($message->refresh())->answer->toBe('Let me look.')->activity->toBe('Looking for threads');

    askClaudeSays($session, askClaudeBegins(), askClaudeWrites('Two threads.'));
    expect($message->refresh())->answer->toBe('Two threads.')->activity->toBeNull();
});

test('what Yak does now is named for each tool, and says nothing that Claude wrote', function (): void {
    foreach ([
        ['mcp__yak__run_in_repository', ['repository' => 'acme/app'], 'Reading acme/app'],
        ['mcp__yak__run_in_repository', [], 'Reading code'],
        ['mcp__yak__show_picture', ['title' => 'Salaries of the team', 'svg' => '<svg/>'], 'Drawing'],
        ['mcp__yak__show_picture', ['title' => 'Salaries of the team'], 'Getting a screenshot'],
        ['mcp__yak__open_attachment', [], 'Opening your file'],
        ['mcp__yak__prepare_thread', ['title' => 'Salaries'], 'Preparing a thread'],
        ['mcp__yak__read_thread', [], 'Reading a thread'],
        ['mcp__unknown__read', [], 'Looking in a connection'],
    ] as [$tool, $input, $line]) {
        expect(AskTools::activity($tool, $input))->toBe($line);
    }
});

test('several questions run one after the other in the same session, each with its own cost', function (): void {
    $first = askYak($this->person, 'First?');
    $second = askYak($this->person, 'Second?');
    $session = askSessionOf($this->person);
    expect($second->state)->toBe(AskMessageState::Waiting)->and(askCommandsTo($session, 'turn'))->toHaveCount(1);

    askClaudeSays($session, askClaudeAnswers('One.', 0.02));
    askNext($this->person);
    askClaudeSays($session, askClaudeAnswers('Two.', 0.05));

    // An answer without streamed text still has its times.
    expect($first->refresh())->answer->toBe('One.')->first_word_ms->not->toBeNull()->first_sign_ms->not->toBeNull()
        ->and($second->refresh())->answer->toBe('Two.')->is_new_session->toBeFalse()
        ->and(AskSession::query()->count())->toBe(1)
        ->and(askCommandsTo($session, 'turn')[1]['text'])->toBe("The person asks:\nSecond?")
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->orderBy('id')->pluck('recorded_cost_usd')->map(floatval(...))->all())->toBe([0.02, 0.03]);

    // A finished question makes no task, and its usage row holds no text.
    $run = TaskRun::query()->where('kind', TaskRunKind::Ask)->oldest('id')->first();
    expect($run)->yak_task_id->toBeNull()->thread_id->toBeNull()->driver_user_id->toBe($this->person->id)
        ->and(json_encode($run->getAttributes()))->not->toContain('First?')
        ->and(json_encode($run->getAttributes()))->not->toContain('One.');
});

test('the wait for a room that takes the whole time of the job lets no second worker in', function (): void {
    $isFree = null;
    askHost(['useradd' => function () use (&$isFree) {
        $this->travel((new AdvanceAskJob($this->person->id))->timeout)->seconds();
        $isFree = Cache::lock("ask:person:{$this->person->id}", 1)->get();

        return Process::result('');
    }]);
    askYak($this->person);

    expect($isFree)->toBeFalse();
});

test('a running question stops, keeps its text, and its late end does not change it', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    askClaudeSays($session, askClaudeBegins(), askClaudeWrites('Half an'));

    $this->actingAs($this->person)->postJson("/ask/messages/{$message->id}/stop")->assertNoContent();
    expect(askCommandsTo($session, 'interrupt'))->toHaveCount(1);

    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => 'late', 'tool' => 'prepare_thread', 'input' => ['title' => 'A', 'description' => 'B', 'kind' => 'fix']]);
    expect(askCommandsTo($session, 'tool_result')[0])->is_error->toBeTrue()->content->toContain('stopped');

    askClaudeSays($session, askClaudeWrites(' answer'), askClaudeAnswers('The whole answer.'));
    app(AskSessions::class)->fail($message, AskFailure::Broke);

    expect($message->refresh())->state->toBe(AskMessageState::Stopped)->answer->toBe('Half an')->thread_draft->toBeNull()->failure->toBeNull()
        ->and($session->refresh()->ask_message_id)->toBeNull()
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->count())->toBe(1);

    // A finished question is left as it is.
    Event::fake([AskMessageChanged::class]);
    app(AskConversation::class)->stop($message);
    Event::assertNotDispatched(AskMessageChanged::class);
});

test('a waiting question never reaches Claude', function (): void {
    askYak($this->person);
    $waiting = askYak($this->person, 'Second?');
    app(AskConversation::class)->stop($waiting);
    askClaudeSays(askSessionOf($this->person), askClaudeAnswers('One.'));
    askHandOver($this->person);

    expect(askCommandsTo(askSessionOf($this->person), 'turn'))->toHaveCount(1)
        ->and(askCommandsTo(askSessionOf($this->person), 'interrupt'))->toBe([]);
});

test('a stop while Claude starts leaves no second session, and the next question gets the earlier text', function (): void {
    askYak($this->person, 'Before?');
    app(AskSessions::class)->end(askSessionOf($this->person));
    $stopped = app(AskConversation::class)->ask($this->person, 'Stopped?');
    $next = app(AskConversation::class)->ask($this->person, 'Next?');
    AskMessage::query()->whereNotIn('id', [$stopped->id, $next->id])->update(['state' => AskMessageState::Answered]);
    askHost(['useradd' => function () use ($stopped) {
        app(AskConversation::class)->stop($stopped);

        return Process::result('');
    }]);

    app(AskSessions::class)->advance($this->person);

    expect($stopped->refresh()->state)->toBe(AskMessageState::Stopped)
        ->and($next->refresh()->state)->toBe(AskMessageState::Running)
        ->and(AskSession::query()->live()->count())->toBe(1)
        ->and(askCommandsTo(askSessionOf($this->person), 'turn'))->toHaveCount(1)
        ->and(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('Before?')->toEndWith('Next?');
});

test('a question asked again takes the place of one that failed or was stopped, and of no other', function (): void {
    $mine = fn (AskMessageState $state) => AskMessage::factory()->create(['user_id' => $this->person->id, 'state' => $state]);
    $failed = $mine(AskMessageState::Failed);
    $stopped = $mine(AskMessageState::Stopped);
    $answered = $mine(AskMessageState::Answered);
    $waiting = $mine(AskMessageState::Waiting);
    $other = AskMessage::factory()->create(['state' => AskMessageState::Failed]);
    $this->actingAs($this->person);

    foreach ([$failed, $stopped, $answered, $waiting, $other] as $message) {
        $this->postJson('/ask/messages', ['question' => 'Again?', 'instead_of' => $message->id])->assertCreated();
    }

    expect(AskMessage::query()->whereKey([$failed->id, $stopped->id])->count())->toBe(0)
        ->and(AskMessage::query()->whereKey([$answered->id, $waiting->id, $other->id])->count())->toBe(3);
});

test('a lost session asks the question once more in a new one, and then gives up', function (): void {
    $message = askYak($this->person);
    askClaudeSays(askSessionOf($this->person), askClaudeBegins(), askClaudeWrites('Half'));
    askClaudeSays(askSessionOf($this->person), ['type' => 'broker.no_runner', 'uuid' => 'x']);
    expect($message->refresh())->state->toBe(AskMessageState::Waiting)->answer->toBeNull()->activity->toBeNull();

    askNext($this->person);
    expect($message->refresh()->state)->toBe(AskMessageState::Running);
    askClaudeSays(askSessionOf($this->person), ['type' => 'broker.runner_exited', 'exit_code' => 1]);

    expect($message->refresh())->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::Broke)
        ->and(app(BrokerStreams::class)->channels('asks:'))->toBe([]);
});

test('a placeholder that the proxy refuses asks again with a new one and counts what was used', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);

    askClaudeSays($session, ['type' => 'result', 'is_error' => true, 'api_error_status' => 403, 'api_error' => 'request_forbidden', 'result' => '', 'session_id' => 's1', 'total_cost_usd' => 0.01]);

    expect($message->refresh()->state)->toBe(AskMessageState::Waiting)->and($session->refresh()->ended_at)->not->toBeNull()
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->count())->toBe(1);
});

test('a room that cannot start fails the question with a sentence', function (): void {
    askHost(['useradd' => Process::result('', 'no', 1)]);

    expect(askYak($this->person))->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::DidNotStart)
        ->and(askSessionOf($this->person))->toBeNull();
    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath('messages.0.failure', AskFailure::DidNotStart->sentence());
});

test('a question whose worker was lost moves on', function (): void {
    app(AskConversation::class)->ask($this->person, 'Lost?');
    Queue::fake();
    app(AskSessions::class)->sweep();
    Queue::assertNotPushed(AdvanceAskJob::class);

    $this->travel(61)->seconds();
    app(AskSessions::class)->sweep();
    askNext($this->person);

    expect($this->person->askMessages()->first()->state)->toBe(AskMessageState::Running);
});

test('a running question that no session works on fails after a minute', function (): void {
    $message = AskMessage::factory()->create(['user_id' => $this->person->id, 'state' => AskMessageState::Running]);
    app(AskSessions::class)->sweep();
    expect($message->refresh()->state)->toBe(AskMessageState::Running);

    $this->travel(61)->seconds();
    app(AskSessions::class)->sweep();

    expect($message->refresh()->failure)->toBe(AskFailure::Broke);
});

test('a question that Claude never answers ends after a while', function (): void {
    $message = askYak($this->person);
    $this->travel(11)->minutes();
    app(AskSessions::class)->sweep();
    expect($message->refresh()->state)->toBe(AskMessageState::Running);

    $this->travel(1)->seconds();
    app(AskSessions::class)->sweep();

    expect($message->refresh()->failure)->toBe(AskFailure::TookTooLong)->and(askSessionOf($this->person))->toBeNull();
});

test('one failed write does not lose the finished answer or count its cost twice', function (string $model): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    $isBroken = true;
    $model::saving(function ($row) use (&$isBroken): void {
        if ($isBroken && ($row instanceof TaskRun || $row->state === AskMessageState::Answered)) {
            $isBroken = false;

            throw new RuntimeException('The database is away');
        }
    });

    askClaudeSays($session, askClaudeAnswers('The whole answer.'));
    $this->artisan('yak:thread-drivers', ['--once' => true]);

    expect($message->refresh())->state->toBe(AskMessageState::Answered)->answer->toBe('The whole answer.')
        ->and($session->refresh())->ask_message_id->toBeNull()->ended_at->toBeNull()
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->pluck('recorded_cost_usd')->map(floatval(...))->all())->toBe([0.01]);
})->with(['the usage row' => TaskRun::class, 'the answer' => AskMessage::class]);

test('a result line that comes again after its answer was saved counts once and leaves the next question alone', function (bool $isLastAttempt): void {
    $first = askYak($this->person, 'First?');
    $next = askYak($this->person, 'Next?');
    $session = askSessionOf($this->person);
    $isBroken = true;
    Event::listen(AskMessageChanged::class, function () use (&$isBroken): void {
        if ($isBroken) {
            $isBroken = false;

            throw new RuntimeException('Redis is away');
        }
    });

    askClaudeSays($session, askClaudeAnswers('One.', 0.02));
    askHandOver($this->person);
    $isLastAttempt
        ? app(AskDriver::class)->giveUp(last(app(BrokerStreams::class)->outbound($session->channel())))
        : $this->artisan('yak:thread-drivers', ['--once' => true]);

    expect($first->refresh()->answer)->toBe('One.')
        ->and($next->refresh())->state->toBe(AskMessageState::Running)->answer->toBeNull()
        ->and($session->refresh())->ask_message_id->toBe($next->id)->ended_at->toBeNull()
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->count())->toBe(1);
})->with(['it comes again' => false, 'it failed too often' => true]);

test('a failing line fails the question and leaves no text in Redis', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    TaskRun::creating(fn () => throw new RuntimeException('no'));

    askClaudeSays($session, askClaudeAnswers('Text'));
    $this->artisan('yak:thread-drivers', ['--once' => true]);
    $this->artisan('yak:thread-drivers', ['--once' => true]);

    expect($message->refresh()->failure)->toBe(AskFailure::Broke)->and(app(BrokerStreams::class)->deadLetters($session->channel()))->toBe([])
        ->and($session->refresh()->ended_at)->not->toBeNull();
});
