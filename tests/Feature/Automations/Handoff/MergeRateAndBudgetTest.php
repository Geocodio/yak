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
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->mock(AutomationNotice::class)->shouldIgnoreMissing();
    $this->automation = Automation::factory()->active()->time()->create();
    $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id]);
});

function handoffAreaPullRequest(AutomationRun $run, int $number, string $state, array $attributes = []): ThreadRepository
{
    $thread = Thread::factory()->create(['started_by_run_id' => $run->id]);

    return ThreadRepository::factory()->withPullRequest($number, $state)->create(['thread_id' => $thread->id, ...$attributes]);
}

it('pauses when 3 of its last 5 ended pull requests were closed without a merge', function (): void {
    foreach (['merged', 'closed', 'closed', 'merged', 'closed'] as $index => $ending) {
        $row = handoffAreaPullRequest($this->run, $index + 1, 'open');

        app(RecordPullRequestOutcome::class)->record($row->pull_request_url, $ending === 'merged', closedAt: now()->subDays(10 - $index));

        expect($this->automation->fresh()->is_active)->toBe($index < 4);
    }

    expect($this->automation->fresh()->paused_reason)->toBe('3 of its last 5 pull requests were closed without a merge.');
});

it('counts only the newest 5 that ended after a person turned it back on', function (array $daysAgo, bool $isActive): void {
    foreach ($daysAgo as $index => [$state, $days]) {
        handoffAreaPullRequest($this->run, $index + 1, $state, ['pull_request_closed_at' => now()->subDays($days)]);
    }
    $this->automation->forceFill(['resumed_at' => now()->subDays(20)])->save();

    app(AutomationMergeRate::class)->check($this->automation->fresh());

    expect($this->automation->fresh()->is_active)->toBe($isActive);
})->with([
    'closed before it resumed' => [[['closed', 30], ['closed', 30], ['closed', 30]], true],
    'closed after it resumed' => [[['closed', 3], ['closed', 2], ['closed', 1]], false],
    'the third is older than the newest 5' => [[['closed', 9], ['merged', 6], ['merged', 5], ['merged', 4], ['closed', 2], ['closed', 1]], true],
]);

it('does not pause for pull requests of another automation', function (): void {
    $other = AutomationRun::factory()->create();

    foreach (range(1, 3) as $number) {
        app(RecordPullRequestOutcome::class)->record(handoffAreaPullRequest($other, $number, 'open')->pull_request_url, false);
    }

    expect($this->automation->fresh()->is_active)->toBeTrue();
});

it('lets an admin, and only an admin, set the pull request budget of a repository', function (): void {
    $repository = Repository::factory()->create();
    $admin = User::factory()->admin()->create();
    $put = fn (User $by, int $budget) => $this->actingAs($by)->put(route('repos.automation-budget.update', $repository), ['automation_pr_budget' => $budget]);

    $put(User::factory()->create(), 2)->assertForbidden();
    $put($admin, 51)->assertSessionHasErrors('automation_pr_budget');
    $put($admin, -1)->assertSessionHasErrors('automation_pr_budget');
    $put($admin, 50)->assertSessionHas('success', 'Automations may have 50 pull requests open here.');
    $put($admin, 0)->assertRedirect()->assertSessionHas('success', 'Automations may not open pull requests here.');

    expect($repository->fresh()->automation_pr_budget)->toBe(0);
});

it('counts open pull requests and unfinished fixes against the budget, whoever is signed in', function (): void {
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
});
