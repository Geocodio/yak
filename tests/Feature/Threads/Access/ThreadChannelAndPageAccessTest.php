<?php

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Broadcast;
use Inertia\Testing\AssertableInertia as Assert;

it('authorizes the thread channels by who may see the thread', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    // Channels register on the driver resolved at boot; register them on the Reverb driver too.
    Broadcast::purge();
    require base_path('routes/channels.php');
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $private = Thread::factory()->private($owner)->create();
    $team = Thread::factory()->create();

    foreach (['private-thread.', 'presence-thread-presence.'] as $channel) {
        $join = fn (User $user, string $publicId) => $this->actingAs($user)
            ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel . $publicId])
            ->getStatusCode();

        expect($join($owner, $private->public_id))->toBe(200, $channel)
            ->and($join($stranger, $private->public_id))->toBe(403, $channel)
            ->and($join($stranger, $team->public_id))->toBe(200, $channel)
            ->and($join($owner, 'zzzzzzzz'))->toBe(403, $channel);
    }
});

it('leaves a private thread out of the thread log, costs, analytics and system pages of other people, admins included', function () {
    $this->withoutVite();
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['title' => 'Quarterly layoff plan']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'secret/repo', 'cost_usd' => 4.25, 'created_at' => now()]);
    YakTask::factory()->create(['repo' => 'acme/api', 'cost_usd' => 1, 'created_at' => now()]);
    $pages = function (int $total, int $tasks, int|float $amount, array $repositories) use ($thread): void {
        $this->get(route('threads.log'))->assertInertia(fn (Assert $page) => $page
            ->where('counts.total', $total)
            ->where('rows.data', fn ($rows) => str_contains(json_encode($rows), $thread->public_id) === ($total === 2)
                && str_contains(json_encode($rows), 'Quarterly layoff plan') === ($total === 2)));
        $this->get('/costs')->assertInertia(fn (Assert $page) => $page
            ->where('summary.taskCount', $tasks)
            ->where('summary.claudeCode.amount', $amount));
        $this->get('/analytics')->assertInertia(fn (Assert $page) => $page->where('filters.repos', $repositories));
    };

    foreach (['person@example.com', 'admin@example.com'] as $email) {
        $this->actingAs(User::factory()->create(['email' => $email]));
        $pages(1, 1, 1, ['acme/api']);
        $this->get('/system/servers')->assertOk()->assertDontSee('secret/repo');
    }

    $this->actingAs($owner);
    $pages(2, 2, 5.25, ['acme/api', 'secret/repo']);
});

it('answers the thread page with 403 for a hidden thread, 404 for a missing one and the login page for a guest', function () {
    $this->withoutVite();
    $owner = User::factory()->create();
    $private = Thread::factory()->private($owner)->create();
    $team = Thread::factory()->create(['title' => 'Fix the cache']);

    $this->get("/threads/{$team->public_id}")->assertRedirect('/login');

    $this->actingAs(User::factory()->create());
    $this->get("/threads/{$private->public_id}")->assertForbidden();
    $this->get('/threads/999999')->assertNotFound();
    $this->get("/threads/{$team->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->where('thread.title', 'Fix the cache')
        ->where('canDrive', true));

    $this->actingAs($owner)->get("/threads/{$private->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('thread.visibility', 'private'));
});
