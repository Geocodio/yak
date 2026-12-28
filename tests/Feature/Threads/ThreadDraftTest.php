<?php

use App\Http\Resources\ThreadComposerData;
use App\Models\PendingSteeringMessage;
use App\Models\ThreadDraft;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/AppApiHelpers.php';

beforeEach(function () {
    $this->user = User::factory()->create();
    $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => $this->user->id]);
    $this->thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);
    $this->path = "/threads/{$this->thread->public_id}";
});

it('saves the reply from the web and hands it back with the composer', function () {
    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => 'Half a thought'])->assertNoContent();
    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => 'Half a thought, finished'])->assertNoContent();

    expect(ThreadComposerData::for($this->thread, $this->user)['draft'])->toBe('Half a thought, finished')
        ->and(ThreadDraft::query()->count())->toBe(1);
});

it('saves the reply from the phone, so the web picks it up', function () {
    $this->putJson("/api/app/v1/threads/{$this->thread->public_id}/draft", ['body' => 'Typed on the phone'], phoneHeadersFor($this->user))->assertNoContent();

    expect(ThreadComposerData::for($this->thread, $this->user)['draft'])->toBe('Typed on the phone');
});

it('removes the draft when the body is empty', function () {
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => "  \n"])->assertNoContent();
    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => null])->assertNoContent();

    expect(ThreadDraft::query()->exists())->toBeFalse();
});

it('keeps each person\'s draft private', function () {
    $teammate = User::factory()->create();
    ThreadDraft::factory()->create(['user_id' => $teammate->id, 'thread_id' => $this->thread->id, 'body' => 'Not yours']);

    expect(ThreadComposerData::for($this->thread, $this->user)['draft'])->toBe('')
        ->and(ThreadComposerData::for($this->thread, null)['draft'])->toBe('');
});

it('answers 404 for a thread the person cannot see', function () {
    $hidden = privateThreadOf(User::factory()->create());

    $this->actingAs($this->user)->putJson("/threads/{$hidden->public_id}/draft", ['body' => 'x'])->assertNotFound();

    expect(ThreadDraft::query()->exists())->toBeFalse();
});

it('refuses a draft longer than a message may be', function () {
    $this->actingAs($this->user)->putJson("{$this->path}/draft", ['body' => str_repeat('a', 20001)])->assertUnprocessable();
});

it('clears the draft when the reply is sent, and leaves a teammate\'s draft alone', function () {
    $teammate = User::factory()->create();
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'body' => 'hello']);
    ThreadDraft::factory()->create(['user_id' => $teammate->id, 'thread_id' => $this->thread->id, 'body' => 'hello']);

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello'])->assertOk();

    expect(ThreadDraft::query()->pluck('user_id')->all())->toBe([$teammate->id]);
});

it('keeps the next reply when it was typed while the message was still on its way', function () {
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'body' => 'hello']);
    ThreadTurnMessage::created(fn () => ThreadDraft::put($this->user, $this->thread, 'And one more thing'));
    PendingSteeringMessage::created(fn () => ThreadDraft::put($this->user, $this->thread, 'And one more thing'));

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello'])->assertOk();

    expect(ThreadDraft::bodyFor($this->user, $this->thread))->toBe('And one more thing');
});

it('keeps the next reply when it was saved before a repeated send arrived', function () {
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'body' => 'And one more thing']);

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello', 'send_key' => (string) Str::uuid()])->assertOk();

    expect(ThreadDraft::bodyFor($this->user, $this->thread))->toBe('And one more thing');
});

it('keeps the draft when a button\'s message is refused', function () {
    ThreadDraft::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    $this->actingAs($this->user)->postJson("{$this->path}/messages", ['message' => 'hello', 'intent' => 'fix_preview'])->assertStatus(422);

    expect(ThreadDraft::query()->exists())->toBeTrue();
});
