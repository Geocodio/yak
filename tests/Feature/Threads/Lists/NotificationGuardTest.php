<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadNotificationGuard;

it('keeps title and body of a private and of a team thread', function (string $visibility) {
    $thread = Thread::factory()->create(['title' => 'Fix the batch geocoder', 'visibility' => $visibility]);

    expect(app(ThreadNotificationGuard::class)->pushPayload($thread, 'PR ready'))->toBe(['title' => 'Fix the batch geocoder', 'body' => 'PR ready']);
})->with(['private', 'team']);

it('leaves out title and body of a private family that read a sensitive connection', function () {
    $root = readsSensitiveConnection(Thread::factory()->private()->create(['title' => 'Rotate the Stripe key']));
    $child = Thread::factory()->child($root)->create(['title' => 'Secret child work']);

    foreach ([$root, $child] as $thread) {
        expect(app(ThreadNotificationGuard::class)->pushPayload($thread, 'Done: key rotated'))->toBe(['title' => 'Private thread', 'body' => 'Open Yak to read it.']);
    }
});

it('notifies only the owner of a private thread, not even an admin, and everyone for a team thread', function () {
    $owner = User::factory()->create();
    $others = [User::factory()->create(), User::factory()->admin()->create()];
    $guard = app(ThreadNotificationGuard::class);

    $recipients = $guard->recipientsFor(Thread::factory()->private($owner)->create(), [$others[0], $owner, $others[1]]);

    expect($recipients)->toHaveCount(1)
        ->and($recipients[0]->is($owner))->toBeTrue()
        ->and($guard->recipientsFor(Thread::factory()->create(), [$owner, ...$others]))->toHaveCount(3);
});

it('notifies nobody who cannot open the repository of the thread', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/secret']);
    askGitHubWhoOpensRepositories();
    $insider = User::factory()->create();
    letOpen($repository, RepositoryPermission::Read, $insider);
    $thread = Thread::factory()->create(['repo' => 'acme/secret']);

    $recipients = app(ThreadNotificationGuard::class)->recipientsFor($thread, [User::factory()->create(), $insider->refresh()]);

    expect($recipients)->toBe([$insider]);
});
