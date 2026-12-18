<?php

use App\Http\Resources\ClaudeAccountData;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;

it('never carries the secret and has the documented keys', function () {
    $account = ClaudeAccount::factory()->system()->expiring(5)->create(['secret' => 'sk-ant-oat01-topsecret', 'last_error' => 'oops']);
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/web', 'claude_account_id' => $account->id]);

    $data = ClaudeAccountData::from($account);

    expect(array_keys($data))->toBe(['id', 'name', 'kind', 'icon', 'color', 'isSystem', 'isDefault', 'defaultModel', 'defaultEffort', 'maxConcurrentTurns', 'maxConcurrentDeepReviews', 'status', 'validatedAt', 'expiresAt', 'expiresSoon', 'lastUsedAt', 'lastError', 'routes'])
        ->and(json_encode($data))->not->toContain('topsecret')
        ->and($data['isSystem'])->toBeTrue()
        ->and($data['expiresSoon'])->toBeTrue()
        ->and($data['routes'])->toBe([['repo' => 'acme/web', 'work' => 'reviews']]);
});

it('lists no routes for an account without one', function () {
    expect(ClaudeAccountData::from(ClaudeAccount::factory()->create())['routes'])->toBe([]);
});
