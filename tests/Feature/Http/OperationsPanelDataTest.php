<?php

use App\Http\Resources\OperationsPanelData;
use App\Models\BranchDeployment;
use App\Models\Observation;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

test('the live counts are shared on the pages of Settings and null elsewhere', function () {
    $user = User::factory()->create(['has_seen_setup_card_at' => now()]);

    $this->actingAs($user)->get(route('repos'))
        ->assertInertia(fn (Assert $page) => $page->has('operationsPanel.counts')->missing('operationsPanel.repositories'));
    $this->actingAs($user)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->has('operationsPanel.counts'));
    $this->actingAs($user)->get(route('changelog'))
        ->assertInertia(fn (Assert $page) => $page->where('operationsPanel', null));
});

test('counts reflect deployments, pr reviews and observations', function () {
    Repository::factory()->count(2)->create();
    BranchDeployment::factory()->running()->count(3)->create();
    BranchDeployment::factory()->destroyed()->create();
    PrReview::factory()->count(2)->create();
    PrReview::factory()->dismissed()->create();
    PrReview::factory()->create(['pr_closed_at' => now(), 'pr_merged_at' => now()]);
    Observation::factory()->count(2)->create();
    Observation::factory()->create(['created_at' => now()->subDays(3)]);

    $data = OperationsPanelData::for();

    expect($data['counts'])->toBe(['repositories' => Repository::selectable()->count(), 'deployments' => 3, 'prReviews' => 4, 'observations' => 3])
        ->and($data['deploymentsRunning'])->toBe(3)
        ->and($data['prReviewsOpen'])->toBe(2)
        ->and($data['observationsNew'])->toBe(2);
});
