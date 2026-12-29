<?php

use App\Enums\AutomationEffectKind;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationCost;
use App\Services\Automations\AutomationLedger;
use Carbon\CarbonImmutable;

require_once __DIR__ . '/Helpers.php';

it('records effects in the ledger and adds up what runs cost', function (): void {
    runsAreaTogether($this, [
        'records an effect of a run in the ledger' => function (): void {
            $run = AutomationRun::factory()->create();

            $effect = app(AutomationLedger::class)->record($run, AutomationEffectKind::ThreadStarted, 'thread', 'abc12345', ['title' => 'Fix it'], true)->fresh();

            expect($effect->only(['automation_id', 'automation_run_id', 'kind', 'subject_type', 'subject_ref', 'detail', 'can_undo']))->toBe([
                'automation_id' => $run->automation_id, 'automation_run_id' => $run->id, 'kind' => AutomationEffectKind::ThreadStarted,
                'subject_type' => 'thread', 'subject_ref' => 'abc12345', 'detail' => ['title' => 'Fix it'], 'can_undo' => true,
            ])->and($run->effects()->count())->toBe(1);
        },
        'adds the turns of a run and of the threads it started, and nothing of other runs' => function (): void {
            [$run, $other, $idle] = AutomationRun::factory()->count(3)->create();
            $thread = Thread::factory()->create(['automation_run_id' => $run->id]);
            TaskRun::factory()->create(['automation_run_id' => $run->id, 'thread_id' => $thread->id, 'cost_usd' => 0, 'recorded_cost_usd' => 1.25]);
            TaskRun::factory()->create(['automation_run_id' => null, 'thread_id' => $thread->id, 'cost_usd' => 0.5, 'recorded_cost_usd' => 0]);
            TaskRun::factory()->create(['automation_run_id' => $other->id, 'thread_id' => $thread->id, 'cost_usd' => 0, 'recorded_cost_usd' => 9]);
            TaskRun::factory()->create(['automation_run_id' => $other->id, 'cost_usd' => 0, 'recorded_cost_usd' => 4]);
            $cost = app(AutomationCost::class);

            expect($cost->forRuns([$run->id, $other->id, $idle->id]))->toBe([$run->id => 1.75, $other->id => 13.0, $idle->id => null])
                ->and($cost->forRun($run))->toBe(1.75);
        },
        'rolls a month up for each automation' => function (): void {
            $automation = Automation::factory()->create();
            [$first, $second] = AutomationRun::factory()->count(2)->create(['automation_id' => $automation->id]);
            $thread = Thread::factory()->create(['automation_run_id' => $second->id]);
            $turn = fn (?int $run, float $recorded, string $at, ?int $in = null) => TaskRun::factory()->create(['automation_run_id' => $run, 'thread_id' => $in, 'cost_usd' => 0, 'recorded_cost_usd' => $recorded, 'created_at' => $at]);
            $turn($first->id, 2, '2026-11-30 23:00:00');
            $turn($first->id, 1, '2026-12-01 00:00:00');
            $turn($second->id, 0.5, '2026-12-31 23:30:00');
            $turn(null, 0.25, '2026-12-05 10:00:00', $thread->id);
            $turn(AutomationRun::factory()->create()->id, 50, '2026-12-05 10:00:00');
            $month = fn (string $day): ?float => app(AutomationCost::class)->forMonth($automation, CarbonImmutable::parse($day));

            expect([$month('2026-12-15'), $month('2026-11-01'), $month('2026-10-01')])->toBe([1.75, 2.0, null]);
        },
        'cost is for the person it acts for and admins' => function (): void {
            $owner = User::factory()->create();
            $automation = new Automation(['created_by_user_id' => $owner->id]);
            $cost = app(AutomationCost::class);

            expect([$cost->visibleTo($owner, $automation), $cost->visibleTo(User::factory()->admin()->create(), $automation), $cost->visibleTo(User::factory()->create(), $automation)])->toBe([true, true, false]);
        },
    ]);
});
