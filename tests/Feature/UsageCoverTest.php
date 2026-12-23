<?php

use App\Actions\CoverSharedAccount;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\User;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo('2026-12-16 11:30:00');
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak']);
    $this->work = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Work']);
});

function limitShared(ClaudeAccount $shared): void
{
    ClaudeAccountUsageSample::factory()->for($shared)->fiveHour()->at(CarbonImmutable::now()->subMinute())->create([
        'utilisation' => 1.02,
        'status' => 'rejected',
        'resets_at' => CarbonImmutable::parse('2026-12-16 14:30:00'),
    ]);
}

it('covers a shared account at its limit with an own account until the limit resets', function (): void {
    limitShared($this->shared);

    $this->post(route('usage.cover.store', $this->shared), ['account_id' => $this->work->id])->assertRedirect();

    $shared = $this->shared->fresh();
    expect($shared->covered_by_account_id)->toBe($this->work->id)
        ->and($shared->covered_until?->toDateTimeString())->toBe('2026-12-16 14:30:00')
        ->and($shared->standIn()->is($this->work))->toBeTrue();
});

it('refuses a cover with another persons account, an unusable account, or for a shared account that is not at its limit', function (): void {
    $someoneElses = ClaudeAccount::factory()->create();
    $expired = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    $expired->markExpired();

    $this->post(route('usage.cover.store', $this->shared), ['account_id' => $this->work->id])->assertForbidden();

    limitShared($this->shared);

    $this->post(route('usage.cover.store', $this->shared), ['account_id' => $someoneElses->id])->assertForbidden();
    $this->post(route('usage.cover.store', $this->shared), ['account_id' => $expired->id])->assertForbidden();
    $this->post(route('usage.cover.store', $this->work), ['account_id' => $this->work->id])->assertForbidden();

    expect($this->shared->fresh()->covered_by_account_id)->toBeNull();
});

it('lets the person who covers, or an admin, end the cover early, and nobody else', function (): void {
    $this->shared->forceFill(['covered_by_account_id' => $this->work->id, 'covered_until' => now()->addHours(3)])->save();

    $this->actingAs(User::factory()->create())->delete(route('usage.cover.destroy', $this->shared))->assertForbidden();
    expect($this->shared->fresh()->covered_by_account_id)->toBe($this->work->id);

    $this->actingAs($this->user)->delete(route('usage.cover.destroy', $this->shared))->assertRedirect();
    expect($this->shared->fresh()->covered_by_account_id)->toBeNull();

    $this->shared->forceFill(['covered_by_account_id' => $this->work->id, 'covered_until' => now()->addHours(3)])->save();
    $this->actingAs(User::factory()->admin()->create())->delete(route('usage.cover.destroy', $this->shared))->assertRedirect();
    // The end time stays, so that a fallback account does not take up the cover a person ended.
    expect($this->shared->fresh())->covered_by_account_id->toBeNull()->covered_until->not->toBeNull();
});

it('stands in for the shared account only while the cover lasts and the covering account works', function (): void {
    $this->shared->forceFill(['covered_by_account_id' => $this->work->id, 'covered_until' => now()->addHour()])->save();
    expect($this->shared->fresh()->standIn()->is($this->work))->toBeTrue();

    $this->work->markExpired();
    expect($this->shared->fresh()->standIn()->is($this->shared))->toBeTrue();

    $this->shared->forceFill(['covered_until' => now()->subMinute()])->save();
    expect($this->shared->fresh()->standIn()->is($this->shared))->toBeTrue();
});

it('does not let another person replace a cover that is on, but lets its owner switch accounts', function (): void {
    limitShared($this->shared);
    $this->shared->forceFill(['covered_by_account_id' => $this->work->id, 'covered_until' => now()->addHours(3)])->save();
    $other = User::factory()->create();
    $theirs = ClaudeAccount::factory()->create(['owner_user_id' => $other->id]);

    $this->actingAs($other)->post(route('usage.cover.store', $this->shared), ['account_id' => $theirs->id])->assertForbidden();
    expect($this->shared->fresh()->covered_by_account_id)->toBe($this->work->id);

    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    $this->actingAs($this->user)->post(route('usage.cover.store', $this->shared), ['account_id' => $personal->id])->assertRedirect();
    expect($this->shared->fresh()->covered_by_account_id)->toBe($personal->id);
});

it('does not start a cover when another began since the request was checked', function (): void {
    limitShared($this->shared);
    $stale = $this->shared->fresh();
    $this->shared->forceFill(['covered_by_account_id' => ClaudeAccount::factory()->create()->id, 'covered_until' => now()->addHours(3)])->save();

    expect(app(CoverSharedAccount::class)->start($stale, $this->work))->toBeFalse()
        ->and($this->shared->fresh()->covered_by_account_id)->not->toBe($this->work->id);
});
