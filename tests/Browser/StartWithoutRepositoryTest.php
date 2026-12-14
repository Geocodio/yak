<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('starts without a repository, adds one, and it becomes the repository of the thread', function () {
    Queue::fake();
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/api', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->type('[data-testid="start-thread-description"]', 'Write a short report on last quarter')
        ->click('[data-testid="start-thread-repo"]')
        ->click('text=None, added when needed')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'Added when needed')
        ->click('[data-testid="add-repo"]')
        ->click('acme/api')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'acme/api')
        ->assertCount('[data-testid="repo-chip"]', 1)
        ->click('[data-testid="start-thread-submit"]')
        ->assertPathBeginsWith('/threads/')
        ->assertNoJavaScriptErrors();

    expect(Thread::query()->latest('id')->firstOrFail()->repo)->toBe('acme/api');
});
