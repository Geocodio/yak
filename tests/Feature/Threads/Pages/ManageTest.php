<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadSandboxNotDestroyed;
use App\Http\Resources\ThreadActionRunsData;
use App\Jobs\Threads\CloseThreadJob;
use App\Models\ActionRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\ThreadStar;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\StepImages;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

it('queues one close for two clicks and leaves the thread open until the job runs', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('threads.close', $thread))->assertRedirect()
        ->assertSessionHas('startedRunId', ActionRun::query()->where('subject_id', $thread->id)->value('id'));
    $this->actingAs(User::factory()->create())->post(route('threads.close', $thread));

    Queue::assertPushed(CloseThreadJob::class, 1);
    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

it('destroys the sandbox on close and leaves the page only when the closed thread was being read', function () {
    $user = User::factory()->create();
    [$thread, $other] = Thread::factory()->count(2)->create();
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->twice();

    $this->actingAs($user)->from(route('threads.show', $thread))->post(route('threads.close', $thread))->assertRedirect();
    $this->actingAs($user)->from(route('threads.show', $thread))->post(route('threads.close', $other))->assertRedirect();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('manual')
        ->and(ActionRun::query()->where('subject_id', $thread->id)->value('result'))->toBe(['redirectTo' => route('home')])
        ->and(ActionRun::query()->where('subject_id', $other->id)->value('result'))->toBe(['redirectTo' => null]);
});

it('stays open when saving the work fails, without showing the error text', function () {
    $thread = Thread::factory()->create();
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->once()->andThrow(new RuntimeException('git push failed for ghs_secret_token'));

    $this->actingAs(User::factory()->create())->post(route('threads.close', $thread))->assertRedirect();

    $run = ActionRun::query()->where('kind', 'thread.close')->sole();
    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($run->status)->toBe('failed')
        ->and($run->message)->toBe('Yak could not save the work and stop the sandbox. The thread is still open.');
});

it('deletes a thread with its sub-thread and their rows, leaves GitHub alone, and sends an open tab home', function () {
    Http::fake();
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['branch' => 'yak/work', 'event_sequence' => 1]);
    Thread::factory()->child($thread)->create(['branch' => 'yak/work-child']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadStar::factory()->create(['user_id' => $user->id, 'thread_id' => $thread->id]);
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'note', 'payload' => []]);
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->twice()->with(Mockery::any(), false);

    $this->actingAs($user)->from(route('threads.show', $thread))->delete(route('threads.destroy', $thread))->assertRedirect();

    expect(ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->value('result'))->toBe(['redirectTo' => route('home')])
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(YakTask::query()->count())->toBe(0)
        ->and(TaskRun::query()->count())->toBe(0)
        ->and(ThreadStar::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->count())->toBe(0);
    Http::assertNothingSent();

    $this->get(route('threads.show', ['thread' => $thread->public_id]))->assertRedirect(route('home'))->assertSessionHas('success', 'The thread was deleted.');
    $this->get('/threads/nope0000')->assertNotFound();
    $this->actingAs(User::factory()->create())->get(route('threads.show', ['thread' => $thread->public_id]))->assertNotFound();
});

it('leaves the person where they are when they delete from the list', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->closed()->create();
    $other = Thread::factory()->create();
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->once();

    $this->actingAs($user)->from(route('threads.show', $other))->delete(route('threads.destroy', $thread))->assertRedirect();

    expect(Thread::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$other->id])
        ->and(ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->value('result'))->toBe(['redirectTo' => null]);
});

it('removes the session files and step images of the deleted thread only', function () {
    Storage::fake('artifacts');
    $storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', $storePath);
    [$thread, $other] = Thread::factory()->count(2)->create();

    foreach ([$thread, $other] as $each) {
        File::ensureDirectoryExists("{$storePath}/{$each->id}");
        Storage::disk('artifacts')->put(StepImages::path($each, 'a.png'), 'x');
    }

    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');

    app(ThreadDeleter::class)->delete($thread);

    expect(File::isDirectory("{$storePath}/{$thread->id}"))->toBeFalse()
        ->and(File::isDirectory("{$storePath}/{$other->id}"))->toBeTrue();
    Storage::disk('artifacts')->assertMissing(StepImages::path($thread, 'a.png'));
    Storage::disk('artifacts')->assertExists(StepImages::path($other, 'a.png'));
    File::deleteDirectory($storePath);
});

it('keeps a thread whose sandbox cannot be destroyed, with its sub-thread still waiting for a place', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($thread)->create(['queued_for_slot_at' => now()->subMinute(), 'sandbox_state' => ThreadSandboxState::Running]);
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->once();

    $this->actingAs(User::factory()->create())->delete(route('threads.destroy', $thread))->assertRedirect();

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(2)
        ->and($child->fresh()->queued_for_slot_at?->toIso8601String())->toBe(now()->subMinute()->toIso8601String())
        ->and(ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->sole())
        ->status->toBe('failed')
        ->message->toBe(ThreadSandboxNotDestroyed::SENTENCE);
});

it('trims a new title and rejects a blank or overlong one', function () {
    $thread = Thread::factory()->create(['title' => 'Old title']);
    $this->actingAs(User::factory()->create());

    foreach (['', '   ', str_repeat('a', 121)] as $title) {
        $this->patch(route('threads.title.update', $thread), ['title' => $title])->assertSessionHasErrors('title');
    }

    expect($thread->refresh()->title)->toBe('Old title');

    $this->patch(route('threads.title.update', $thread), ['title' => '  Fresh title  '])->assertRedirect();

    expect($thread->refresh()->title)->toBe('Fresh title');
});

it('hides a private thread from a person it is not shared with and lets a shared person rename it', function () {
    Queue::fake();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private()->create(['title' => 'Old title']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    $this->actingAs(User::factory()->create());
    $this->get(route('threads.show', $thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Threads/Unavailable')->missing('thread'));
    $this->patch(route('threads.title.update', $thread), ['title' => 'Hijacked'])->assertNotFound();
    $this->post(route('threads.close', $thread))->assertNotFound();
    $this->delete(route('threads.destroy', $thread))->assertNotFound();

    Queue::assertNothingPushed();
    expect($thread->refresh()->title)->toBe('Old title');

    $this->actingAs($guest)->patch(route('threads.title.update', $thread), ['title' => 'New'])->assertRedirect();

    expect($thread->refresh()->title)->toBe('New');
});
