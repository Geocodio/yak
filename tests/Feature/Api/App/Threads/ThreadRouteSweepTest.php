<?php

use App\Enums\ThreadShareMode;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\VisibilityRoutes;

/** The routes about who can read a private thread or its files: its owner's alone, also for a share recipient. */
const APP_OWNER_ONLY_ROUTES = ['app.threads.share.show', 'app.threads.share.update', 'app.threads.shared-files.team-share'];

it('probes every app thread route', function () {
    $routes = VisibilityRoutes::applicationRoutes();
    $threadRoutes = collect(array_keys($routes))
        ->filter(fn (string $name): bool => str_starts_with($name, 'app.threads.') || $name === 'app.broadcasting.auth')
        ->values()->all();
    $probed = array_keys(VisibilityRoutes::appThreadProbes());
    $needsThread = collect($threadRoutes)->filter(fn (string $name): bool => str_contains($routes[$name]->uri(), '{thread}'))->values()->all();
    $overview = array_keys(VisibilityRoutes::groupsIn()['overview']['appThreadProbes']);

    expect(array_values(array_diff($threadRoutes, VisibilityRoutes::appThreads())))->toBe([])
        ->and(array_values(array_diff($probed, VisibilityRoutes::appThreads())))->toBe([])
        ->and(array_values(array_diff($needsThread, $probed)))->toBe([])
        ->and($overview)->toHaveCount(9)
        ->and(fn () => mergeSweepPlaceholders(['{thread}' => 'a'], ['{thread}' => 'b']))->toThrow(InvalidArgumentException::class);
});

it('answers a stranger like a missing thread and gives a share recipient the rights of a teammate', function (string $name) {
    ['thread' => $thread, 'owner' => $owner, 'repository' => $repository, 'placeholders' => $placeholders] = sweepThread();
    $probe = VisibilityRoutes::appThreadProbes()[$name];
    $child = Thread::query()->where('parent_thread_id', $thread->id)->sole();
    // Some overview routes name the sub-thread, so the key that must stay hidden is the sub-thread's.
    $isChildRoute = str_contains($probe['path'], '{child}');
    $target = $isChildRoute ? $child : $thread;
    unset($placeholders['{child}']);
    $request = fn (string $key, array $headers) => appRouteSweepRequest($this, $probe, $isChildRoute ? $thread->public_id : $key, $headers, $isChildRoute ? [...$placeholders, '{child}' => $key] : $placeholders);
    $stranger = phoneHeadersFor(User::factory()->create());

    $missing = $request('zzzzzzzz', $stranger)->assertNotFound()->json();
    $request($target->public_id, $stranger)->assertNotFound()->assertExactJson($missing);
    $request((string) $target->id, $stranger)->assertNotFound()->assertExactJson($missing);

    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);
    Queue::fake();
    $counts = sweepRowCounts();
    $columns = fn (): array => [
        $thread->fresh()->only(['stack_stopped_at', 'child_awake_limit']),
        $child->fresh()->only(['taken_over_at', 'split_requested_at', 'status']),
        $repository->fresh()->setup_status,
    ];
    $stored = $columns();

    $response = $request($target->public_id, phoneHeadersFor($recipient));

    if (in_array($name, APP_OWNER_ONLY_ROUTES, true)) {
        $response->assertForbidden()->assertJsonPath('error', 'forbidden');
        expect(sweepRowCounts())->toBe($counts);
    } elseif ($probe['isDrive']) {
        // Tagging and declining belong to the person who asked for the change: the drive check passes and the requester check answers.
        assertReachesTheAction($response, in_array($name, ['app.threads.co-owner.tag', 'app.threads.co-owner.decline'], true) ? 'not_requester' : null);
    } else {
        $response->assertSuccessful();

        if (str_contains($name, '.stack.') || str_contains($name, '.environment.')) {
            expect(sweepRowCounts())->toBe($counts)->and($columns())->toEqual($stored);
            Queue::assertNothingPushed();
        }
    }

    // The file routes leave the check to the route binding.
    if (in_array($name, ['app.threads.files.tree', 'app.threads.files.show', 'app.threads.files.search'], true)) {
        return;
    }

    // The route binding already hides a private thread. Without it, the check of the route itself has to answer.
    Route::bind('thread', fn (string $value): Thread => Thread::withoutGlobalScopes()->where('public_id', $value)->firstOrFail());
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    $request($target->public_id, $stranger)->assertNotFound();
})->with(array_keys(VisibilityRoutes::appThreadProbes()));
