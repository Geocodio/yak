<?php

use App\Jobs\Middleware\EnsureDailyBudget;
use App\Models\DailyCost;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

/** @return array<string, array{float, int}> the date => the total and the number of tasks */
function tasksG5Costs(): array
{
    return DailyCost::query()->orderBy('date')->get()
        ->mapWithKeys(fn (DailyCost $day): array => [$day->date->toDateString() => [(float) $day->total_usd, $day->task_count]])
        ->all();
}

it('adds each run to the day, and counts only new tasks', function () {
    $today = now()->toDateString();

    DailyCost::accumulate(0.5, newTask: false);
    expect(tasksG5Costs())->toBe([$today => [0.5, 0]]);

    DailyCost::accumulate(1.25);
    DailyCost::accumulate(0.75);
    DailyCost::accumulate(0.25, newTask: false);
    expect(tasksG5Costs())->toBe([$today => [2.75, 2]]);

    $this->travel(1)->days();
    DailyCost::accumulate(2.5);

    expect(tasksG5Costs())->toBe([$today => [2.75, 2], now()->toDateString() => [2.5, 1]]);
});

it('runs a job only while the spend of today is under the budget', function (?float $spent, bool $runs) {
    config()->set('yak.daily_budget_usd', 50.00);
    DailyCost::factory()->create(['date' => now()->subDay()->toDateString(), 'total_usd' => 500]);
    if ($spent !== null) {
        DailyCost::factory()->create(['date' => now()->toDateString(), 'total_usd' => $spent]);
    }
    $job = new class
    {
        public ?string $failure = null;

        public function fail(Throwable $e): void
        {
            $this->failure = $e->getMessage();
        }
    };
    $called = false;

    (new EnsureDailyBudget)->handle($job, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBe($runs)
        ->and($job->failure)->toBe($runs ? null : sprintf('Daily budget of $50.00 exceeded (spent $%.2f today)', $spent));
})->with([
    'nothing spent' => [null, true],
    'under' => [49.99, true],
    'exactly the budget' => [50.0, false],
    'over' => [55.0, false],
]);

it('adds the cost of a finished turn to the day', function () {
    Queue::fake();
    fakeAfterTurnCollaborators();
    [, $run] = endedTurn();
    $run->update(['recorded_cost_usd' => 3.25]);

    runFinisher($run);

    expect(tasksG5Costs())->toBe([now()->toDateString() => [3.25, 1]]);
});
