<?php

use App\Http\Resources\ThreadComposerData;
use App\Models\PendingSteeringMessage;
use App\Models\ThreadDraft;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => $this->user->id]);
    $this->thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);
    $this->path = "/threads/{$this->thread->public_id}";
});

it('keeps one draft per person, from the web and the phone', function (): void {
    $teammate = User::factory()->create();
    ThreadDraft::factory()->create(['user_id' => $teammate->id, 'thread_id' => $this->thread->id, 'body' => 'Not yours']);

    expect(ThreadComposerData::for($this->thread, $this->user)['draft'])->toBe('')
        ->and(ThreadComposerData::for($this->thread, null)['draft'])->toBe('');

    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => 'Half a thought'])->assertNoContent();
    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => 'Half a thought, finished'])->assertNoContent();

    expect(ThreadComposerData::for($this->thread, $this->user)['draft'])->toBe('Half a thought, finished')
        ->and(ThreadDraft::query()->count())->toBe(2);

    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => str_repeat('a', 20001)])->assertUnprocessable();

    foreach (["  \n", null] as $empty) {
        ThreadDraft::put($this->user, $this->thread, 'again');
        $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => $empty])->assertNoContent();
        expect(ThreadDraft::query()->pluck('user_id')->all())->toBe([$teammate->id]);
    }

    $hidden = privateThreadOf(User::factory()->create());
    $this->actingAs($this->user)->putJson("/threads/{$hidden->public_id}/draft", ['body' => 'x'])->assertNotFound();
    expect(ThreadDraft::query()->where('thread_id', $hidden->id)->exists())->toBeFalse();

    $this->app['auth']->forgetGuards();
    $this->putJson("/api/app/v1/threads/{$this->thread->public_id}/draft", ['body' => 'Typed on the phone'], phoneHeadersFor($this->user))->assertNoContent();

    expect(ThreadComposerData::for($this->thread, $this->user)['draft'])->toBe('Typed on the phone');
});

it('clears the draft when the reply is sent, and leaves the draft of a teammate', function (): void {
    $teammate = User::factory()->create();
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'body' => 'hello']);
    ThreadDraft::factory()->create(['user_id' => $teammate->id, 'thread_id' => $this->thread->id, 'body' => 'hello']);

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello'])->assertOk();

    expect(ThreadDraft::query()->pluck('user_id')->all())->toBe([$teammate->id]);
});

it('keeps the next reply that was typed while the message was on its way', function (): void {
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'body' => 'hello']);
    ThreadTurnMessage::created(fn () => ThreadDraft::put($this->user, $this->thread, 'And one more thing'));
    PendingSteeringMessage::created(fn () => ThreadDraft::put($this->user, $this->thread, 'And one more thing'));

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello'])->assertOk();

    expect(ThreadDraft::bodyFor($this->user, $this->thread))->toBe('And one more thing');
});

it('keeps the draft when a send is repeated or a message of a button is refused', function (): void {
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'body' => 'And one more thing']);

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello', 'intent' => 'fix_preview'])->assertStatus(422);
    expect(ThreadDraft::bodyFor($this->user, $this->thread))->toBe('And one more thing');

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello', 'send_key' => (string) Str::uuid()])->assertOk();
    expect(ThreadDraft::bodyFor($this->user, $this->thread))->toBe('And one more thing');
});
