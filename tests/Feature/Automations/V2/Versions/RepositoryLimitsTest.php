<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/api']);
    $this->admin = User::factory()->admin()->create();
    $this->automation = Automation::factory()->create(['created_by_user_id' => $this->admin->id, 'repository' => 'acme/app', 'repository_mode' => 'list', 'repositories' => ['acme/app']]);
});

it('refuses a limit for a repository the automation does not run in', function (string $slug): void {
    $this->actingAs($this->admin)
        ->patch(route('automations.update', $this->automation), ['repository_mode' => 'list', 'repositories' => ['acme/app'], 'guardrails' => ['repositories' => [$slug => ['runs_per_day' => 2]]]])
        ->assertSessionHasErrors('guardrails.repositories');
})->with(['another repository' => 'acme/api', 'a repository that does not exist' => 'acme/nowhere']);

it('keeps a limit for a repository the automation runs in', function (): void {
    $this->actingAs($this->admin)
        ->patch(route('automations.update', $this->automation), ['repository_mode' => 'list', 'repositories' => ['acme/app'], 'guardrails' => ['repositories' => ['acme/app' => ['runs_per_day' => 2]]]])
        ->assertSessionHasNoErrors();

    expect($this->automation->fresh()->guardrails['repositories'])->toBe(['acme/app' => ['runs_per_day' => 2]]);
});

it('holds a repository to its own runs a day, and the others to the automation', function (): void {
    $this->automation->update(['is_active' => true, 'is_draft' => false, 'daily_limit' => 4, 'repositories' => ['acme/app', 'acme/api'], 'guardrails' => ['repositories' => ['acme/app' => ['runs_per_day' => 1]]]]);

    foreach (['acme/app', 'acme/api'] as $repository) {
        AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => $repository, 'state' => AutomationRunState::Result, 'thread_id' => Thread::factory()->create()->id, 'finished_at' => now()]);
    }

    $runner = app(AutomationRunner::class);

    expect($runner->skipReason($this->automation->fresh(), AutomationRunReason::Time, 'acme/app'))->toBe('The limit of 1 runs a day is used.')
        ->and($runner->skipReason($this->automation->fresh(), AutomationRunReason::Time, 'acme/api'))->toBeNull();
});

it('brings a person who saved the card back to the board', function (): void {
    $this->actingAs($this->admin)
        ->patch(route('automations.update', $this->automation), ['prompt' => 'Find the slowest job.'])
        ->assertRedirect(route('automations.show', $this->automation));
});
