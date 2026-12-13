<?php

use App\Enums\RepositoryRole;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('says "No repository" until one joins the thread', function () {
    Repository::workspace();
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('isWithoutRepository', true)
        ->where('thread.hasRepository', true)
        ->where('teleport.canTeleport', false));

    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs']);

    $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('isWithoutRepository', false));
});
