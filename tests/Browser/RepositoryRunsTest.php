<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

it('retries a failed setup run', function () {
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
    Repository::factory()->create(['slug' => 'acme/site']);
    $failed = YakTask::factory()->create(['repo' => 'acme/site', 'mode' => TaskMode::Setup, 'external_id' => 'setup-failed', 'status' => TaskStatus::Failed, 'error_log' => 'port 8000 never answered within 90 seconds']);

    visit("/repos/acme/site/runs/{$failed->public_id}")
        ->assertSeeIn('[data-testid="run-error"]', 'port 8000 never answered within 90 seconds')
        ->click('[data-testid="run-retry"]')
        ->assertPresent('[data-testid="run-live"]');

    expect($failed->fresh()->status)->toBe(TaskStatus::Pending);
});
