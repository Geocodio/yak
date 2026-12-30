<?php

use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Enums\TaskRunKind;
use App\Events\AskAnswerGrew;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AdvanceAskJob;
use App\Jobs\Ask\CloseAskSessionJob;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskDriver;
use App\Services\Ask\AskSessions;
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

describe('one question', function (): void {
    test('the request only saves the question and queues the work', function (): void {
        Process::fake()->preventStrayProcesses();

        $this->actingAs($this->person)->postJson('/ask/messages', ['question' => 'What is open?', 'page_path' => '/threads/abc', 'page_title' => 'Fix login'])
            ->assertCreated()->assertJsonPath('message.state', 'waiting')->assertJsonPath('message.pagePath', '/threads/abc');

        Process::assertNothingRan();
        expect(app(BrokerStreams::class)->channels('asks:'))->toBe([]);
        Queue::assertPushed(AdvanceAskJob::class, 1);
    });

    test('a question that the page sends twice is asked once, and the same words later are a new question', function (): void {
        $this->actingAs($this->person);
        $body = ['question' => 'What is open?', 'send_key' => (string) Str::uuid()];
        $first = $this->postJson('/ask/messages', $body)->assertCreated()->json('message.id');

        $this->postJson('/ask/messages', $body)->assertCreated()->assertJsonPath('message.id', $first);
        $this->postJson('/ask/messages', [...$body, 'send_key' => (string) Str::uuid()])->assertCreated();
        $this->actingAs(User::factory()->create())->postJson('/ask/messages', $body)->assertCreated();

        expect($this->person->askMessages()->count())->toBe(2)->and(AskMessage::query()->count())->toBe(3);
        $this->postJson('/ask/messages', ['question' => 'A', 'send_key' => 'x'])->assertUnprocessable();
    });

    test('Claude starts without tools of its own, as its own user, and holds a placeholder and no secret', function (): void {
        askYak($this->person);
        $session = askSessionOf($this->person);
        $start = askCommandsTo($session, 'start_runner')[0];

        expect($start['uid'])->toBe(20000 + $session->id)
            ->and($start['container'])->toStartWith('yak-ask-room-')
            ->and($start['start']['conversation'])->toBeTrue()
            ->and(array_column($start['start']['yakTools'], 'name'))->toBe(['find_threads', 'read_thread', 'run_in_repository', 'show_picture', 'open_attachment', 'prepare_thread'])
            ->and($start['start']['model'])->toContain('sonnet')
            ->and($start['start']['placeholder'])->toStartWith('yakph-')
            ->and(json_encode($start))->not->toContain('sk-ant-');

        $account = app(AuthProxyPlaceholders::class)->resolve($start['start']['placeholder'], '10.30.0.9');
        expect($account?->name)->toBe('Shared')
            ->and(app(AuthProxyPlaceholders::class)->resolve($start['start']['placeholder'], '10.30.0.10'))->toBeNull();
        Process::assertRan(fn ($process): bool => str_contains(askCommand($process), "install -d -m 700 -o {$start['uid']}"));
    });

    test('a question never starts with a slash, so it never runs as a command of Claude Code', function (): void {
        askYak($this->person, '/context');

        expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toBe("The person asks:\n/context");
    });

    test('the answer grows for the person and ends with the full text, its times and its cost', function (): void {
        Event::fake([AskAnswerGrew::class]);
        $this->freezeTime();
        $message = askYak($this->person);
        $session = askSessionOf($this->person);

        $this->travel(900)->milliseconds();
        askClaudeSays($session, askClaudeBegins());
        $this->travel(300)->milliseconds();
        askClaudeSays($session, askClaudeWrites('Yak develops '));
        expect($message->refresh()->answer)->toBe('Yak develops ');

        $this->travel(800)->milliseconds();
        askClaudeSays($session, askClaudeAnswers('Yak develops features.', 0.02));

        expect($message->refresh())
            ->state->toBe(AskMessageState::Answered)
            ->answer->toBe('Yak develops features.')
            ->first_sign_ms->toBe(900)
            ->first_word_ms->toBe(1200)
            ->answer_ms->toBe(2000)
            ->is_new_session->toBeTrue();
        Event::assertDispatched(AskAnswerGrew::class, fn (AskAnswerGrew $event): bool => $event->broadcastOn()[0]->name === "private-user.{$this->person->id}" && $event->broadcastWith() === ['id' => $message->id, 'offset' => 0, 'text' => 'Yak develops ']);
        expect($session->refresh()->ask_message_id)->toBeNull()->and($session->ended_at)->toBeNull();
    });

    test('each next piece reaches the person, and a secret that comes in two pieces is taken back', function (): void {
        Event::fake([AskAnswerGrew::class]);
        $this->freezeTime();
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

    test('the text is encrypted in the database', function (): void {
        $message = askYak($this->person, 'A secret plan', '/threads?query=secret');
        askClaudeSays(askSessionOf($this->person), askClaudeAnswers('A secret answer'));

        expect(json_encode(DB::table('ask_messages')->find($message->id)))->not->toContain('secret');
    });
});

describe('several questions', function (): void {
    test('they run one after the other in the same session', function (): void {
        $first = askYak($this->person, 'First?');
        $second = askYak($this->person, 'Second?');
        $session = askSessionOf($this->person);

        expect($second->state)->toBe(AskMessageState::Waiting)->and(askCommandsTo($session, 'turn'))->toHaveCount(1);

        askClaudeSays($session, askClaudeAnswers('One.'));
        askNext($this->person);

        expect($first->refresh()->answer)->toBe('One.')
            ->and($second->refresh())->state->toBe(AskMessageState::Running)->is_new_session->toBeFalse()
            ->and(AskSession::query()->count())->toBe(1)
            ->and(askCommandsTo($session, 'turn')[1]['text'])->toBe("The person asks:\nSecond?");
    });

    test('the cost of each question is its own part of the session', function (): void {
        askYak($this->person);
        $session = askSessionOf($this->person);
        askClaudeSays($session, askClaudeAnswers('One.', 0.02));
        askYak($this->person);
        askClaudeSays($session, askClaudeAnswers('Two.', 0.05));

        expect(TaskRun::query()->where('kind', TaskRunKind::Ask)->pluck('recorded_cost_usd')->map(floatval(...))->all())->toBe([0.02, 0.03]);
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

    test('a full room gives the place of a quiet conversation, and else the question waits for the next end', function (): void {
        config(['yak.ask.sessions' => 1]);
        askYak($this->person);
        $first = askSessionOf($this->person);
        $waiting = askYak($other = User::factory()->create());

        expect($waiting)->state->toBe(AskMessageState::Waiting)->activity->toBe('Waiting for a free place')
            ->and($first->refresh()->ended_at)->toBeNull();

        $handOvers = askHandOvers($this->person);
        askClaudeSays($first, askClaudeAnswers('One.'));
        expect(askHandOvers($this->person))->toBe($handOvers);
        askNext($other);

        expect($waiting->refresh())->state->toBe(AskMessageState::Running)->activity->toBeNull()
            ->and($first->refresh()->ended_at)->not->toBeNull()
            ->and(AskSession::query()->live()->count())->toBe(1);
    });

    test('two people have two sessions', function (): void {
        askYak($this->person);
        askYak($other = User::factory()->create());

        expect(askSessionOf($this->person)->id)->not->toBe(askSessionOf($other)->id)
            ->and(askSessionOf($this->person)->systemUserId())->not->toBe(askSessionOf($other)->systemUserId());
    });
});

describe('stop', function (): void {
    test('a running question stops, keeps its text, and its late end does not change it', function (): void {
        $message = askYak($this->person);
        $session = askSessionOf($this->person);
        askClaudeSays($session, askClaudeBegins(), askClaudeWrites('Half an'));

        $this->actingAs($this->person)->postJson("/ask/messages/{$message->id}/stop")->assertNoContent();
        expect(askCommandsTo($session, 'interrupt'))->toHaveCount(1);

        askClaudeSays($session, askClaudeWrites(' answer'), askClaudeAnswers('The whole answer.'));

        expect($message->refresh())->state->toBe(AskMessageState::Stopped)->answer->toBe('Half an')
            ->and($session->refresh()->ask_message_id)->toBeNull()
            ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->count())->toBe(1);
    });

    test('a waiting question never reaches Claude', function (): void {
        askYak($this->person);
        $waiting = askYak($this->person, 'Second?');
        app(AskConversation::class)->stop($waiting);
        askClaudeSays(askSessionOf($this->person), askClaudeAnswers('One.'));
        askHandOver($this->person);

        expect(askCommandsTo(askSessionOf($this->person), 'turn'))->toHaveCount(1);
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

    test('when Claude does not confirm a stop, the next question goes on after a minute', function (): void {
        $message = askYak($this->person);
        $lost = askSessionOf($this->person);
        app(AskConversation::class)->stop($message);
        $next = askYak($this->person, 'Next?');

        $this->travel(2)->minutes();
        app(AskSessions::class)->sweep();
        askNext($this->person);

        expect($lost->refresh()->ended_at)->not->toBeNull()->and($next->refresh()->state)->toBe(AskMessageState::Running);
    });
});

describe('the account', function (): void {
    test('a change of account needs a new session, and the conversation is still there', function (): void {
        askYak($this->person, 'What is a thread?');
        $first = askSessionOf($this->person);
        askClaudeSays($first, askClaudeAnswers('A place where Yak works.'));
        $own = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
        $this->person->forceFill(['ask_claude_account_id' => $own->id])->save();

        askYak($this->person, 'And a sub-thread?');
        $second = askSessionOf($this->person);

        expect($second->claude_account_id)->toBe($own->id)
            ->and($first->refresh()->ended_at)->not->toBeNull()
            ->and(askCommandsTo($second, 'turn')[0]['text'])->toContain('Person: What is a thread?')->toContain('Yak: A place where Yak works.')->toEndWith('And a sub-thread?')
            ->and($this->person->askMessages()->count())->toBe(2);
        Queue::assertPushed(CloseAskSessionJob::class, fn (CloseAskSessionJob $job): bool => $job->sessionId === $first->id);

        askClaudeSays($second, askClaudeAnswers('A smaller one.'));
        expect(TaskRun::query()->where('kind', TaskRunKind::Ask)->pluck('claude_account_id')->all())->toBe([$first->claude_account_id, $own->id]);
    });

    test('an own account at its limit gives an error and never moves to another account', function (): void {
        $own = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
        $this->person->forceFill(['ask_claude_account_id' => $own->id])->save();
        $message = askYak($this->person);

        askClaudeSays(askSessionOf($this->person), ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached', 'result' => 'limit', 'session_id' => 's1']);

        expect($message->refresh())->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::AccountLimit)->retry_at->not->toBeNull()
            ->and($own->refresh()->usage_limit_resets_at)->not->toBeNull();

        askYak($this->person);
        expect(askSessionOf($this->person)->claude_account_id)->toBe($own->id);
    });

    test('the cover of the shared account answers people who picked none, and a picked account stays', function (): void {
        $cover = ClaudeAccount::factory()->system()->create(['name' => 'Cover']);
        $shared = ClaudeAccount::query()->where('name', 'Shared')->sole();
        $shared->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => now()->addHours(3)])->save();
        $picker = User::factory()->create();
        $picker->forceFill(['ask_claude_account_id' => $shared->id])->save();

        askYak($this->person);
        askYak($picker);

        expect(askSessionOf($this->person)->claude_account_id)->toBe($cover->id)->and(askSessionOf($picker)->claude_account_id)->toBe($shared->id);
    });

    test('an expired token gives an error before anything starts', function (): void {
        $own = ClaudeAccount::factory()->expired()->create(['owner_user_id' => $this->person->id]);
        $this->person->forceFill(['ask_claude_account_id' => $own->id])->save();

        expect(askYak($this->person))->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::AccountRefused)
            ->and(AskSession::query()->count())->toBe(0);
    });

    test('a token that Claude refuses marks the account and ends the session', function (): void {
        $message = askYak($this->person);
        $session = askSessionOf($this->person);
        askClaudeSays($session, ['type' => 'result', 'is_error' => true, 'api_error_status' => 401, 'error' => 'authentication_failed', 'result' => '', 'session_id' => 's1']);

        expect($message->refresh()->failure)->toBe(AskFailure::AccountRefused)->and($session->refresh()->ended_at)->not->toBeNull()
            ->and(askYak($this->person)->failure)->toBe(AskFailure::NoAccount);
    });

    test('somebody else\'s account is never used', function (): void {
        $foreign = ClaudeAccount::factory()->create();
        $this->person->forceFill(['ask_claude_account_id' => $foreign->id])->save();
        askYak($this->person);

        expect(askSessionOf($this->person)->claudeAccount->name)->toBe('Shared');
    });
});

describe('when something breaks', function (): void {
    test('a lost session asks the question once more, and then gives up', function (): void {
        $message = askYak($this->person);
        askClaudeSays(askSessionOf($this->person), ['type' => 'broker.no_runner', 'uuid' => 'x']);
        expect($message->refresh()->state)->toBe(AskMessageState::Waiting);

        askNext($this->person);
        expect($message->refresh()->state)->toBe(AskMessageState::Running);
        askClaudeSays(askSessionOf($this->person), ['type' => 'broker.runner_exited', 'exit_code' => 1]);

        expect($message->refresh())->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::Broke)
            ->and(app(BrokerStreams::class)->channels('asks:'))->toBe([]);
    });

    test('a room that cannot start fails the question with a sentence', function (): void {
        askHost(['useradd' => Process::result('', 'no', 1)]);

        expect(askYak($this->person))->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::DidNotStart)
            ->and(askSessionOf($this->person))->toBeNull();
    });

    test('a session that a killed worker left half made is never asked', function (): void {
        $half = AskSession::query()->create(['user_id' => $this->person->id, 'claude_account_id' => ClaudeAccount::query()->sole()->id, 'room' => 'yak-ask-room-1', 'model' => 'claude-sonnet-5-5', 'last_used_at' => now()]);
        config(['yak.ask.model' => 'claude-sonnet-5-5']);
        $message = askYak($this->person);

        expect($message->state)->toBe(AskMessageState::Running)
            ->and($half->refresh()->ended_at)->not->toBeNull()
            ->and(askSessionOf($this->person)->model)->toBe($half->model)
            ->and(askCommandsTo($half, 'turn'))->toBe([])
            ->and(askCommandsTo(askSessionOf($this->person), 'turn'))->toHaveCount(1);
    });

    test('a question that Claude never answers ends after a while', function (): void {
        $message = askYak($this->person);
        $this->travel(15)->minutes();
        app(AskSessions::class)->sweep();

        expect($message->refresh()->failure)->toBe(AskFailure::TookTooLong);
    });

    test('a question whose worker was lost moves on', function (): void {
        app(AskConversation::class)->ask($this->person, 'Lost?');
        Queue::fake();
        $this->travel(2)->minutes();
        app(AskSessions::class)->sweep();

        askNext($this->person);
        expect($this->person->askMessages()->first()->state)->toBe(AskMessageState::Running);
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

        expect($message->refresh()->state)->not->toBe(AskMessageState::Running)
            ->and(app(BrokerStreams::class)->deadLetters($session->channel()))->toBe([]);
    });
});

test('a deleted person leaves no question, and the sweep ends what still runs', function (): void {
    askYak($this->person);
    $session = askSessionOf($this->person);
    $this->person->delete();
    $this->artisan('yak:ask-sweep')->assertSuccessful();

    expect(AskMessage::query()->count())->toBe(0)->and($session->refresh()->ended_at)->not->toBeNull();
    Queue::assertPushed(CloseAskSessionJob::class, fn (CloseAskSessionJob $job): bool => $job->sessionId === $session->id);
});

test('a question that is asked again right after Stop still counts what it used', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    app(AskConversation::class)->stop($message);
    app(AskConversation::class)->ask($this->person, $message->question, insteadOf: $message->id);
    $this->travel(20)->seconds();
    $this->artisan('yak:ask-sweep')->assertSuccessful();

    askClaudeSays($session, askClaudeAnswers('Half', 0.03));
    expect(TaskRun::query()->where('kind', TaskRunKind::Ask)->sole()->recorded_cost_usd)->toEqual(0.03);

    // Without its last line the next question does not wait for longer than a minute.
    askNext($this->person);
    $again = $this->person->askMessages()->sole();
    app(AskConversation::class)->stop($again);
    app(AskConversation::class)->ask($this->person, 'Again?', insteadOf: $again->id);
    $this->travel(61)->seconds();
    $this->artisan('yak:ask-sweep')->assertSuccessful();
    expect($session->refresh()->ended_at)->not->toBeNull();
});

test('an ended session leaves no text in Redis and no process in the room', function (): void {
    askYak($this->person);
    $session = askSessionOf($this->person);
    app(AskSessions::class)->end($session);
    app()->call([new CloseAskSessionJob($session->id), 'handle']);

    expect(askCommandsTo($session))->toBe([]);
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), "pkill -KILL -u {$session->systemUserId()}") && ! str_contains(askCommand($process), 'useradd'));
});

describe('seven days', function (): void {
    test('older questions are gone for the person at once and deleted by the sweep, and the usage stays', function (): void {
        $message = askYak($this->person, 'Old?');
        askClaudeSays(askSessionOf($this->person), askClaudeAnswers('Old answer.'));
        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->actingAs($this->person)->getJson('/ask/messages')->assertOk()->assertJsonPath('messages', []);
        $this->artisan('yak:ask-sweep')->assertSuccessful();

        expect(AskMessage::query()->count())->toBe(0)
            ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->where('driver_user_id', $this->person->id)->count())->toBe(1);

        askYak($this->person, 'New?');
        expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toBe("The person asks:\nNew?");
    });

    test('a pause of half an hour ends the session, and the next one starts with the text', function (): void {
        askYak($this->person, 'Before?');
        $before = askSessionOf($this->person);
        askClaudeSays($before, askClaudeAnswers('Yes.'));
        $placeholder = askCommandsTo($before, 'start_runner')[0]['start']['placeholder'];

        $this->travel(31)->minutes();
        app(AskSessions::class)->sweep();
        expect($before->refresh()->ended_at)->not->toBeNull()
            ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.30.0.9'))->toBeNull();

        $after = askYak($this->person, 'After?');
        expect($after->is_new_session)->toBeTrue()->and(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('Before?');
    });
});
