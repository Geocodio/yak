<?php

use App\Enums\UsageWindow;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Services\ClaudeAccounts\UsageReadings;
use Carbon\CarbonImmutable;

function rateLimitLine(array $windows, string $status = 'allowed'): array
{
    return ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => $status, 'resetsAt' => 1794297000, 'unifiedWindows' => $windows]];
}

beforeEach(function (): void {
    $this->account = ClaudeAccount::factory()->system()->create();
    $this->at = CarbonImmutable::parse('2026-12-15 14:52:30');
    $this->travelTo($this->at);
});

it('keeps both windows of a reading', function (): void {
    $line = rateLimitLine([
        'five_hour' => ['utilization' => 0.16, 'resetsAt' => 1794297000, 'status' => 'allowed'],
        'seven_day' => ['utilization' => 0.14, 'resetsAt' => 1794448800, 'status' => 'allowed_warning'],
    ]);

    app(UsageReadings::class)->record($this->account, $line, $this->at);

    $samples = ClaudeAccountUsageSample::query()->orderBy('window')->get();
    expect($samples)->toHaveCount(2)
        ->and($samples[0]->window)->toBe(UsageWindow::FiveHour)
        ->and($samples[0]->utilisation)->toBe(0.16)
        ->and($samples[0]->bucket_at->toDateTimeString())->toBe('2026-12-15 14:50:00')
        ->and($samples[0]->recorded_at->toDateTimeString())->toBe('2026-12-15 14:52:30')
        ->and($samples[0]->resets_at->getTimestamp())->toBe(1794297000)
        ->and($samples[1]->status)->toBe('allowed_warning');
});

it('keeps only the weekly window of a plan without a 5-hour limit', function (): void {
    app(UsageReadings::class)->record($this->account->id, rateLimitLine(['seven_day' => ['utilization' => 0.09, 'resetsAt' => 1794571200, 'status' => 'allowed']]), $this->at);

    expect(ClaudeAccountUsageSample::query()->pluck('window')->all())->toBe([UsageWindow::SevenDay]);
});

it('ignores lines without readings and malformed readings', function (array $line): void {
    app(UsageReadings::class)->record($this->account, $line, $this->at);

    expect(ClaudeAccountUsageSample::query()->count())->toBe(0);
})->with([
    'another event' => [['type' => 'assistant']],
    'no windows' => [['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'allowed']]],
    'windows is a string' => [['type' => 'rate_limit_event', 'rate_limit_info' => ['unifiedWindows' => 'x']]],
    'no utilization' => [rateLimitLine(['seven_day' => ['resetsAt' => 1794571200]])],
    'text utilization' => [rateLimitLine(['seven_day' => ['utilization' => 'high', 'resetsAt' => 1794571200]])],
    'no reset time' => [rateLimitLine(['seven_day' => ['utilization' => 0.5]])],
    'a 5-hour reset more than 6 hours away' => [rateLimitLine(['five_hour' => ['utilization' => 0.5, 'resetsAt' => 1797368010]])],
]);

it('updates the row of the same 5-minute bucket and adds a row for the next one', function (): void {
    $readings = app(UsageReadings::class);
    $reading = fn (float $utilisation, string $status = 'allowed'): array => rateLimitLine(['seven_day' => ['utilization' => $utilisation, 'resetsAt' => 1794571200, 'status' => $status]]);

    $readings->record($this->account, $reading(0.5), $this->at);
    $readings->record($this->account, $reading(0.6, 'rejected'), $this->at->addMinutes(2));

    expect(ClaudeAccountUsageSample::query()->count())->toBe(1);
    $sample = ClaudeAccountUsageSample::query()->first();
    expect($sample->utilisation)->toBe(0.6)->and($sample->status)->toBe('rejected')->and($sample->recorded_at->toDateTimeString())->toBe('2026-12-15 14:54:30');

    $readings->record($this->account, $reading(0.7), $this->at->addMinutes(6));

    expect(ClaudeAccountUsageSample::query()->count())->toBe(2);
});

it('prunes samples older than a year', function (): void {
    ClaudeAccountUsageSample::factory()->for($this->account)->at(now()->subDays(366))->create();
    $kept = ClaudeAccountUsageSample::factory()->for($this->account)->at(now()->subDays(364))->create();

    (new ClaudeAccountUsageSample)->pruneAll();

    expect(ClaudeAccountUsageSample::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('learns the Fable scope from a run on Fable and keeps its reading', function (): void {
    $line = ['type' => 'rate_limit_event', 'rate_limit_info' => [
        'unifiedWindows' => ['seven_day' => ['utilization' => 0.54, 'resetsAt' => 1797472800, 'status' => 'allowed']],
        'usageScopes' => ['claimed' => ['usage_scope' => '264d05e766ec', 'utilization' => 0.41, 'resets_at' => 1797472800, 'at_limit' => false], 'others' => []],
    ]];

    app(UsageReadings::class)->record($this->account, $line, $this->at, 'claude-fable-5-2');

    $fable = ClaudeAccountUsageSample::query()->where('window', UsageWindow::Fable)->sole();
    expect($this->account->fresh()->fable_usage_scope)->toBe('264d05e766ec')
        ->and($fable->utilisation)->toBe(0.41)
        ->and($fable->status)->toBe('allowed')
        ->and($fable->resets_at->getTimestamp())->toBe(1797472800);
});

it('reads the Fable scope from a run on another model once the account knows it, and at its limit', function (): void {
    $this->account->forceFill(['fable_usage_scope' => '264d05e766ec'])->save();
    $line = ['type' => 'rate_limit_event', 'rate_limit_info' => [
        'unifiedWindows' => [],
        'usageScopes' => ['others' => ['264d05e766ec' => ['utilization' => 1.02, 'resets_at' => 1797472800, 'at_limit' => true]]],
    ]];

    app(UsageReadings::class)->record($this->account, $line, $this->at, 'opus');

    $fable = ClaudeAccountUsageSample::query()->where('window', UsageWindow::Fable)->sole();
    expect($fable->utilisation)->toBe(1.02)->and($fable->status)->toBe('rejected');
});

it('does not take a claimed scope for Fable when the run is not on Fable', function (): void {
    $line = ['type' => 'rate_limit_event', 'rate_limit_info' => [
        'usageScopes' => ['claimed' => ['usage_scope' => 'abc', 'utilization' => 0.2, 'resets_at' => 1797472800, 'at_limit' => false], 'others' => []],
    ]];

    app(UsageReadings::class)->record($this->account, $line, $this->at, 'opus');

    expect($this->account->fresh()->fable_usage_scope)->toBeNull()
        ->and(ClaudeAccountUsageSample::query()->count())->toBe(0);
});
