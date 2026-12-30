<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryThreadEventWindow;

beforeEach(fn () => app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow));

function threadWithOneEvent(Thread $thread, string $text = 'kept'): Thread
{
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'note', 'payload' => ['text' => $text], 'created_at' => now()]);

    return $thread;
}

/** Reads the events of a thread as this person, in the browser or with their phone. */
function readThreadEvents(string $client, User $user, string $publicId, string $suffix = ''): TestResponse
{
    return $client === 'web'
        ? test()->actingAs($user)->getJson("/threads/{$publicId}/events{$suffix}")
        : test()->getJson("/api/app/v1/threads/{$publicId}/events{$suffix}", phoneHeadersFor($user));
}

dataset('clients', ['web', 'app']);

it('answers a stranger on a private thread like a missing thread and lets a share recipient read', function (string $client) {
    [$owner, $recipient, $stranger] = User::factory()->count(3)->create();
    $thread = threadWithOneEvent(Thread::factory()->private($owner)->create(), 'secret plan');
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $recipient->id]);
    config(['claude-accounts.admin_user_ids' => [$stranger->id]]);

    foreach (['', '/1'] as $suffix) {
        $hidden = readThreadEvents($client, $stranger, $thread->public_id, $suffix)->assertNotFound();
        $missing = readThreadEvents($client, $stranger, 'zzzzzzzz', $suffix)->assertNotFound();

        expect(str_replace($thread->public_id, 'zzzzzzzz', (string) $hidden->json('message')))->toBe($missing->json('message'))
            ->and($hidden->json('error'))->toBe($missing->json('error'))
            ->and($hidden->getContent())->not->toContain('secret plan');
        readThreadEvents($client, $recipient, $thread->public_id, $suffix)->assertOk()->assertSee('secret plan');
    }
})->with('clients');

it('hides the events of a team thread from a teammate who cannot open its repository', function (string $client) {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/app']);
    [$reader, $outsider] = User::factory()->count(2)->create();
    letOpen($repository, RepositoryPermission::Read, $reader);
    $thread = threadWithOneEvent(Thread::factory()->create(['repo' => 'acme/app']));

    foreach (['', '/1'] as $suffix) {
        readThreadEvents($client, $outsider, $thread->public_id, $suffix)->assertNotFound();
        readThreadEvents($client, $reader, $thread->public_id, $suffix)->assertOk();
    }
})->with('clients');

it('gives no event of another thread under the sequence of this one', function (string $client) {
    $user = User::factory()->create();
    threadWithOneEvent(Thread::factory()->private()->create(), 'other thread');
    $own = Thread::factory()->create();

    readThreadEvents($client, $user, $own->public_id, '/1')->assertNotFound();
    expect(readThreadEvents($client, $user, $own->public_id)->assertOk()->json('events'))->toBe([]);
})->with('clients');

it('refuses a guest the events of a team thread', function () {
    $thread = threadWithOneEvent(Thread::factory()->create());

    foreach (['/threads', '/api/app/v1/threads'] as $base) {
        foreach (['', '/1'] as $suffix) {
            $this->getJson("{$base}/{$thread->public_id}/events{$suffix}", ['X-Yak-Protocol' => '1'])->assertUnauthorized();
        }
    }
});

/*
 * The visibility scope of the route binding hides most threads already. The controllers ask the thread policy too, so a
 * rule that only the policy knows still counts.
 */
it('answers 404 when the thread policy refuses a thread that the query found', function (string $client) {
    $thread = threadWithOneEvent(Thread::factory()->create());
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);

    foreach (['', '/1'] as $suffix) {
        readThreadEvents($client, User::factory()->create(), $thread->public_id, $suffix)->assertNotFound();
    }
})->with('clients');
