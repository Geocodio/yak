<?php

use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\User;
use Tests\Support\VisibilityWorld;

it('reports the state of a deployment', function (array $attributes, array $expected, bool $hasDeploymentsOn = true) {
    BranchDeployment::factory()->create([
        'hostname' => 'foo.yak.example.com',
        'repository_id' => Repository::factory()->state(['deployments_enabled' => $hasDeploymentsOn]),
        ...$attributes,
    ]);

    $this->actingAs(User::factory()->create())
        ->getJson('/internal/deployments/status?host=foo.yak.example.com')
        ->assertOk()
        ->assertExactJson($expected);
})->with([
    'running' => [['status' => 'running', 'failure_reason' => 'old'], ['state' => 'ready']],
    'pending' => [['status' => 'pending'], ['state' => 'pending']],
    'starting' => [['status' => 'starting'], ['state' => 'pending']],
    'hibernated' => [['status' => 'hibernated'], ['state' => 'pending']],
    'failed' => [['status' => 'failed', 'failure_reason' => 'boom'], ['state' => 'failed', 'reason' => 'boom']],
    'failed without a reason' => [['status' => 'failed'], ['state' => 'failed']],
    'destroying' => [['status' => 'destroying', 'pr_state' => 'open'], ['state' => 'failed']],
    'destroyed, pull request open' => [['status' => 'destroyed', 'pr_state' => 'open'], ['state' => 'pending']],
    'destroyed, pull request closed' => [['status' => 'destroyed', 'pr_state' => 'closed'], ['state' => 'failed']],
    'destroyed, deployments off' => [['status' => 'destroyed', 'pr_state' => 'open'], ['state' => 'failed'], false],
]);

it('answers only for a preview that a signed-in person may see', function () {
    $world = VisibilityWorld::build();
    $status = fn (string $host) => $this->get('/internal/deployments/status?host=' . $host);

    $status(VisibilityWorld::HOSTNAME)->assertUnauthorized();

    $this->actingAs($world->other);
    $status(VisibilityWorld::HOSTNAME)->assertNotFound();
    $status('ghost.test')->assertNotFound();

    $this->actingAs($world->owner);
    $status(VisibilityWorld::HOSTNAME)->assertOk()->assertExactJson(['state' => 'ready']);
    $status('private-preview--api.test')->assertOk()->assertExactJson(['state' => 'ready']);
});
