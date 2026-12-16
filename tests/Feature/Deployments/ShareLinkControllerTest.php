<?php

use App\Models\BranchDeployment;
use App\Models\User;
use App\Services\DeploymentShareTokens;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('mint creates a share link and exposes the URL once via flash', function () {
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);

    $this->post(route('deployments.share.store', $deployment), ['expires_in_days' => 7])
        ->assertRedirect(route('deployments.show', $deployment));

    expect($deployment->fresh()->public_share_token_hash)->not->toBeNull();

    $this->get(route('deployments.show', $deployment))
        ->assertInertia(fn (Assert $page) => $page->where('shareLink.active', true));
});

test('mint exposes the minted URL once via the mintedUrl prop', function () {
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);

    $this->post(route('deployments.share.store', $deployment), ['expires_in_days' => 7]);

    $this->get(route('deployments.show', $deployment))
        ->assertInertia(fn (Assert $page) => $page->where('mintedUrl', fn ($v) => is_string($v) && str_starts_with($v, 'https://foo.yak.example.com/_share/')));

    // The minted URL is a one-time flash -- a second visit must not see it again.
    $this->get(route('deployments.show', $deployment))
        ->assertInertia(fn (Assert $page) => $page->where('mintedUrl', null));
});

test('revoke removes the share token', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    app(DeploymentShareTokens::class)->mint($deployment->fresh(), expiresInDays: 7);

    $this->delete(route('deployments.share.destroy', $deployment))
        ->assertRedirect(route('deployments.show', $deployment))
        ->assertSessionHas('success', 'Share link revoked.');

    expect($deployment->fresh()->public_share_token_hash)->toBeNull();
});

test('a deployment with apps lists each app and mints a share link per app', function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $deployment = BranchDeployment::factory()->running()->create([
        'hostname' => 'foo.yak.example.com',
        'preview_manifest' => ['apps' => [['name' => 'web', 'default' => true], ['name' => 'api'], ['name' => str_repeat('a', 62)]]],
    ]);

    $this->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page
        ->where('apps.0', ['name' => 'web', 'url' => 'https://foo.yak.example.com', 'shareUrl' => null, 'isDefault' => true, 'needsRebuild' => false])
        ->where('apps.1.url', 'https://foo--api.yak.example.com')
        ->where('apps.2', ['name' => str_repeat('a', 62), 'url' => null, 'shareUrl' => null, 'isDefault' => false, 'needsRebuild' => true]));

    $this->post(route('deployments.share.store', $deployment), ['expires_in_days' => 7]);

    $this->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page
        ->where('apps.0.shareUrl', fn ($url) => str_starts_with($url, 'https://foo.yak.example.com/_share/'))
        ->where('apps.1.shareUrl', fn ($url) => str_starts_with($url, 'https://foo--api.yak.example.com/_share/'))
        ->where('apps.2.shareUrl', null));
});

test('a deployment without apps lists one default app', function () {
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);

    $this->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page
        ->has('apps', 1)->where('apps.0.isDefault', true)->where('apps.0.url', 'https://foo.yak.example.com'));
});

test('the displayed port is the default app port', function () {
    $deployment = BranchDeployment::factory()->running()->create([
        'preview_manifest' => ['port' => 3000, 'apps' => [['name' => 'web', 'default' => true, 'port' => 8081]]],
    ]);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page->where('manifest.port', 8081));
});
