<?php

use App\Enums\TaskStatus;
use App\Models\User;
use Illuminate\Support\Facades\Http;

it('re-runs a failed run from its button and shows a refused re-run', function () {
    $this->actingAs(User::factory()->create());
    Http::fake();
    config()->set('yak.channels.github.installation_id', 12345);
    seedReviewRun(['status' => TaskStatus::Failed, 'created_at' => now(), 'started_at' => now(), 'error_log' => 'GitHub returned 404 for the pull request diff.']);

    visit('/pr-reviews/for/acme/api/50')
        ->assertSeeIn('[data-testid="run-error"]', 'GitHub returned 404 for the pull request diff.')
        ->click('[data-testid="run-rerun"]')
        ->assertSee('Failed to fetch PR from GitHub.');
});
