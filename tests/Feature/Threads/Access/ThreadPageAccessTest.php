<?php

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Inertia\Testing\AssertableInertia as Assert;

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
