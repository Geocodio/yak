<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\TaskMode;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationMergeRate;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationPrBudget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        $this->mock(AutomationNotice::class)->shouldIgnoreMissing();
        $this->automation = Automation::factory()->active()->time()->create();
        $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id]);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        foreach ([AutomationNotice::class] as $class) {
            app()->forgetInstance($class);
        }
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function handoffAreaPullRequest(AutomationRun $run, int $number, string $state, array $attributes = []): ThreadRepository
{
    $thread = Thread::factory()->create(['started_by_run_id' => $run->id]);

    return ThreadRepository::factory()->withPullRequest($number, $state)->create(['thread_id' => $thread->id, ...$attributes]);
}

it('pauses when too many of its own latest pull requests were closed without a merge', function (): void {
    (function (): void {
        // Three have ended already; the outcome of the fourth and the fifth arrives now.
        foreach (['merged', 'closed', 'closed'] as $index => $state) {
            handoffAreaPullRequest($this->run, $index + 1, $state, ['pull_request_closed_at' => now()->subDays(10 - $index)]);
        }

        foreach ([4 => true, 5 => false] as $number => $isStillActive) {
            $row = handoffAreaPullRequest($this->run, $number, 'open');

            app(RecordPullRequestOutcome::class)->record($row->pull_request_url, $number === 4, closedAt: now()->subDays(10 - $number));

            expect($this->automation->fresh()->is_active)->toBe($isStillActive);
        }

        expect($this->automation->fresh()->paused_reason)->toBe('3 of its last 5 pull requests were closed without a merge.');
    })->call($this);

    foreach ([
        'closed before it resumed' => [[['closed', 30], ['closed', 30], ['closed', 30]], true],
        'closed after it resumed' => [[['closed', 3], ['closed', 2], ['closed', 1]], false],
        'the third is older than the newest 5' => [[['closed', 9], ['merged', 6], ['merged', 5], ['merged', 4], ['closed', 2], ['closed', 1]], true],
    ] as $row) {
        ($this->nextScenario)();
        (function (array $daysAgo, bool $isActive): void {
            foreach ($daysAgo as $index => [$state, $days]) {
                handoffAreaPullRequest($this->run, $index + 1, $state, ['pull_request_closed_at' => now()->subDays($days)]);
            }
            $this->automation->forceFill(['resumed_at' => now()->subDays(20)])->save();

            app(AutomationMergeRate::class)->check($this->automation->fresh());

            expect($this->automation->fresh()->is_active)->toBe($isActive);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $other = AutomationRun::factory()->create();

        handoffAreaPullRequest($other, 1, 'closed', ['pull_request_closed_at' => now()]);
        handoffAreaPullRequest($other, 2, 'closed', ['pull_request_closed_at' => now()]);
        app(RecordPullRequestOutcome::class)->record(handoffAreaPullRequest($other, 3, 'open')->pull_request_url, false);

        expect($this->automation->fresh()->is_active)->toBeTrue();
    })->call($this);
});

it('lets only an admin set the pull request budget, and counts open work against it', function (): void {
    (function (): void {
        $repository = Repository::factory()->create();
        $admin = User::factory()->admin()->create();
        $put = fn (User $by, int $budget) => $this->actingAs($by)->put(route('repos.automation-budget.update', $repository), ['automation_pr_budget' => $budget]);

        $put(User::factory()->create(), 2)->assertForbidden();
        $put($admin, 51)->assertSessionHasErrors('automation_pr_budget');
        $put($admin, -1)->assertSessionHasErrors('automation_pr_budget');
        $put($admin, 50)->assertSessionHas('success', 'Automations may have 50 pull requests open here.');
        $put($admin, 0)->assertRedirect()->assertSessionHas('success', 'Automations may not open pull requests here.');

        expect($repository->fresh()->automation_pr_budget)->toBe(0);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $budget = app(AutomationPrBudget::class);
        $fix = function (array $thread = [], TaskMode $mode = TaskMode::Fix): void {
            $made = Thread::factory()->create(['repo' => 'acme/app', 'started_by_run_id' => test()->run->id, 'status' => ThreadStatus::Open, ...$thread]);
            YakTask::factory()->create(['thread_id' => $made->id, 'mode' => $mode]);
            ThreadRepository::query()->where('thread_id', $made->id)->update(['pull_request_url' => null]);
        };

        $fix(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
        $fix(['status' => ThreadStatus::Closed]);
        $fix(mode: TaskMode::Research);
        handoffAreaPullRequest($this->run, 1, 'open', ['repo' => 'acme/app']);
        handoffAreaPullRequest($this->run, 1, 'open', ['repo' => 'acme/app']);
        handoffAreaPullRequest($this->run, 2, 'merged', ['repo' => 'acme/app']);
        $this->actingAs(User::factory()->create());

        expect($budget->used('acme/app'))->toBe(2)
            ->and($budget->budget('acme/app'))->toBe(5);
    })->call($this);
});
