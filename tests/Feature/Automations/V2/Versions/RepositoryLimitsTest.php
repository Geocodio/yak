<?php

use App\Models\Automation;
use App\Models\Repository;
use App\Models\User;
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
