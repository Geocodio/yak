<?php

use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\AssignThreadOwner;
use App\Mcp\Tools\FindThreads;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

beforeEach(function (): void {
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    [$this->caller, $run] = runningTurnFor();
    $this->message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Give these to Priya', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
    $this->mine = fn (array $attributes = []): Thread => Thread::factory()->create(['owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, ...$attributes]);
    $this->call = function (string $tool, array $arguments, ?User $person): array {
        $response = app($tool)->handle(new Request($arguments), new ToolCaller($person, $this->caller, ToolSource::Thread));

        return [$response->isError(), (string) $response->content()];
    };
});

it('hands over a batch, and one that fails does not stop the others', function (string $name) {
    [$first, $second] = [($this->mine)(), ($this->mine)()];
    $foreign = Thread::factory()->create(['owner_user_id' => $this->priya->id, 'title' => 'Theirs']);
    $notMine = Thread::factory()->create(['owner_user_id' => User::factory()->create()->id]);
    $hidden = Thread::factory()->private($this->priya)->create();

    [$isError, $text] = ($this->call)(AssignThreadOwner::class, ['threads' => [$first->public_id, $hidden->public_id, $notMine->public_id, $second->public_id], 'owner' => $name], $this->jane);

    expect($isError)->toBeFalse()
        ->and(explode("\n", $text))->toBe([
            "{$first->public_id}: Priya Shah is the owner now.",
            "{$hidden->public_id}: not changed. There is no thread with that id that you may read.",
            "{$notMine->public_id}: not changed. Only the owner can hand over a thread.",
            "{$second->public_id}: Priya Shah is the owner now.",
        ])
        ->and([$first->refresh()->owner_user_id, $second->refresh()->owner_user_id, $foreign->refresh()->owner_user_id])->toBe([$this->priya->id, $this->priya->id, $this->priya->id])
        ->and(ThreadEvent::query()->where('thread_id', $first->id)->where('type', 'action')->sole()->payload['via'])->toMatchArray(['source' => 'thread', 'threadId' => $this->caller->id]);
})->with(['Priya Shah', 'priya', 'PRIYA@example.com']);

it('changes nothing without a person, for an unknown name, or for a name that two people have', function () {
    User::factory()->create(['name' => 'Priya Nair']);
    $thread = ($this->mine)();
    $assign = fn (string $owner, ?User $person): array => ($this->call)(AssignThreadOwner::class, ['threads' => [$thread->public_id], 'owner' => $owner], $person);

    expect($assign('Priya Shah', null)[0])->toBeTrue()
        ->and($assign('', $this->jane))->toBe([true, 'Nobody in Yak has that name or email address.'])
        ->and($assign('Priya', $this->jane))->toBe([true, 'More than one person has that name: Priya Nair, Priya Shah. Pass their email address.'])
        ->and($thread->refresh()->owner_user_id)->toBe($this->jane->id);
});

it('hands nothing over in a turn that the person did not write, but does from their own computer', function () {
    $thread = ($this->mine)();
    $arguments = ['threads' => [$thread->public_id], 'owner' => 'Priya Shah'];
    $this->message->update(['source' => PendingSteeringMessage::STACK_SOURCE]);

    expect(($this->call)(AssignThreadOwner::class, $arguments, $this->jane)[1])->toStartWith('Only a person can give a thread to somebody else')
        ->and($thread->refresh()->owner_user_id)->toBe($this->jane->id);

    // The first turn of a sub-thread carries the person, but Yak wrote its brief.
    $this->message->update(['source' => 'thread', 'text' => '']);
    $main = Thread::factory()->create();
    $this->caller->forceFill(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id])->save();

    expect(($this->call)(AssignThreadOwner::class, $arguments, $this->jane)[1])->toStartWith('A sub-thread cannot give a thread')
        ->and($thread->refresh()->owner_user_id)->toBe($this->jane->id);

    $response = app(AssignThreadOwner::class)->handle(new Request($arguments), new ToolCaller($this->jane, null, ToolSource::Device));

    expect($response->isError())->toBeFalse()->and($thread->refresh()->owner_user_id)->toBe($this->priya->id);
});

it('finds the threads that the person started since a time', function () {
    $new = ($this->mine)(['created_at' => now()->subMinutes(110)]);
    $old = ($this->mine)(['created_at' => now()->subMinutes(130)]);
    $theirs = Thread::factory()->create(['created_by_user_id' => $this->priya->id, 'created_at' => now()]);
    // The same moment in another timezone.
    $since = now()->subHours(2)->setTimezone('America/New_York')->toIso8601String();

    [$isError, $text] = ($this->call)(FindThreads::class, ['started_by_me_since' => $since], $this->jane);

    expect($isError)->toBeFalse()->and($text)->toContain($new->public_id)->not->toContain($old->public_id)->not->toContain($theirs->public_id)
        ->and(($this->call)(FindThreads::class, ['started_by_me_since' => 'not a time'], $this->jane)[0])->toBeTrue()
        ->and(($this->call)(FindThreads::class, ['started_by_me_since' => $since], null)[0])->toBeTrue();
});

it('finds the whole batch, leaves out what was handed over, and says when there is more', function () {
    $threads = collect(range(1, 12))->map(fn (): Thread => ($this->mine)());
    $find = fn (array $arguments): string => ($this->call)(FindThreads::class, ['started_by_me_since' => now()->subHour()->toIso8601String(), ...$arguments], $this->jane)[1];

    expect($threads->every(fn (Thread $thread): bool => str_contains($find([]), $thread->public_id)))->toBeTrue()
        ->and($find([]))->not->toContain('There can be more')
        ->and($find(['limit' => 12]))->not->toContain('There can be more')
        ->and($find(['limit' => 11]))->toContain('There can be more threads than these 11.');

    $first = $threads->firstOrFail();
    ($this->call)(AssignThreadOwner::class, ['threads' => [$first->public_id], 'owner' => 'Priya Shah'], $this->jane);

    expect($find([]))->not->toContain($first->public_id);
});
