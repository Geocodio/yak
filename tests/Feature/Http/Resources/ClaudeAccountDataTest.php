<?php

use App\Http\Resources\ClaudeAccountData;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;

it('gives the page shape of an account with its routes and never the secret', function () {
    $account = ClaudeAccount::factory()->system()->expiring(5)->create([
        'name' => 'Shared', 'secret' => 'sk-ant-oat01-topsecret', 'last_error' => 'oops', 'validated_at' => now(), 'last_used_at' => now()->subHour(),
    ]);
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/web', 'claude_account_id' => $account->id]);
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/app', 'claude_account_id' => $account->id]);
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/other']);

    $data = ClaudeAccountData::from($account->refresh());

    expect($data)->toBe([
        'id' => $account->id, 'name' => 'Shared', 'kind' => 'setup_token', 'icon' => 'briefcase', 'color' => 'violet',
        'isSystem' => true, 'isDefault' => false, 'defaultModel' => 'sonnet', 'defaultEffort' => null,
        'maxConcurrentTurns' => 16, 'maxConcurrentDeepReviews' => 2, 'status' => 'active',
        'validatedAt' => now()->toIso8601String(), 'expiresAt' => now()->addDays(5)->toIso8601String(), 'expiresSoon' => true,
        'lastUsedAt' => now()->subHour()->toIso8601String(), 'lastError' => 'oops',
        'routes' => [['repo' => 'acme/app', 'work' => 'reviews'], ['repo' => 'acme/web', 'work' => 'reviews']],
    ]);
});

it('says an account expires soon only inside the warning window', function () {
    config(['claude-accounts.expiry_warning_days' => 14]);
    $account = ClaudeAccount::factory()->system()->expiring(14)->create();

    expect(ClaudeAccountData::from($account))->toMatchArray(['expiresSoon' => true, 'routes' => []]);

    $account->expires_at = now()->addDays(14)->addSecond();
    expect(ClaudeAccountData::from($account)['expiresSoon'])->toBeFalse();

    $account->expires_at = now();
    expect(ClaudeAccountData::from($account)['expiresSoon'])->toBeFalse();
});
