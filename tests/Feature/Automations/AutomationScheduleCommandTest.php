<?php

use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => User::factory()->create()->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'schedule' => ['every' => 'hour', 'at' => '00:00'],
    ]);
});

it('the next time is saved before the run starts', function () {
    $this->automation->update(['next_run_at' => now()->subMinutes(5)]);
    $seen = null;
    Automation::saved(function (Automation $automation) use (&$seen): void {
        $seen ??= $automation->runs()->count();
    });

    $this->artisan('yak:run-automations')->assertSuccessful();

    expect($seen)->toBe(0)->and($this->automation->runs()->count())->toBe(1);
});

it('a missed time runs once', function () {
    $this->automation->update(['next_run_at' => now()->subDays(3)]);

    $this->artisan('yak:run-automations')->assertSuccessful();
    $this->artisan('yak:run-automations')->assertSuccessful();

    expect($this->automation->runs()->where('state', '!=', AutomationRunState::Skipped)->count())->toBe(1)
        ->and($this->automation->refresh()->next_run_at->isFuture())->toBeTrue();
});

it('leaves an automation that is off or not due alone', function () {
    $this->automation->update(['next_run_at' => now()->addHour()]);
    $off = Automation::factory()->time()->create(['next_run_at' => now()->subHour(), 'is_active' => false]);

    $this->artisan('yak:run-automations')->assertSuccessful();

    expect($this->automation->runs()->count())->toBe(0)->and($off->runs()->count())->toBe(0);
});
