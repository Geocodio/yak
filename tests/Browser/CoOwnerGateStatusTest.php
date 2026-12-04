<?php

use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use Illuminate\Support\Facades\Cache;

it('shows the co-owner gate status on the repository page', function () {
    $repository = Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $owner = User::factory()->withGitHub(1, 'mathias')->create(['name' => 'Mathias Hansen']);
    $this->mock(GitHubWriteAccess::class, function ($mock) {
        $mock->shouldReceive('check')->andReturn('write');
        $mock->shouldReceive('hasWriteAccess')->andReturn(true);
    });
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => concernsYaml()]);
    fakeRiskMapGitHub([]);
    $this->actingAs($owner);

    visit(route('repos.settings.show', ['repository' => $repository, 'section' => 'review']))
        ->assertSee('Concerns present')
        ->assertVisible('[data-testid="co-owner-gate-status"]')
        ->assertSee('No fallback owner')
        ->assertNoJavascriptErrors();
});

function visitGateStatus(string $mode, ?User $fallback = null, bool $canWrite = false): mixed
{
    $repository = Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main', 'default_responsible_user_id' => $fallback?->id]);
    Cache::flush();
    $viewer = User::factory()->create();
    test()->mock(GitHubWriteAccess::class, function ($mock) use ($canWrite) {
        $mock->shouldReceive('check')->andReturn($canWrite ? 'write' : 'read');
        $mock->shouldReceive('hasWriteAccess')->andReturn($canWrite);
    });
    $files = ['config.yml' => "version: 1\nco_owner_gate:\n  mode: {$mode}\n"];
    $files['risk-profile.yml'] = concernsYaml();
    fakeYakFiles($files);
    fakeRiskMapGitHub([]);
    test()->actingAs($viewer);

    return visit(route('repos.settings.show', ['repository' => $repository, 'section' => 'review']));
}

it('shows the no-fallback-owner state', function () {
    visitGateStatus('enforce')
        ->assertSee('Enforce is on, but no fallback owner is set.')
        ->assertSee('No fallback owner')
        ->assertNoJavascriptErrors();
});

it('shows the fallback owner when it resolves', function () {
    visitGateStatus('enforce', User::factory()->withGitHub(5, 'cory')->create(['name' => 'Cory Mawhorter']), canWrite: true)
        ->assertSee('Fallback owner')
        ->assertSee('Cory Mawhorter')
        ->assertMissing('[data-testid="co-owner-gate-callout"]')
        ->assertNoJavascriptErrors();
});

it('shows the gate-off state', function () {
    visitGateStatus('off')
        ->assertSee('The gate is off for this repository.')
        ->assertSee('Held-change checks are not run while it is off.')
        ->assertSee('Not used while the gate is off.')
        ->assertNoJavascriptErrors();
});
