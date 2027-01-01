<?php

use App\Enums\AskFailure;
use App\Enums\AskMessageState;
use App\Enums\TaskRunKind;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\CloseAskSessionJob;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskSessions;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create();
});

test('a picked account gets a new session with the earlier text, and keeps it at its limit', function (): void {
    askYak($this->person, 'What is a thread?');
    $first = askSessionOf($this->person);
    askClaudeSays($first, askClaudeAnswers('A place where Yak works.'));
    $own = ClaudeAccount::factory()->create(['name' => 'Jane', 'owner_user_id' => $this->person->id, 'validated_at' => now()]);

    $this->actingAs($this->person)->put(route('settings.claude-accounts.conversation.update'), ['account_id' => $own->id])->assertRedirect()->assertSessionHasNoErrors();
    askYak($this->person, 'And a sub-thread?');
    $second = askSessionOf($this->person);

    $start = askCommandsTo($second, 'start_runner')[0]['start'];
    expect($second->claude_account_id)->toBe($own->id)
        ->and(app(AuthProxyPlaceholders::class)->resolve($start['placeholder'], '10.30.0.9')?->name)->toBe('Jane')
        ->and($first->refresh()->ended_at)->not->toBeNull()
        ->and(askCommandsTo($second, 'turn')[0]['text'])->toContain("Person: What is a thread?\nYak: A place where Yak works.")->toEndWith('And a sub-thread?');
    Queue::assertPushed(CloseAskSessionJob::class, fn (CloseAskSessionJob $job): bool => $job->sessionId === $first->id);
    $this->getJson('/ask/messages')->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.answer', 'A place where Yak works.')->assertJsonPath('setup.accountName', 'Jane');

    $this->mock(UsageLimitNotice::class)->shouldReceive('send')->once();
    askClaudeSays($second, ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached', 'result' => 'limit', 'session_id' => 's1']);

    expect($this->person->askMessages()->latest('id')->first())->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::AccountLimit)->retry_at->not->toBeNull()
        ->and($own->refresh()->usage_limit_resets_at)->not->toBeNull()
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->orderBy('id')->pluck('claude_account_id')->all())->toBe([$first->claude_account_id, $own->id]);
    $this->getJson('/ask/messages')->assertJsonPath('messages.1.isAccountProblem', true)->assertJsonPath('messages.1.retryAt', fn (?string $at): bool => $at !== null);
    askYak($this->person);
    expect(askSessionOf($this->person)->claude_account_id)->toBe($own->id);

    $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => null])->assertSessionHasNoErrors();
    $this->getJson('/ask/messages')->assertJsonPath('setup.accountName', 'Shared');
});

test('only a shared account or an own one that works can be picked', function (): void {
    $this->actingAs($this->person);
    $pick = fn (int $id) => $this->put(route('settings.claude-accounts.conversation.update'), ['account_id' => $id]);
    $other = ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id, 'validated_at' => now()]);

    $pick($other->id)->assertSessionHasErrors(['account_id' => 'Pick a shared account or one of your own.']);
    $pick(999)->assertSessionHasErrors('account_id');

    foreach (['invalid', 'expired'] as $state) {
        $own = ClaudeAccount::factory()->{$state}()->create(['name' => 'Jane', 'owner_user_id' => $this->person->id, 'validated_at' => now()]);
        $pick($own->id)->assertSessionHasErrors(['account_id' => 'Jane needs a new secret. Replace the secret, then pick it again.']);
    }

    expect($this->person->refresh()->ask_claude_account_id)->toBeNull();
    $shared = ClaudeAccount::query()->where('name', 'Shared')->sole();
    $shared->forceFill(['validated_at' => now()])->save();
    $pick($shared->id)->assertSessionHasNoErrors();
    expect($this->person->refresh()->ask_claude_account_id)->not->toBeNull();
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

test('the account of somebody else is never used', function (): void {
    $this->person->forceFill(['ask_claude_account_id' => ClaudeAccount::factory()->create()->id])->save();
    askYak($this->person);

    expect(askSessionOf($this->person)->claudeAccount->name)->toBe('Shared');
});

test('an expired token fails the question before anything starts', function (): void {
    $own = ClaudeAccount::factory()->expired()->create(['owner_user_id' => $this->person->id]);
    $this->person->forceFill(['ask_claude_account_id' => $own->id])->save();

    expect(askYak($this->person))->state->toBe(AskMessageState::Failed)->failure->toBe(AskFailure::AccountRefused)
        ->and(AskSession::query()->count())->toBe(0);
});

test('a token that Claude refuses marks the account and ends the session, and then there is no account', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    askClaudeSays($session, ['type' => 'result', 'is_error' => true, 'api_error_status' => 401, 'error' => 'authentication_failed', 'result' => '', 'session_id' => 's1']);

    expect($message->refresh()->failure)->toBe(AskFailure::AccountRefused)->and($session->refresh()->ended_at)->not->toBeNull()
        ->and(askYak($this->person)->failure)->toBe(AskFailure::NoAccount);
    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath('messages.1.failure', AskFailure::NoAccount->sentence())->assertJsonPath('setup.accountName', null);
});

test('a session is used again only for the same model, within three hours, and after a short pause', function (Closure $change, bool $isSame): void {
    askYak($this->person);
    $first = askSessionOf($this->person);
    askClaudeSays($first, askClaudeAnswers('One.'));
    $change($first->refresh(), $this->person);

    askYak($this->person, 'Two?');

    expect(askSessionOf($this->person)->id === $first->id)->toBe($isSame);
})->with([
    'nothing changed' => [fn () => null, true],
    'another model' => [fn (AskSession $session, User $person) => app(AskSessions::class)->useModel($person, 'haiku', 60), false],
    'almost three hours old' => [fn (AskSession $session) => $session->forceFill(['created_at' => now()->subMinutes(179)])->save(), true],
    'three hours old' => [fn (AskSession $session) => $session->forceFill(['created_at' => now()->subMinutes(180)])->save(), false],
    'almost half an hour quiet' => [fn (AskSession $session) => $session->update(['last_used_at' => now()->subMinutes(29)]), true],
    'half an hour quiet' => [fn (AskSession $session) => $session->update(['last_used_at' => now()->subMinutes(30)]), false],
]);

test('a full room gives the place of the quietest conversation, and else the question waits for the next end', function (): void {
    config(['yak.ask.sessions' => 2]);
    askYak($this->person);
    askYak($second = User::factory()->create());
    Event::fake([AskMessageChanged::class]);
    $waiting = askYak($third = User::factory()->create());
    Event::assertDispatched(AskMessageChanged::class, fn (AskMessageChanged $event): bool => $event->broadcastWith()['activity'] === 'Waiting for a free place');

    expect($waiting)->state->toBe(AskMessageState::Waiting)->activity->toBe('Waiting for a free place')
        ->and(AskSession::query()->live()->count())->toBe(2)
        ->and(askSessionOf($this->person)->systemUserId())->not->toBe(askSessionOf($second)->systemUserId());

    // Nobody of those who run waits, so their own job is not asked for.
    $first = askSessionOf($this->person);
    $handOvers = askHandOvers($this->person);
    askClaudeSays($first, askClaudeAnswers('One.'));
    expect(askHandOvers($this->person))->toBe($handOvers);
    $this->travel(1)->seconds();
    askClaudeSays(askSessionOf($second), askClaudeAnswers('Two.'));
    askNext($third);

    expect($waiting->refresh())->state->toBe(AskMessageState::Running)->activity->toBeNull()
        ->and($first->refresh()->ended_at)->not->toBeNull()
        ->and(askSessionOf($second))->not->toBeNull()
        ->and(AskSession::query()->live()->count())->toBe(2);
});

test('a session that a killed worker left half made is never asked', function (): void {
    config(['yak.ask.model' => 'claude-sonnet-5-5']);
    $half = AskSession::query()->create(['user_id' => $this->person->id, 'claude_account_id' => ClaudeAccount::query()->sole()->id, 'room' => 'yak-ask-room-1', 'model' => 'claude-sonnet-5-5', 'last_used_at' => now()]);
    $message = askYak($this->person);

    expect($message->state)->toBe(AskMessageState::Running)
        ->and($half->refresh()->ended_at)->not->toBeNull()
        ->and(askCommandsTo($half, 'turn'))->toBe([])
        ->and(askCommandsTo(askSessionOf($this->person), 'turn'))->toHaveCount(1)
        ->and(askSessionOf($this->person)->model)->toBe($half->model);
});

test('a pause of half an hour ends the session and its placeholder, and the next one starts with the text', function (): void {
    askYak($this->person, 'Before?');
    $before = askSessionOf($this->person);
    askClaudeSays($before, askClaudeAnswers('Yes.'));
    $placeholder = askCommandsTo($before, 'start_runner')[0]['start']['placeholder'];

    $this->travel(29)->minutes();
    app(AskSessions::class)->sweep();
    expect($before->refresh()->ended_at)->toBeNull();
    $this->travel(1)->minutes();
    app(AskSessions::class)->sweep();
    expect($before->refresh()->ended_at)->not->toBeNull()
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.30.0.9'))->toBeNull();

    $after = askYak($this->person, 'After?');
    expect($after->is_new_session)->toBeTrue()->and(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('Before?');
});

test('an ended session leaves no text in Redis and no process in the room', function (): void {
    askYak($this->person);
    $session = askSessionOf($this->person);
    app(AskSessions::class)->end($session);
    app(AskSessions::class)->end($session);
    Queue::assertPushed(CloseAskSessionJob::class, 1);

    app()->call([new CloseAskSessionJob($session->id), 'handle']);

    expect(askCommandsTo($session))->toBe([]);
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), "pkill -KILL -u {$session->systemUserId()}") && ! str_contains(askCommand($process), 'useradd'));
});

test('a room that is gone needs no cleaning', function (): void {
    askYak($this->person);
    $session = askSessionOf($this->person);
    $session->update(['room' => 'yak-ask-room-gone']);

    app()->call([new CloseAskSessionJob($session->id), 'handle']);

    Process::assertDidntRun(fn ($process): bool => str_contains(askCommand($process), 'yak-ask-room-gone'));
});

test('a deleted person leaves no question, and the sweep ends what still runs', function (): void {
    askYak($this->person);
    $session = askSessionOf($this->person);
    $this->person->delete();
    $this->artisan('yak:ask-sweep')->assertSuccessful();

    expect(AskMessage::query()->count())->toBe(0)->and($session->refresh()->ended_at)->not->toBeNull();
    Queue::assertPushed(CloseAskSessionJob::class, fn (CloseAskSessionJob $job): bool => $job->sessionId === $session->id);
});

test('a question that is asked again right after Stop still counts what it used, and waits at most a minute', function (): void {
    $message = askYak($this->person);
    $session = askSessionOf($this->person);
    app(AskConversation::class)->stop($message);
    app(AskConversation::class)->ask($this->person, $message->question, insteadOf: $message->id);
    $this->travel(20)->seconds();
    app(AskSessions::class)->sweep();

    askClaudeSays($session, askClaudeAnswers('Half', 0.03));
    expect(TaskRun::query()->where('kind', TaskRunKind::Ask)->sole()->recorded_cost_usd)->toEqual(0.03);

    askNext($this->person);
    $again = $this->person->askMessages()->sole();
    app(AskConversation::class)->stop($again);
    app(AskConversation::class)->ask($this->person, 'Again?', insteadOf: $again->id);
    $this->travel(61)->seconds();
    app(AskSessions::class)->sweep();

    expect($session->refresh()->ended_at)->not->toBeNull();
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

test('older questions are gone at once and deleted by the sweep, and the usage stays', function (): void {
    config(['yak.ask.keep_days' => 7]);
    askYak($this->person, 'Old?');
    askClaudeSays(askSessionOf($this->person), askClaudeAnswers('Old answer.'));
    $review = AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'review_number' => 3]);
    $ended = AskSession::query()->live()->sole();
    app(AskSessions::class)->end($ended);
    $this->travel(7)->days();
    $this->travel(1)->minutes();

    $this->actingAs($this->person)->getJson('/ask/messages')->assertOk()->assertJsonPath('messages', []);
    $this->artisan('yak:ask-sweep')->assertSuccessful();

    expect(AskMessage::query()->pluck('id')->all())->toBe([$review->id])
        ->and($ended->fresh())->toBeNull()
        ->and(TaskRun::query()->where('kind', TaskRunKind::Ask)->where('driver_user_id', $this->person->id)->count())->toBe(1);

    askYak($this->person, 'New?');
    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toBe("The person asks:\nNew?");
});

test('the measuring command prints the times and none of the text', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'ask');
    file_put_contents($file, "What is a thread?\n\n");
    Sleep::whenFakingSleep(fn () => askClaudeSays(askSessionOf($this->person), askClaudeAnswers('A place where Yak works.')));

    $this->artisan('yak:ask-measure', ['email' => $this->person->email, 'file' => $file, '--model' => 'haiku'])
        ->expectsOutputToContain('Question 1 of 1: answered')
        ->expectsOutputToContain('First word: middle')
        ->doesntExpectOutputToContain('What is a thread?')
        ->assertSuccessful();

    // The model reaches the workers through the cache, and the choice ends with the command.
    expect(askSessionOf($this->person)->model)->toContain('haiku')->and(config('yak.ask.model'))->toBe('sonnet');
    askYak($this->person, 'A question after it');
    expect(askSessionOf($this->person)->model)->toContain('sonnet');

    $this->artisan('yak:ask-measure', ['email' => 'nobody@example.com', 'file' => $file])->expectsOutputToContain('no person')->assertFailed();
    $this->artisan('yak:ask-measure', ['email' => $this->person->email, 'file' => $file, '--review' => 'acme/none#1'])->expectsOutputToContain('owner/repo#number')->assertFailed();
    file_put_contents($file, "\n");
    $this->artisan('yak:ask-measure', ['email' => $this->person->email, 'file' => $file])->expectsOutputToContain('has no question')->assertFailed();
    unlink($file);
});
