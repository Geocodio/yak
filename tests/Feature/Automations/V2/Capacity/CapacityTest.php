<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\EvictionReason;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Mcp\YakToolCatalog;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Automations\AutomationCost;
use App\Services\Automations\AutomationRunner;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\WaitingPlace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function awakeAutomationThread(): Thread
{
    return Thread::factory()->create(['source' => ThreadSource::Automation, 'sandbox_container' => 'c-' . Str::random(6), 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now()]);
}

function awakePersonThread(): Thread
{
    return Thread::factory()->create(['sandbox_container' => 'c-' . Str::random(6), 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now()]);
}

function capacityWaitingTurn(ClaudeAccount $account, string $source): TaskRun
{
    return TaskRun::factory()->create(['source' => $source, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);
}

describe('account turns', function () {
    it('lets a person turn take a free slot ahead of older waiting automation turns', function () {
        $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
        $automationTurn = capacityWaitingTurn($account, 'automation');
        $personTurn = TaskRun::factory()->create(['source' => 'slack']);

        expect(app(AccountConcurrency::class)->acquire($account, $personTurn))->toBeTrue()
            ->and($personTurn->fresh()->account_slot_held_at)->not->toBeNull()
            ->and($automationTurn->fresh()->account_slot_held_at)->toBeNull();
    });

    it('holds an automation turn while any person turn waits, also a younger one', function () {
        $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
        $automationTurn = TaskRun::factory()->create(['source' => 'automation']);
        $personTurn = capacityWaitingTurn($account, 'slack');

        expect(app(AccountConcurrency::class)->acquire($account, $automationTurn))->toBeFalse()
            ->and($automationTurn->fresh()->turn_state)->toBe(TurnState::WaitingForAccount)
            ->and(app(AccountConcurrency::class)->position($automationTurn->fresh()))->toBe(2)
            ->and(app(AccountConcurrency::class)->position($personTurn))->toBe(1);
    });

    it('keeps automation turns in order among themselves and people in order among themselves', function () {
        $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
        $firstAutomation = capacityWaitingTurn($account, 'automation');
        $secondAutomation = capacityWaitingTurn($account, 'automation');
        $firstPerson = capacityWaitingTurn($account, 'slack');
        $secondPerson = capacityWaitingTurn($account, 'dashboard');
        $queue = app(AccountConcurrency::class);

        expect([$queue->position($firstPerson), $queue->position($secondPerson), $queue->position($firstAutomation), $queue->position($secondAutomation)])->toBe([1, 2, 3, 4])
            ->and($queue->acquire($account, $secondAutomation))->toBeFalse()
            ->and($queue->acquire($account, $secondPerson))->toBeFalse()
            ->and($queue->acquire($account, $firstPerson))->toBeTrue();
    });

    it('treats a person\'s reply in a thread an automation started as a person\'s turn', function () {
        $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
        $automationTurn = capacityWaitingTurn($account, 'automation');
        $reply = capacityWaitingTurn($account, 'automation');
        ThreadTurnMessage::query()->create(['task_run_id' => $reply->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'source' => 'thread', 'text' => 'What did you find?']);

        expect(app(AccountConcurrency::class)->position($reply->fresh()))->toBe(1)
            ->and(app(AccountConcurrency::class)->position($automationTurn->fresh()))->toBe(2);
    });

    it('keeps a turn Yak wrote itself in a thread an automation started among the automation turns', function () {
        $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
        $older = capacityWaitingTurn($account, 'automation');
        $followUp = capacityWaitingTurn($account, 'automation');
        ThreadTurnMessage::query()->create(['task_run_id' => $followUp->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'source' => 'system', 'text' => 'CI failed, look again.']);
        $person = capacityWaitingTurn($account, 'slack');

        expect(app(AccountConcurrency::class)->position($followUp->fresh()))->toBe(3)
            ->and(app(AccountConcurrency::class)->position($older->fresh()))->toBe(2)
            ->and(app(AccountConcurrency::class)->position($person->fresh()))->toBe(1)
            ->and(TurnRequester::isAutomationTurn($followUp->fresh()))->toBeTrue();
    });

    it('gives an automation turn the slot when no person waits', function () {
        $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);

        expect(app(AccountConcurrency::class)->acquire($account, TaskRun::factory()->create(['source' => 'automation'])))->toBeTrue();
    });
});

describe('sandbox places', function () {
    beforeEach(function () {
        config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 8, 'yak.threads.awake_cap_automation' => 3, 'yak.threads.memory_floor_gb' => 0]);
    });

    it('stops automation work at its share and leaves the rest of the places to people', function () {
        awakeAutomationThread();
        awakeAutomationThread();
        $third = Thread::factory()->stopped()->create(['source' => ThreadSource::Automation]);

        expect(app(SandboxCapacity::class)->needsEviction($third))->toBeNull();

        awakeAutomationThread();

        expect(app(SandboxCapacity::class)->needsEviction($third))->toBe(EvictionReason::AutomationShare)
            ->and(app(SandboxCapacity::class)->needsEviction(Thread::factory()->stopped()->create()))->toBeNull();
    });

    it('counts a thread started by an automation run as automation work', function () {
        $root = awakeAutomationThread();
        awakePersonThread()->forceFill(['automation_run_id' => AutomationRun::factory()->create()->id])->save();
        $child = Thread::factory()->stopped()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
        config(['yak.threads.awake_cap_automation' => 2]);

        expect(app(SandboxCapacity::class)->automationAwakeCount())->toBe(2)
            ->and(app(SandboxCapacity::class)->needsEviction($child->refresh()))->toBe(EvictionReason::AutomationShare);
    });

    it('only stops a paused automation sandbox to make room for automation work', function () {
        config(['yak.threads.awake_cap_automation' => 1, 'yak.threads.eviction_grace_minutes' => 10]);
        $person = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);
        $automation = Thread::factory()->paused()->create(['source' => ThreadSource::Automation, 'last_activity_at' => now()->subMinutes(30)]);
        $waiting = Thread::factory()->stopped()->create(['source' => ThreadSource::Automation]);

        expect(app(SandboxCapacity::class)->needsEviction($waiting))->toBe(EvictionReason::AutomationShare)
            ->and(app(SandboxCapacity::class)->evictionCandidate($waiting, EvictionReason::AutomationShare)?->id)->toBe($automation->id)
            ->and($person->id)->not->toBe($automation->id);
    });

    it('scales the share down when the host has few places', function (int $awakeCap, int $expected) {
        config(['yak.threads.awake_cap' => $awakeCap]);

        expect(app(SandboxCapacity::class)->automationAwakeCap())->toBe($expected);
    })->with([[8, 3], [4, 3], [3, 2], [2, 1], [1, 1]]);

    it('puts automation threads last in the line for a place', function () {
        $owner = User::factory()->create();
        $waiting = fn (array $attributes) => Thread::factory()->stopped()->create(['owner_user_id' => $owner->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'last_activity_at' => now(), ...$attributes]);
        $automationEarly = $waiting(['source' => ThreadSource::Automation, 'blocked_at' => now()->subHour()]);
        $person = $waiting(['blocked_at' => now()->subMinute()]);
        $priority = $waiting(['source' => ThreadSource::Automation, 'blocked_at' => now()->subMinute(), 'waiting_priority_at' => now()]);

        expect(app(WaitingPlace::class)->line()->pluck('id')->all())->toBe([$priority->id, $person->id, $automationEarly->id]);
    });
});

describe('cost', function () {
    it('adds the turns of a run and of the threads it started, and nothing of other runs', function () {
        $run = AutomationRun::factory()->create();
        $other = AutomationRun::factory()->create();
        $thread = Thread::factory()->create(['automation_run_id' => $run->id]);
        TaskRun::factory()->create(['automation_run_id' => $run->id, 'thread_id' => $thread->id, 'cost_usd' => 0, 'recorded_cost_usd' => 1.25]);
        TaskRun::factory()->create(['automation_run_id' => null, 'thread_id' => $thread->id, 'cost_usd' => 0.5, 'recorded_cost_usd' => 0]);
        TaskRun::factory()->create(['automation_run_id' => $other->id, 'thread_id' => $thread->id, 'cost_usd' => 0, 'recorded_cost_usd' => 9]);
        TaskRun::factory()->create(['automation_run_id' => $other->id, 'cost_usd' => 0, 'recorded_cost_usd' => 4]);

        expect(app(AutomationCost::class)->forRun($run))->toBe(1.75)
            ->and(app(AutomationCost::class)->forRun($other))->toBe(13.0)
            ->and(app(AutomationCost::class)->forRun(AutomationRun::factory()->create()))->toBeNull();
    });

    it('rolls a month up per automation', function () {
        $automation = Automation::factory()->create();
        $runs = AutomationRun::factory()->count(2)->create(['automation_id' => $automation->id]);
        TaskRun::factory()->create(['automation_run_id' => $runs[0]->id, 'cost_usd' => 0, 'recorded_cost_usd' => 2, 'created_at' => '2026-11-30 23:00:00']);
        TaskRun::factory()->create(['automation_run_id' => $runs[0]->id, 'cost_usd' => 0, 'recorded_cost_usd' => 1, 'created_at' => '2026-12-02 10:00:00']);
        TaskRun::factory()->create(['automation_run_id' => $runs[1]->id, 'cost_usd' => 0.5, 'recorded_cost_usd' => 0, 'created_at' => '2026-12-31 23:30:00']);
        TaskRun::factory()->create(['automation_run_id' => AutomationRun::factory()->create()->id, 'cost_usd' => 0, 'recorded_cost_usd' => 50, 'created_at' => '2026-12-05 10:00:00']);
        $cost = app(AutomationCost::class);

        expect($cost->forMonth($automation, CarbonImmutable::parse('2026-12-15')))->toBe(1.5)
            ->and($cost->forMonth($automation, CarbonImmutable::parse('2026-11-01')))->toBe(2.0)
            ->and($cost->forMonth($automation, CarbonImmutable::parse('2026-10-01')))->toBeNull();
    });

    it('shows cost to the person it acts for and to admins only', function () {
        $owner = User::factory()->create();
        $automation = Automation::factory()->create(['created_by_user_id' => $owner->id]);
        $cost = app(AutomationCost::class);

        expect($cost->visibleTo($owner, $automation))->toBeTrue()
            ->and($cost->visibleTo(User::factory()->admin()->create(), $automation))->toBeTrue()
            ->and($cost->visibleTo(User::factory()->create(), $automation))->toBeFalse();
    });
});

describe('public repositories', function () {
    it('lists every Yak tool as allowed or hidden, and none as both', function () {
        $names = array_map(fn (string $class): string => app($class)->name(), YakToolCatalog::all());
        $listed = [...PublicRepoToolRouter::ALLOWED_TOOLS, ...PublicRepoToolRouter::HIDDEN_TOOLS];

        expect(array_values(array_diff($names, $listed)))->toBe([])
            ->and(array_intersect(PublicRepoToolRouter::ALLOWED_TOOLS, PublicRepoToolRouter::HIDDEN_TOOLS))->toBe([])
            ->and($names)->toContain('start_thread', 'suggest_change', 'record_reading', 'schedule_follow_up', 'automation_inventory');
    });

    it('refuses a check run for each repository on its own', function () {
        Queue::fake();
        $creator = User::factory()->create();
        Repository::factory()->create(['slug' => 'acme/private']);
        Repository::factory()->public()->create(['slug' => 'acme/open']);
        $connection = Connection::factory()->create(['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
        $automation = Automation::factory()->active()->check()->create([
            'created_by_user_id' => $creator->id,
            'repository' => 'acme/private',
            'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
            'daily_limit' => 48,
            'check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
        ]);
        $runner = app(AutomationRunner::class);
        $automation = $automation->fresh();

        $privateRun = $runner->startFor($automation, AutomationRunReason::Check, repository: 'acme/private', incidentKey: 'check', reading: 150.0, checkText: 'Too high.')[0];
        $privateRun->forceFill(['state' => AutomationRunState::Result, 'finished_at' => now()])->save();
        $openRun = $runner->startFor($automation, AutomationRunReason::Check, repository: 'acme/open', incidentKey: 'check', reading: 150.0, checkText: 'Too high.')[0];

        expect($privateRun->state)->not->toBe(AutomationRunState::Failed)
            ->and($openRun->state)->toBe(AutomationRunState::Failed)
            ->and($openRun->headline)->toContain('public repo')
            ->and($openRun->repository)->toBe('acme/open');
    });
});

describe('account of a team automation', function () {
    it('runs on a shared account and never on the account of a person', function () {
        $person = User::factory()->create();
        ClaudeAccount::factory()->default()->create(['owner_user_id' => $person->id]);
        $shared = ClaudeAccount::factory()->system()->create();
        $automation = Automation::factory()->create(['is_private' => false, 'created_by_user_id' => $person->id, 'repository' => 'acme/widgets', 'claude_account_id' => $shared->id]);

        $resolved = $automation->resolveAccount(app(ClaudeAccountResolver::class), $person);

        expect($resolved->account?->id)->toBe($shared->id);

        $automation->forceFill(['claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $person->id])->id])->save();

        expect($automation->resolveAccount(app(ClaudeAccountResolver::class), $person)->account?->isSystem())->not->toBeFalse();
    });
});
