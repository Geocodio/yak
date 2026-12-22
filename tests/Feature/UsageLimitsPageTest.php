<?php

use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Thread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

function usageSample(ClaudeAccount $account, string $window, float $utilisation, CarbonImmutable $recordedAt, CarbonImmutable $resetsAt, string $status = 'allowed'): void
{
    ClaudeAccountUsageSample::factory()->for($account)->at($recordedAt)->create([
        'window' => $window,
        'utilisation' => $utilisation,
        'resets_at' => $resetsAt,
        'status' => $status,
    ]);
}

beforeEach(function (): void {
    $this->travelTo('2026-12-15 14:52:00');
    $this->now = CarbonImmutable::now();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('renders for a person without any account', function (): void {
    $this->get(route('usage'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('UsageLimits/Index')
            ->where('accounts', [])
            ->where('hasOwnAccount', false)
            ->where('firstSampleAt', null));
});

it('redirects guests to the login', function (): void {
    auth()->logout();

    $this->get(route('usage'))->assertRedirect('/login');
});

it('lists the own and the shared accounts and nobody elses', function (): void {
    $shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak']);
    $own = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Work']);
    ClaudeAccount::factory()->create(['name' => 'Someone else']);
    ClaudeAccount::factory()->apiKey()->create(['owner_user_id' => $this->user->id, 'name' => 'A key']);
    ClaudeAccount::factory()->system()->apiKey()->create(['name' => 'Shared key']);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Old'])->markExpired();

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.name', 'Yak')
            ->where('accounts.0.isShared', true)
            ->where('accounts.1.name', 'Old')
            ->where('accounts.1.status', 'expired')
            ->where('accounts.2.name', 'Work')
            ->where('accounts.2.isShared', false)
            ->has('accounts', 3)
            ->where('hasOwnAccount', true));
});

it('does not show another persons accounts to an admin', function (): void {
    $admin = User::factory()->admin()->create();
    ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Work']);
    $this->actingAs($admin);

    $this->get(route('usage'))->assertInertia(fn (Assert $page) => $page->has('accounts', 0));
});

it('has no 5-hour data for an account that reports a weekly limit only', function (): void {
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    usageSample($account, 'seven_day', 0.22, $this->now->subMinutes(10), $this->now->addDay());

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.hasFiveHour', false)
            ->where('accounts.0.current.fiveHour', null)
            ->where('accounts.0.current.sevenDay.percent', 22)
            ->where('accounts.0.windows', []));
});

it('shows a window whose reset has passed as reset', function (): void {
    $account = ClaudeAccount::factory()->system()->create();
    usageSample($account, 'five_hour', 0.93, $this->now->subHours(6), $this->now->subHour());
    usageSample($account, 'seven_day', 0.4, $this->now->subHours(6), $this->now->addDays(2));

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.current.fiveHour.percent', 0)
            ->where('accounts.0.current.fiveHour.isReset', true)
            ->where('accounts.0.current.sevenDay.percent', 40));
});

it('builds weeks, windows, limits and waiting time from the samples', function (): void {
    $account = ClaudeAccount::factory()->system()->create();
    $weekEnd = $this->now->addDays(2);
    $lastWeekEnd = $weekEnd->subDays(7);

    // Last week: hit the weekly limit, work waited from the rejection to the reset.
    usageSample($account, 'seven_day', 0.9, $lastWeekEnd->subDays(2), $lastWeekEnd);
    usageSample($account, 'seven_day', 1.0, $lastWeekEnd->subHours(10), $lastWeekEnd, 'rejected');
    // This week: two 5-hour windows, one of them rejected 35 minutes before its reset.
    usageSample($account, 'five_hour', 0.5, $this->now->subDays(3), $this->now->subDays(3)->addHours(3));
    usageSample($account, 'five_hour', 0.96, $this->now->subHours(2), $this->now->addHours(1));
    usageSample($account, 'five_hour', 1.0, $this->now->subMinutes(35), $this->now->addHours(1), 'rejected');
    usageSample($account, 'seven_day', 0.3, $this->now->subDays(3), $weekEnd);
    usageSample($account, 'seven_day', 0.74, $this->now->subMinutes(40), $weekEnd);

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.hasFiveHour', true)
            ->has('accounts.0.weeks', 2)
            ->where('accounts.0.weeks.0.used', 100)
            ->where('accounts.0.weeks.0.limitReached', true)
            ->where('accounts.0.weeks.0.waitMinutes', 600)
            ->where('accounts.0.weeks.0.isCurrent', false)
            ->where('accounts.0.weeks.1.used', 74)
            ->where('accounts.0.weeks.1.isCurrent', true)
            ->where('accounts.0.weeks.1.limitReached', false)
            ->has('accounts.0.windows', 2)
            ->where('accounts.0.windows.0.peak', 50)
            ->where('accounts.0.windows.0.limitReached', false)
            ->where('accounts.0.windows.1.peak', 100)
            ->where('accounts.0.windows.1.limitReached', true)
            ->where('accounts.0.windows.1.waitMinutes', 35)
            ->where('accounts.0.windows.1.weeklyAfter', 74)
            ->where('accounts.0.current.fiveHour.percent', 100)
            ->where('accounts.0.current.sevenDay.percent', 74)
            ->where('accounts.0.weeklySeries.0.percent', 90));
});

it('adds up the use around an early reset and stops the waiting time there', function (): void {
    $account = ClaudeAccount::factory()->system()->create();
    // 3.5 days into the week: 48% used, a partial reset to 18%, the limit, 2 hours of waiting, a full reset, then 10%.
    $weekEnd = $this->now->addDays(3)->addHours(12);
    usageSample($account, 'seven_day', 0.48, $this->now->subDays(2), $weekEnd);
    usageSample($account, 'seven_day', 0.47, $this->now->subDays(2)->addMinutes(10), $weekEnd);
    usageSample($account, 'seven_day', 0.18, $this->now->subDay(), $weekEnd);
    usageSample($account, 'seven_day', 1.0, $this->now->subHours(6), $weekEnd, 'rejected');
    usageSample($account, 'seven_day', 0.0, $this->now->subHours(4), $weekEnd);
    usageSample($account, 'seven_day', 0.1, $this->now->subMinutes(10), $weekEnd);

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.current.sevenDay.percent', 10)
            ->where('accounts.0.weeks.0.used', 140)
            ->where('accounts.0.weeks.0.limitReached', true)
            ->where('accounts.0.weeks.0.waitMinutes', 120)
            // 90% is left at 40% a day, so it runs out in 2.25 days.
            ->where('accounts.0.pace.runsOutAt', $this->now->addDays(2)->addHours(6)->subMinutes(2)->toIso8601String()));
});

it('projects the week from its pace', function (): void {
    $account = ClaudeAccount::factory()->system()->create();
    // 3.5 days into the week at 70%: 140% projected, so it runs out after 5 days.
    usageSample($account, 'seven_day', 0.7, $this->now, $this->now->addDays(3)->addHours(12));

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.pace.runsOutAt', $this->now->addDay()->addHours(12)->subMinutes(2)->toIso8601String())
            ->where('accounts.0.pace.endPercent', null));

    ClaudeAccountUsageSample::query()->delete();
    usageSample($account, 'seven_day', 0.4, $this->now, $this->now->addDays(3)->addHours(12));

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.pace.runsOutAt', null)
            ->where('accounts.0.pace.endPercent', 80));
});

it('counts the threads that wait on a shared account', function (): void {
    $account = ClaudeAccount::factory()->system()->create();
    Thread::factory()->count(2)->create(['claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);
    Thread::factory()->create(['claude_account_id' => $account->id]);

    $this->get(route('usage'))->assertInertia(fn (Assert $page) => $page->where('accounts.0.blockedThreads', 2));
});

it('reports how long the history has been recorded', function (): void {
    $account = ClaudeAccount::factory()->system()->create();
    usageSample($account, 'seven_day', 0.2, $this->now->subDays(12), $this->now->addDay());
    usageSample($account, 'seven_day', 0.4, $this->now->subDays(1), $this->now->addDay());

    $this->get(route('usage'))->assertInertia(fn (Assert $page) => $page
        ->where('firstSampleAt', $this->now->subDays(12)->toIso8601String())
        ->where('historyDays', 35));
});

it('shows the Fable limit of an account that reports one', function (): void {
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    usageSample($account, 'seven_day', 0.22, $this->now->subMinutes(10), $this->now->addDay());
    usageSample($account, 'fable', 0.64, $this->now->subMinutes(10), $this->now->addDays(2));

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.current.fable.percent', 64)
            ->where('accounts.0.current.sevenDay.percent', 22));
});

it('offers a shared account at its limit for cover until its reset, with the own usable accounts to cover it', function (): void {
    $shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak']);
    usageSample($shared, 'five_hour', 1.02, $this->now->subMinutes(2), $this->now->addHours(3), 'rejected');
    $work = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Work']);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Old'])->markExpired();

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.coverUntil', $this->now->addHours(3)->toIso8601String())
            ->where('accounts.0.cover', null)
            ->where('coverAccountIds', [$work->id]));
});

it('shows who covers a shared account and until when, on both accounts', function (): void {
    $work = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Work']);
    ClaudeAccount::factory()->system()->create(['name' => 'Yak', 'covered_by_account_id' => $work->id, 'covered_until' => $this->now->addHours(3)]);

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.0.cover.accountName', 'Work')
            ->where('accounts.0.cover.ownerName', $this->user->name)
            ->where('accounts.0.cover.isMine', true)
            ->where('accounts.0.cover.canStop', true)
            ->where('accounts.0.coverUntil', null)
            ->where('accounts.1.covering.0.sharedName', 'Yak')
            ->where('accounts.1.covering.0.until', $this->now->addHours(3)->toIso8601String()));
});

it('shows no cover once it has ended', function (): void {
    $work = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    ClaudeAccount::factory()->system()->create(['covered_by_account_id' => $work->id, 'covered_until' => $this->now->subMinute()]);

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page->where('accounts.0.cover', null)->where('accounts.1.covering', []));
});
