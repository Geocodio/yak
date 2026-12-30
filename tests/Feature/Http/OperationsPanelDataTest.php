<?php

use App\Http\Resources\OperationsPanelData;
use App\Models\BranchDeployment;
use App\Models\Observation;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('shares the live counts on the pages of Settings and null elsewhere', function () {
    $this->withoutVite();
    $this->actingAs(User::factory()->create(['has_seen_setup_card_at' => now()]));

    $this->get(route('repos'))
        ->assertInertia(fn (Assert $page) => $page->has('operationsPanel.counts')->missing('operationsPanel.repositories'));
    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->has('operationsPanel.counts'));
    foreach (['observations', 'observations.open'] as $view) {
        $this->get(route($view))->assertInertia(fn (Assert $page) => $page->has('operationsPanel.counts'));
    }
    $this->get(route('changelog'))->assertInertia(fn (Assert $page) => $page->where('operationsPanel', null));
});

it('counts repositories, live deployments, pull request reviews and the observations of the last day', function () {
    Repository::factory()->count(2)->create();
    $deployment = BranchDeployment::factory()->create(['status' => 'running']);
    foreach (['running', 'pending', 'starting', 'hibernated', 'failed', 'destroying', 'destroyed'] as $status) {
        BranchDeployment::factory()->create(['status' => $status, 'repository_id' => $deployment->repository_id]);
    }
    PrReview::factory()->count(2)->create();
    PrReview::factory()->dismissed()->create();
    PrReview::factory()->create(['pr_closed_at' => now(), 'pr_merged_at' => now()]);
    Observation::factory()->create();
    Observation::factory()->create(['created_at' => now()->subDay()]);
    Observation::factory()->create(['created_at' => now()->subDay()->subSecond()]);

    expect(OperationsPanelData::for())->toBe([
        'counts' => ['repositories' => Repository::selectable()->count(), 'deployments' => 6, 'prReviews' => 4, 'observations' => 3],
        'deploymentsRunning' => 2,
        'prReviewsOpen' => 2,
        'observationsNew' => 2,
        'tuningSuggestions' => 0,
    ]);
});
