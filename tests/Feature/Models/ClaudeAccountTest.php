<?php

use App\Enums\ClaudeAccountColor;
use App\Enums\ClaudeAccountIcon;
use App\Enums\ClaudeAccountStatus;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageReadings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('has appearance defaults and system leaves no owner', function () {
    $account = ClaudeAccount::factory()->create()->refresh();
    expect($account->icon)->toBe(ClaudeAccountIcon::Briefcase)
        ->and($account->color)->toBe(ClaudeAccountColor::Violet)
        ->and(ClaudeAccount::factory()->system()->create()->owner_user_id)->toBeNull();
});

it('encrypts the secret and hides it', function () {
    $account = ClaudeAccount::factory()->create(['secret' => 'sk-ant-oat01-plain']);

    expect(DB::table('claude_accounts')->where('id', $account->id)->value('secret'))->not->toBe('sk-ant-oat01-plain')
        ->and($account->fresh()->secret)->toBe('sk-ant-oat01-plain')
        ->and($account->toArray())->not->toHaveKey('secret')
        ->and($account->toJson())->not->toContain('sk-ant-oat01-plain');
});

it('decides usability', function (ClaudeAccount $account, bool $usable) {
    expect($account->isUsable())->toBe($usable);
})->with([
    'active' => [fn () => ClaudeAccount::factory()->make(), true],
    'invalid' => [fn () => ClaudeAccount::factory()->invalid()->make(), false],
    'expired' => [fn () => ClaudeAccount::factory()->expired()->make(), false],
    'future expiry' => [fn () => ClaudeAccount::factory()->make(['expires_at' => now()->addYear()]), true],
    'past expiry but active' => [fn () => ClaudeAccount::factory()->make(['expires_at' => now()->subDay()]), false],
]);

it('keeps one default per owner and one global system default', function () {
    $user = User::factory()->create();
    $a = ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id]);
    $b = ClaudeAccount::factory()->create(['owner_user_id' => $user->id]);
    $other = ClaudeAccount::factory()->default()->create();
    $b->markDefaultFor($user);

    expect($a->fresh()->is_default)->toBeFalse()->and($b->fresh()->is_default)->toBeTrue()->and($other->fresh()->is_default)->toBeTrue();

    $s1 = ClaudeAccount::factory()->system()->default()->create();
    $s2 = ClaudeAccount::factory()->system()->create();
    $s2->markDefaultFor(null);

    expect($s1->fresh()->is_default)->toBeFalse()->and(ClaudeAccount::globalSystemAccount()?->id)->toBe($s2->id);
});

it('records invalid, expired and used', function () {
    $account = ClaudeAccount::factory()->create();
    $account->markUsed();
    expect($account->fresh()->last_used_at)->not->toBeNull();
    $account->markInvalid('bad token');
    expect($account->fresh()->status)->toBe(ClaudeAccountStatus::Invalid)->and($account->fresh()->last_error)->toBe('bad token');
    $account->markExpired();
    expect($account->fresh()->status)->toBe(ClaudeAccountStatus::Expired);
});

it('reports credential shape and expiry warning', function () {
    expect(ClaudeAccount::factory()->make(['secret' => 'x'])->credential())->toBe(['type' => 'oauth_token', 'value' => 'x'])
        ->and(ClaudeAccount::factory()->apiKey()->make(['secret' => 'k'])->credential())->toBe(['type' => 'api_key', 'value' => 'k'])
        ->and(ClaudeAccount::factory()->expiring(10)->make()->expiresSoon())->toBeTrue()
        ->and(ClaudeAccount::factory()->expiring(30)->make()->expiresSoon())->toBeFalse()
        ->and(ClaudeAccount::factory()->make()->expiresSoon())->toBeFalse();
});

it('scopes checked accounts', function () {
    ClaudeAccount::factory()->create();
    $checked = ClaudeAccount::factory()->create(['validated_at' => now()]);
    expect(ClaudeAccount::query()->checked()->pluck('id')->all())->toBe([$checked->id]);
});

it('never believes a reset time in the past or beyond the longest limit', function () {
    $this->freezeSecond();
    $account = ClaudeAccount::factory()->create();
    $fallback = now()->addMinutes((int) config('yak.threads.usage_limit_fallback_minutes'))->toIso8601String();
    $recorded = function (?CarbonImmutable $resetsAt) use ($account): ?string {
        $account->recordUsageLimit($resetsAt);

        return $account->fresh()->usage_limit_resets_at?->toIso8601String();
    };

    expect($recorded(CarbonImmutable::now()->addYears(3)))->toBe($fallback);

    $weekly = CarbonImmutable::now()->addDays(7);
    expect($recorded($weekly))->toBe($weekly->toIso8601String())
        ->and($recorded(null))->toBe($weekly->toIso8601String())
        ->and($recorded(CarbonImmutable::now()->addYears(3)))->toBe($weekly->toIso8601String())
        ->and($recorded(CarbonImmutable::now()->subMinute()))->toBe($weekly->toIso8601String());
});

it('keeps no usage reading with a reset time beyond its window', function () {
    $account = ClaudeAccount::factory()->create();
    $line = fn (int $resetsAt): array => ['type' => 'rate_limit_event', 'rate_limit_info' => ['unifiedWindows' => ['five_hour' => ['utilization' => 1, 'status' => 'rejected', 'resetsAt' => $resetsAt]]]];

    app(UsageReadings::class)->record($account, $line(now()->addDays(2)->getTimestamp()), now());
    expect(ClaudeAccountUsageSample::query()->count())->toBe(0);

    app(UsageReadings::class)->record($account, $line(now()->addHours(3)->getTimestamp()), now());
    expect(ClaudeAccountUsageSample::query()->count())->toBe(1);
});
