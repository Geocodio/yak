<?php

use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadSecretFiles;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Aaron Owner']);
    $this->guest = User::factory()->create(['name' => 'Zed Guest']);
    $this->thread = Thread::factory()->private($this->owner)->create();
});

it('moves a thread between only me, chosen people and everyone', function () {
    $second = User::factory()->create();
    $third = User::factory()->create();
    $sharing = app(ThreadSharing::class);
    $apply = fn (ThreadShareMode $mode, array $ids = []) => $sharing->apply($this->thread, $this->owner, $mode, $ids);
    $state = fn () => [$this->thread->fresh()->visibility, $sharing->current($this->thread), ThreadShare::count()];

    $apply(ThreadShareMode::People, [$this->guest->id, $second->id]);
    $apply(ThreadShareMode::People, [$second->id, $third->id]);
    $apply(ThreadShareMode::People, [$second->id, $third->id]);
    expect($state())->toBe([ThreadVisibility::Private, ['mode' => ThreadShareMode::People, 'userIds' => [$second->id, $third->id]], 2]);

    $apply(ThreadShareMode::Everyone);
    expect($state())->toBe([ThreadVisibility::Team, ['mode' => ThreadShareMode::Everyone, 'userIds' => []], 0]);

    ThreadShare::factory()->create(['thread_id' => $this->thread->id]);
    $apply(ThreadShareMode::OnlyMe);
    expect($state())->toBe([ThreadVisibility::Private, ['mode' => ThreadShareMode::OnlyMe, 'userIds' => []], 0]);

    // The owner and ids of nobody are dropped.
    $apply(ThreadShareMode::People, [$this->owner->id, $this->guest->id, 999999]);
    expect($sharing->current($this->thread)['userIds'])->toBe([$this->guest->id]);
});

it('tells the open pages of the thread and its sub-threads when somebody loses access', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->guest->id]);
    $keys = fn (): array => [ThreadShowChanged::key($this->thread->id), ThreadShowChanged::key($child->id)];
    $before = $keys();
    Event::fake([ThreadEventBroadcast::class]);

    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::OnlyMe);

    $after = $keys();
    expect($after[0])->not->toBe($before[0])->and($after[1])->not->toBe($before[1]);

    foreach ([$this->thread->id, $child->id] as $index => $threadId) {
        Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->threadId === $threadId && ($event->data['showKey'] ?? null) === $after[$index]);
    }
});

it('lets nobody but the owner share, admins and guests included', function () {
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->guest->id]);

    foreach ([User::factory()->create(), User::factory()->create(['email' => 'admin@example.com']), $this->guest] as $person) {
        expect(fn () => app(ThreadSharing::class)->apply($this->thread, $person, ThreadShareMode::Everyone))->toThrow(AuthorizationException::class);
    }

    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('leaves visibility and shares as they were when the change fails midway', function () {
    $share = ThreadShare::factory()->create(['thread_id' => $this->thread->id]);
    Event::listen('eloquent.deleting: ' . ThreadShare::class, fn () => throw new RuntimeException('boom'));

    expect(fn () => app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::Everyone))->toThrow(RuntimeException::class);

    Event::forget('eloquent.deleting: ' . ThreadShare::class);
    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadShare::pluck('id')->all())->toBe([$share->id]);
});

it('gives the owner the share state with the secret file names and whether kept API responses exist', function () {
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->guest->id]);
    $this->mock(ThreadSecretFiles::class)->shouldReceive('for')->andReturn(['files' => ['.env'], 'memoryFolder' => 'memory/', 'memoryFiles' => ['notes.md']]);
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    $respond = fn (Thread $on, bool $isKept) => ThreadApiResponse::factory()->create(['thread_api_request_id' => ThreadApiRequest::factory()->create(['thread_id' => $on->id, 'is_kept' => $isKept])->id]);
    $show = fn () => $this->actingAs($this->owner)->getJson("/threads/{$this->thread->public_id}/share")->assertOk();

    $respond($this->thread, false);
    $show()->assertJson([
        'mode' => 'people',
        'userIds' => [$this->guest->id],
        'people' => [['id' => $this->owner->id, 'name' => 'Aaron Owner', 'role' => 'Owner'], ['id' => $this->guest->id, 'name' => 'Zed Guest', 'role' => null]],
        'secretFiles' => ['.env'],
        'memoryFolder' => 'memory/',
        'memoryFiles' => ['notes.md'],
        'hasApiResponses' => false,
    ]);

    $respond($child, true);
    $show()->assertJson(['hasApiResponses' => true]);
});

it('saves the choice of the owner and refuses a choice that makes no sense', function () {
    $url = "/threads/{$this->thread->public_id}/share";
    $this->actingAs($this->owner);

    $this->putJson($url, ['mode' => 'people', 'user_ids' => [$this->guest->id]])->assertOk()->assertExactJson(['mode' => 'people', 'userIds' => [$this->guest->id]]);
    $this->putJson($url, ['mode' => 'everyone'])->assertOk()->assertExactJson(['mode' => 'everyone', 'userIds' => []]);
    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team);
    $this->putJson($url, ['mode' => 'only_me'])->assertOk()->assertExactJson(['mode' => 'only_me', 'userIds' => []]);
    $this->putJson($url, ['mode' => 'people', 'user_ids' => [$this->owner->id, 999999]])->assertOk()->assertExactJson(['mode' => 'only_me', 'userIds' => []]);
    $this->putJson($url, ['mode' => 'people'])->assertUnprocessable();
    $this->putJson($url, ['mode' => 'nope'])->assertUnprocessable();
    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('shares the main thread when a sub-thread is shared', function () {
    $root = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);

    $this->actingAs($this->owner)->putJson("/threads/{$child->public_id}/share", ['mode' => 'people', 'user_ids' => [$this->guest->id]])->assertOk();

    expect($root->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadShare::pluck('thread_id')->all())->toBe([$root->id])
        ->and(app(ThreadSharing::class)->current($child)['userIds'])->toBe([$this->guest->id]);
});

it('answers who cannot see a thread like a missing one, and who sees it but may not share it with 403', function () {
    $url = "/threads/{$this->thread->public_id}/share";
    $missing = $this->actingAs(User::factory()->create())->putJson('/threads/999999/share', ['mode' => 'everyone'])->assertNotFound();

    foreach (['person@example.com', 'admin@example.com'] as $email) {
        $this->actingAs(User::factory()->create(['email' => $email]));
        $this->getJson($url)->assertNotFound();
        $hidden = $this->putJson($url, ['mode' => 'everyone'])->assertNotFound();
        expect(array_keys($hidden->json()))->toBe(array_keys($missing->json()));
    }

    $team = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    $this->putJson("/threads/{$team->public_id}/share", ['mode' => 'only_me'])->assertForbidden();

    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->guest->id]);
    $this->actingAs($this->guest);
    $this->getJson($url)->assertForbidden();
    $this->putJson($url, ['mode' => 'everyone'])->assertForbidden();

    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($team->fresh()->visibility)->toBe(ThreadVisibility::Team);
});

it('lets a person a private thread is shared with write, close and delete it, and a stranger none of that', function () {
    $other = Thread::factory()->private($this->owner)->create();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->guest->id]);
    ThreadShare::factory()->create(['thread_id' => $other->id, 'user_id' => $this->guest->id]);
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');

    $this->actingAs(User::factory()->create());
    $this->post(route('threads.messages.store', $this->thread), ['message' => 'Please continue'])->assertNotFound();
    $this->post(route('threads.close', $this->thread))->assertNotFound();
    $this->delete(route('threads.destroy', $other))->assertNotFound();

    $this->actingAs($this->guest);
    $this->post(route('threads.messages.store', $this->thread), ['message' => 'Please continue'])->assertRedirect();
    $this->post(route('threads.close', $this->thread))->assertRedirect();
    $this->delete(route('threads.destroy', $other))->assertRedirect();
    $this->put(route('threads.share.update', $this->thread), ['mode' => 'everyone'])->assertForbidden();

    expect($this->thread->refresh())->status->toBe(ThreadStatus::Closed)->visibility->toBe(ThreadVisibility::Private)
        ->and(Thread::withoutGlobalScopes()->whereKey($other->id)->exists())->toBeFalse();
});
