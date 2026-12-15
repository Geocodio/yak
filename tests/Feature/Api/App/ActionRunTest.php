<?php

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;

it('shows a run to the person who started it and to a viewer of its thread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $run = ActionRun::factory()->create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => 'thread.close', 'started_by_user_id' => $user->id]);

    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('kind', 'thread.close')->assertJsonPath('status', 'pending');
    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor(User::factory()->create()))->assertOk();
});

it('answers a private thread run like a missing one for a stranger', function () {
    $owner = User::factory()->create();
    $thread = privateThreadOf($owner);
    $run = ActionRun::factory()->create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'started_by_user_id' => $owner->id]);

    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor(User::factory()->create()))->assertNotFound();
    $this->getJson('/api/app/v1/action-runs/999999', phoneHeadersFor($owner))->assertNotFound();
});

it('shows a delete run to its owner after the thread is gone', function () {
    $user = User::factory()->create();
    $run = ActionRun::factory()->create(['subject_type' => $user->getMorphClass(), 'subject_id' => $user->id, 'kind' => 'thread.delete.abcd1234', 'started_by_user_id' => $user->id, 'status' => 'done', 'result' => ['redirectTo' => '/']]);

    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor($user))->assertOk()->assertJsonPath('result.redirectTo', '/');
});
