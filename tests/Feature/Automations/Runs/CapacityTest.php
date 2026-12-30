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
use App\Services\Automations\AutomationRunner;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\WaitingPlace;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/Helpers.php';

function runsAreaWaitingTurn(ClaudeAccount $account, string $source, ?string $messageSource = null): TaskRun
{
    $turn = TaskRun::factory()->create(['source' => $source, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);

    if ($messageSource !== null) {
        ThreadTurnMessage::query()->create(['task_run_id' => $turn->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'source' => $messageSource, 'text' => 'Look again.']);
    }

    return $turn;
}

function runsAreaAwake(?ThreadSource $source = ThreadSource::Automation): Thread
{
    return Thread::factory()->create([...($source === null ? [] : ['source' => $source]), 'sandbox_container' => 'c-' . Str::random(6), 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now()]);
}

beforeEach(function (): void {
    $this->fresh = function (): void {
        Queue::fake();
        Mail::fake();
        config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 8, 'yak.threads.awake_cap_automation' => 3, 'yak.threads.memory_floor_gb' => 0]);
        $this->account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
        $this->queue = app(AccountConcurrency::class);
        $this->capacity = app(SandboxCapacity::class);
    };
});

it('lets a person go before automations for a turn of an account', function (): void {
    runsAreaTogether($this, [
        'lets a person turn take the free slot ahead of an older waiting automation turn' => function (): void {
            $automation = runsAreaWaitingTurn($this->account, 'automation');
            $person = TaskRun::factory()->create(['source' => 'slack']);

            expect($this->queue->acquire($this->account, $person))->toBeTrue()
                ->and($person->fresh()->account_slot_held_at)->not->toBeNull()
                ->and($automation->fresh()->account_slot_held_at)->toBeNull();
        },
        'holds an automation turn while a person turn waits, also a younger one' => function (): void {
            $automation = TaskRun::factory()->create(['source' => 'automation']);
            $person = runsAreaWaitingTurn($this->account, 'slack');

            expect($this->queue->acquire($this->account, $automation))->toBeFalse()
                ->and($automation->fresh()->turn_state)->toBe(TurnState::WaitingForAccount)
                ->and([$this->queue->position($person), $this->queue->position($automation->fresh())])->toBe([1, 2]);
        },
        'gives an automation turn the slot when no person waits' => function (): void {
            expect($this->queue->acquire($this->account, TaskRun::factory()->create(['source' => 'automation'])))->toBeTrue();
        },
        'keeps people and automations each in their own order' => function (): void {
            $automations = [runsAreaWaitingTurn($this->account, 'automation'), runsAreaWaitingTurn($this->account, 'automation')];
            $people = [runsAreaWaitingTurn($this->account, 'slack'), runsAreaWaitingTurn($this->account, 'dashboard')];

            expect(array_map($this->queue->position(...), [...$people, ...$automations]))->toBe([1, 2, 3, 4])
                ->and($this->queue->acquire($this->account, $automations[1]))->toBeFalse()
                ->and($this->queue->acquire($this->account, $people[1]))->toBeFalse()
                ->and($this->queue->acquire($this->account, $people[0]))->toBeTrue();
        },
        'counts a turn in an automation thread as a person turn only when a person wrote it' => [function (string $messageSource, bool $isAutomation): void {
            $older = runsAreaWaitingTurn($this->account, 'automation');
            $turn = runsAreaWaitingTurn($this->account, 'automation', $messageSource);

            expect($this->queue->position($turn->fresh()))->toBe($isAutomation ? 2 : 1)
                ->and($this->queue->position($older->fresh()))->toBe($isAutomation ? 1 : 2)
                ->and(TurnRequester::isAutomationTurn($turn->fresh()))->toBe($isAutomation);
        }, [
            'a reply' => ['thread', false],
            'text of Yak' => ['system', true],
        ]],
        'runs a team automation on a shared account and never on the account of a person' => function (): void {
            $person = User::factory()->create();
            ClaudeAccount::factory()->default()->create(['owner_user_id' => $person->id]);
            $shared = ClaudeAccount::factory()->system()->create();
            $automation = Automation::factory()->create(['is_private' => false, 'created_by_user_id' => $person->id, 'claude_account_id' => $shared->id]);

            expect($automation->resolveAccount(app(ClaudeAccountResolver::class), $person)->account?->id)->toBe($shared->id);

            $automation->forceFill(['claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $person->id])->id])->save();

            expect($automation->resolveAccount(app(ClaudeAccountResolver::class), $person)->account)->not->toBeNull()->owner_user_id->toBeNull();
        },
    ]);
});

it('keeps automation work within its share of sandbox places', function (): void {
    runsAreaTogether($this, [
        'stops automation work at its share and leaves the rest to people' => function (): void {
            runsAreaAwake();
            runsAreaAwake();
            $third = Thread::factory()->stopped()->create(['source' => ThreadSource::Automation]);

            expect($this->capacity->needsEviction($third))->toBeNull();

            runsAreaAwake();

            expect($this->capacity->needsEviction($third))->toBe(EvictionReason::AutomationShare)
                ->and($this->capacity->needsEviction(Thread::factory()->stopped()->create()))->toBeNull();
        },
        'counts a thread of an automation run and its sub-threads as automation work' => function (): void {
            config(['yak.threads.awake_cap_automation' => 2]);
            $root = runsAreaAwake();
            runsAreaAwake(source: null)->forceFill(['automation_run_id' => AutomationRun::factory()->create()->id])->save();
            $child = Thread::factory()->stopped()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);

            expect($this->capacity->automationAwakeCount())->toBe(2)
                ->and($this->capacity->needsEviction($child))->toBe(EvictionReason::AutomationShare);
        },
        'stops only an automation sandbox to make room in the automation share' => function (): void {
            config(['yak.threads.awake_cap_automation' => 1, 'yak.threads.eviction_grace_minutes' => 10]);
            Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);
            $automation = Thread::factory()->paused()->create(['source' => ThreadSource::Automation, 'last_activity_at' => now()->subMinutes(30)]);
            $waiting = Thread::factory()->stopped()->create(['source' => ThreadSource::Automation]);

            expect($this->capacity->needsEviction($waiting))->toBe(EvictionReason::AutomationShare)
                ->and($this->capacity->evictionCandidate($waiting, EvictionReason::AutomationShare)?->id)->toBe($automation->id);
        },
        'scales the share down when the host has few places' => function (): void {
            $shares = array_map(function (int $places): int {
                config(['yak.threads.awake_cap' => $places]);

                return $this->capacity->automationAwakeCap();
            }, [8, 4, 3, 2, 1]);

            expect($shares)->toBe([3, 3, 2, 1, 1]);
        },
        'puts automation threads last in the line for a place' => function (): void {
            $owner = User::factory()->create();
            $waiting = fn (array $attributes): int => Thread::factory()->stopped()->create(['owner_user_id' => $owner->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'last_activity_at' => now(), ...$attributes])->id;
            $automation = $waiting(['source' => ThreadSource::Automation, 'blocked_at' => now()->subHour()]);
            $person = $waiting(['blocked_at' => now()->subMinute()]);
            $priority = $waiting(['source' => ThreadSource::Automation, 'blocked_at' => now()->subMinute(), 'waiting_priority_at' => now()]);

            expect(app(WaitingPlace::class)->line()->pluck('id')->all())->toBe([$priority, $person, $automation]);
        },
        'lists every Yak tool as allowed or hidden in a public repository, and none as both' => function (): void {
            $names = array_map(fn (string $class): string => app($class)->name(), YakToolCatalog::all());

            expect(array_values(array_diff($names, PublicRepoToolRouter::ALLOWED_TOOLS, PublicRepoToolRouter::HIDDEN_TOOLS)))->toBe([])
                ->and(array_intersect(PublicRepoToolRouter::ALLOWED_TOOLS, PublicRepoToolRouter::HIDDEN_TOOLS))->toBe([])
                ->and($names)->toContain('start_thread', 'suggest_change', 'record_reading', 'schedule_follow_up', 'automation_inventory');
        },
        'refuses a check run in a public repository, and not in a private one' => [function (string $slug, bool $isRefused): void {
            Repository::factory()->create(['slug' => 'acme/private']);
            Repository::factory()->public()->create(['slug' => 'acme/open']);
            $connection = Connection::factory()->create(['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
            $automation = Automation::factory()->active()->check()->create([
                'created_by_user_id' => User::factory()->create()->id,
                'repository' => $slug,
                'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
                'check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
            ]);

            $run = app(AutomationRunner::class)->startFor($automation->fresh(), AutomationRunReason::Check, repository: $slug, incidentKey: 'check', reading: 150.0, checkText: 'Too high.')[0];

            expect($run->state)->toBe($isRefused ? AutomationRunState::Failed : AutomationRunState::Running)
                ->and($run->repository)->toBe($slug)
                ->and(str_contains((string) $run->headline, 'public repo'))->toBe($isRefused);
        }, [
            ['acme/private', false],
            ['acme/open', true],
        ]],
    ]);
});
