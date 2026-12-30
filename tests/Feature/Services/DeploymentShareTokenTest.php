<?php

use App\Models\BranchDeployment;
use App\Services\DeploymentShareTokens;

beforeEach(function () {
    $this->tokens = app(DeploymentShareTokens::class);
});

it('keeps only the hash of a token that opens its own preview until it is revoked', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    $token = $this->tokens->mint($deployment, expiresInDays: 7);
    $cookie = $this->tokens->cookieValue($deployment);

    expect(strlen($token))->toBe(32)
        ->and($deployment->fresh()->public_share_token_hash)->toBe(hash('sha256', $token))
        ->and($deployment->fresh()->public_share_expires_at->toDateTimeString())->toBe(now()->addDays(7)->toDateTimeString())
        ->and($this->tokens->verify($deployment, $token))->toBeTrue()
        ->and($this->tokens->verify($deployment, 'wrong'))->toBeFalse()
        ->and($this->tokens->verifyCookie($deployment, $cookie))->toBeTrue()
        ->and($this->tokens->verifyCookie($deployment, 'wrong'))->toBeFalse();

    // Another preview with the same token hash does not take this cookie.
    $other = BranchDeployment::factory()->running()->create(['public_share_token_hash' => hash('sha256', $token)]);
    expect($this->tokens->verifyCookie($other, $cookie))->toBeFalse();

    $this->tokens->revoke($deployment);

    expect($deployment->fresh()->public_share_token_hash)->toBeNull()
        ->and($deployment->fresh()->public_share_expires_at)->toBeNull()
        ->and($this->tokens->verify($deployment, $token))->toBeFalse()
        ->and($this->tokens->verifyCookie($deployment, $cookie))->toBeFalse();
});

it('ends the old token and cookie when a new link is made', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    $old = $this->tokens->mint($deployment, expiresInDays: 7);
    $oldCookie = $this->tokens->cookieValue($deployment);

    $new = $this->tokens->mint($deployment, expiresInDays: 7);

    expect($this->tokens->verify($deployment, $old))->toBeFalse()
        ->and($this->tokens->verifyCookie($deployment, $oldCookie))->toBeFalse()
        ->and($this->tokens->verify($deployment, $new))->toBeTrue();
});

it('refuses the token and the cookie after the link expires', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    $token = $this->tokens->mint($deployment, expiresInDays: 1);
    $cookie = $this->tokens->cookieValue($deployment);

    $this->travel(25)->hours();

    expect($this->tokens->verify($deployment, $token))->toBeFalse()
        ->and($this->tokens->verifyCookie($deployment, $cookie))->toBeFalse();
});

it('keeps the lifetime between one day and the configured maximum', function (int $asked, int $days) {
    config()->set('yak.deployments.share.max_days', 14);
    $deployment = BranchDeployment::factory()->running()->create();

    $this->tokens->mint($deployment, expiresInDays: $asked);

    expect($deployment->fresh()->public_share_expires_at->toDateTimeString())->toBe(now()->addDays($days)->toDateTimeString());
})->with([[60, 14], [0, 1]]);
