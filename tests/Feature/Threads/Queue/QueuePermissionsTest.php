<?php

use App\Enums\RepositoryPermission;
use App\Enums\SteeringMode;
use App\Http\Middleware\EnsureThreadDriveRights;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/QueueRewriteHelpers.php';
require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

/**
 * A paused queue of two waiting requests on a thread that works in a repository, so that each queue route has
 * something to change.
 *
 * @return array{0: Thread, 1: User, 2: PendingSteeringMessage, 3: PendingSteeringMessage}
 */
function queueRewriteGuarded(): array
{
    queueRewriteFakes();
    [$thread, , $task] = queueRewriteThread(['repo' => Repository::factory()->create(['slug' => 'acme/widgets'])->slug]);
    $author = queueRewritePerson('Jonas Lund');
    $first = queueRewriteMessage($task, 'Rename the helper', $author);
    $second = queueRewriteMessage($task, 'Update the readme', $author);
    $first->forceFill(['uuid' => (string) Str::uuid()])->save();
    $thread->forceFill(['queue_paused_reason' => 'stopped', 'queue_paused_at' => now()])->save();

    return [$thread, $author, $first, $second];
}

function queueRewriteCall(string $action, Thread $thread, User $by, PendingSteeringMessage $first, PendingSteeringMessage $second): TestResponse
{
    $test = test();
    $appPath = appThreadPath($thread, "/queued-messages/{$first->uuid}");

    return match ($action) {
        'resume' => $test->actingAs($by)->post(route('threads.queue.resume', $thread)),
        'order' => $test->actingAs($by)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]]),
        'edit' => $test->actingAs($by)->patch(route('threads.queued-messages.update', [$thread, $first->id]), ['mode' => 'steer']),
        'remove' => $test->actingAs($by)->delete(route('threads.queued-messages.destroy', [$thread, $first->id])),
        'app edit' => $test->patchJson($appPath, ['mode' => 'steer'], phoneHeadersFor($by)),
        'app remove' => $test->deleteJson($appPath, [], phoneHeadersFor($by)),
    };
}

function queueRewriteUntouched(Thread $thread, PendingSteeringMessage $first, PendingSteeringMessage $second): void
{
    // The person who was refused is still signed in, and the visibility scope would hide the rows from the check.
    auth()->forgetGuards();

    expect(queueRewriteWaiting($thread))->toBe([$first->id, $second->id])
        ->and($first->fresh()->mode)->toBe(SteeringMode::Queue)
        ->and($thread->fresh()->queue_paused_reason?->value)->toBe('stopped');
}

const QUEUE_REWRITE_ROUTES = ['resume', 'order', 'edit', 'remove', 'app edit', 'app remove'];

it('hides the queue of a thread from a person who cannot open its repository on GitHub', function () {
    askGitHubWhoOpensRepositories();
    [$thread, $author, $first, $second] = queueRewriteGuarded();
    letOpen(Repository::query()->where('slug', 'acme/widgets')->sole(), RepositoryPermission::Write, $author);
    $stranger = User::factory()->create();

    foreach (QUEUE_REWRITE_ROUTES as $action) {
        queueRewriteCall($action, $thread, $stranger, $first, $second)->assertNotFound();
        queueRewriteUntouched($thread, $first, $second);
    }
});

it('lets a person who can open the repository change the queue', function () {
    askGitHubWhoOpensRepositories();
    [$thread, $author, $first, $second] = queueRewriteGuarded();
    letOpen(Repository::query()->where('slug', 'acme/widgets')->sole(), RepositoryPermission::Write, $author);

    queueRewriteCall('order', $thread, $author, $first, $second)->assertRedirect(route('threads.show', $thread));

    expect(queueRewriteWaiting($thread))->toBe([$second->id, $first->id]);
});

it('answers a stranger to a private thread like a missing thread, on the web and in the app', function () {
    [$thread, , $first, $second] = queueRewriteGuarded();
    $thread->forceFill(['visibility' => 'private'])->save();
    $stranger = User::factory()->create();

    foreach (['resume', 'app edit'] as $action) {
        queueRewriteCall($action, $thread, $stranger, $first, $second)->assertNotFound();
        queueRewriteUntouched($thread, $first, $second);
    }
});

it('lets a person the private thread is shared with reorder and remove', function () {
    [$thread, , $first, $second] = queueRewriteGuarded();
    $thread->forceFill(['visibility' => 'private'])->save();
    $guest = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    queueRewriteCall('order', $thread, $guest, $first, $second)->assertRedirect(route('threads.show', $thread));
    queueRewriteCall('remove', $thread, $guest, $first, $second)->assertRedirect(route('threads.show', $thread));

    expect(queueRewriteWaiting($thread))->toBe([$second->id]);
});

it('refuses every queue route to a person the policy lets see the thread but not drive it', function () {
    [$thread, , $first, $second] = queueRewriteGuarded();
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'drive' ? false : null);
    $viewer = User::factory()->create();

    foreach (QUEUE_REWRITE_ROUTES as $action) {
        queueRewriteCall($action, $thread, $viewer, $first, $second)->assertForbidden();
        queueRewriteUntouched($thread, $first, $second);
    }
});

it('checks who may reorder in the request itself, before the input, also without the route middleware', function (bool $isPrivate, int $status) {
    [$thread] = queueRewriteGuarded();
    $this->withoutMiddleware(EnsureThreadDriveRights::class);

    if ($isPrivate) {
        $thread->forceFill(['visibility' => 'private'])->save();
    } else {
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'drive' ? false : null);
    }

    $this->actingAs(User::factory()->create())->put(route('threads.queue.order', $thread), ['ids' => 'nonsense'])->assertStatus($status);
})->with(['a hidden thread' => [true, 404], 'no right to drive' => [false, 403]]);
