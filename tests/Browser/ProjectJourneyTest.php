<?php

use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Prompts\ProjectRules;
use Illuminate\Support\Facades\Queue;

it('makes a project from a thread, and the next thread follows what a person decided', function () {
    Queue::fake();
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/web', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $thread = Thread::factory()->create(['title' => 'Checkout redesign', 'repo' => 'acme/web', 'created_by_user_id' => $user->id]);
    $this->actingAs($user);

    visit(route('threads.show', $thread))
        ->click('[data-testid="thread-project-add"]')
        ->click('text=Make this thread a project')
        ->assertPathBeginsWith('/projects/')
        ->assertSeeIn('[data-testid="your-projects"]', 'Checkout redesign')
        ->click('[data-testid="project-decision-add"]')
        ->type('[data-testid="project-decision-text"]', 'The total stays in sight.')
        ->click('[data-testid="project-decision-save"]')
        ->assertMissing('[data-testid="project-decision-text"]')
        ->assertSeeIn('[data-testid="project-decisions"]', 'The total stays in sight.')
        ->type('[data-testid="project-start-text"]', 'Shorten the address step')
        ->click('[data-testid="project-start-submit"]')
        ->assertPathBeginsWith('/threads/')
        ->assertSeeIn('[data-testid="thread-project-link"]', 'Checkout redesign')
        ->assertNoJavaScriptErrors();

    $next = Thread::query()->latest('id')->firstOrFail();

    expect($next->id)->not->toBe($thread->id)
        ->and($next->project_id)->toBe(Project::query()->sole()->id)
        ->and(ProjectRules::text($next))->toContain('The total stays in sight.');
});
