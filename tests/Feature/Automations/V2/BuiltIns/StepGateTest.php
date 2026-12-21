<?php

use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\PrReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\BuiltInAutomations;

it('lets the agent run when the automation has no steps', function () {
    $result = app(AutomationStepGate::class)->run(Automation::factory()->create(['steps' => null]), 'acme/api', false);

    expect($result->shouldRun)->toBeTrue()->and($result->payload)->toBeNull();
});

it('does not start the agent when the steps find nothing, and says why in plain words', function () {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    $automation = app(BuiltInAutomations::class)->row(BuiltInAutomation::TunePrReviews);

    $result = app(AutomationStepGate::class)->run($automation, 'acme/api', false);

    expect($result->shouldRun)->toBeFalse()
        ->and($result->payload)->toBeNull()
        ->and($result->say)->toBe('There was no feedback on the reviews in the last four weeks.');
});

it('turns the items of the steps into the payload of the run', function () {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'submitted_at' => now()->subDays(6), 'created_at' => now()->subDays(6)]);
    PrTeammateReviewThread::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 4, 'commented_at' => now()->subDays(5)]);

    $result = app(AutomationStepGate::class)->run(app(BuiltInAutomations::class)->row(BuiltInAutomation::TunePrReviews), 'acme/api', false);

    expect($result->shouldRun)->toBeTrue()
        ->and($result->payload)->toStartWith('```')->toContain('Tune PR reviews')
        ->and($result->say)->toBe('The steps found 1 item.');
});

it('does not start the agent for a repository it does not know, a step it does not know, or a step that fails', function () {
    Repository::factory()->create(['slug' => 'acme/api']);
    $gate = app(AutomationStepGate::class);

    expect($gate->run(Automation::factory()->create(['steps' => [['step' => 'review_feedback']]]), 'acme/missing', false)->say)->toBe('Yak does not know the repository acme/missing.');

    $unknown = $gate->run(Automation::factory()->create(['steps' => [['step' => 'made_up']]]), 'acme/api', false);
    expect($unknown->shouldRun)->toBeFalse()->and($unknown->say)->toBe('There is no step named made_up.')->and($unknown->hasFailed)->toBeFalse();

    $failing = $gate->run(Automation::factory()->create(['steps' => [['step' => 'connection_check', 'settings' => ['connection_id' => 1, 'tool' => 'x', 'path' => 'y']]]]), 'acme/api', false);
    expect($failing->shouldRun)->toBeFalse();
});
