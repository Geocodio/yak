<?php

use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-17 12:00:00');
    $this->now = CarbonImmutable::now();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak']);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function usageRun(ClaudeAccount $account, TaskRunKind $kind, int $daysAgo, float $cost, array $attributes = []): TaskRun
{
    return TaskRun::factory()->create([
        'claude_account_id' => $account->id,
        'kind' => $kind,
        'started_at' => CarbonImmutable::now()->subDays($daysAgo)->subHour(),
        'cost_usd' => $cost,
        'recorded_cost_usd' => 0,
        ...$attributes,
    ]);
}

function usageDetail(ClaudeAccount $account, string $group, int $days = 14, int $limit = 10): TestResponse
{
    $version = test()->get(route('usage'), ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');

    return test()->get(route('usage', ['detail' => ['account' => $account->id, 'group' => $group, 'days' => $days, 'limit' => $limit]]), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'UsageLimits/Index',
        'X-Inertia-Partial-Data' => 'usageDetail',
    ]);
}

it('splits each visible account into the four kinds of work for every period', function (): void {
    usageRun($this->shared, TaskRunKind::ReviewDeep, 2, 4.0);
    usageRun($this->shared, TaskRunKind::ReviewDeep, 10, 3.0);
    usageRun($this->shared, TaskRunKind::Review, 1, 0.5);
    usageRun($this->shared, TaskRunKind::Setup, 20, 1.25);
    usageRun($this->shared, TaskRunKind::FollowUp, 3, 0, ['recorded_cost_usd' => 2.5]);
    usageRun($this->shared, TaskRunKind::RepositoryEvent, 40, 9.0);
    usageRun(ClaudeAccount::factory()->create(['name' => 'Someone else']), TaskRunKind::Review, 1, 7.0);

    $this->get(route('usage'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('breakdown', 3)
            ->where('breakdown.0', ['accountId' => $this->shared->id, 'days' => 7, 'groups' => [
                'deep' => ['runs' => 1, 'costUsd' => 4],
                'fast' => ['runs' => 1, 'costUsd' => 0.5],
                'thread' => ['runs' => 1, 'costUsd' => 2.5],
                'setup' => ['runs' => 0, 'costUsd' => 0],
                'ask' => ['runs' => 0, 'costUsd' => 0],
            ]])
            ->where('breakdown.1.groups.deep', ['runs' => 2, 'costUsd' => 7])
            ->where('breakdown.2.days', 35)
            ->where('breakdown.2.groups.setup', ['runs' => 1, 'costUsd' => 1.25])
            ->missing('usageDetail'));
});

it('details deep reviews by part, by model and by pull request, most usage first', function (): void {
    $big = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/api', 'pr_number' => 842, 'title' => 'Rework billing', 'thread_id' => null]);
    $small = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/api', 'pr_number' => 12, 'title' => 'Fix typo', 'thread_id' => null]);
    $tokens = fn (int $output): array => ['input' => 0, 'output' => $output, 'cache_read' => 0, 'cache_creation' => 0];

    usageRun($this->shared, TaskRunKind::ReviewDeep, 1, 10.0, [
        'yak_task_id' => $big->id,
        'model_usage' => [
            'claude-opus-5-5' => [...$tokens(100), 'cost_usd' => 6.0],
            'claude-fable-5-2' => [...$tokens(50), 'cost_usd' => 4.0],
        ],
        'part_usage' => [
            'logic' => ['claude-fable-5-2' => $tokens(50)],
            'proving' => ['claude-opus-5-5' => $tokens(75)],
            'planning' => ['claude-opus-5-5' => $tokens(25)],
        ],
    ]);
    usageRun($this->shared, TaskRunKind::ReviewDeep, 2, 2.0, ['yak_task_id' => $small->id, 'model_usage' => ['claude-opus-5-5' => [...$tokens(10), 'cost_usd' => 2.0]]]);
    usageRun($this->shared, TaskRunKind::Review, 1, 9.0, ['yak_task_id' => $big->id]);

    usageDetail($this->shared, 'deep', limit: 1)
        ->assertOk()
        ->assertJsonPath('props.usageDetail.byPart', [
            ['name' => 'Proving findings', 'costUsd' => 4.5],
            ['name' => 'Logic', 'costUsd' => 4],
            ['name' => 'Lead: planning', 'costUsd' => 1.5],
            ['name' => 'Not split', 'costUsd' => 2],
        ])
        ->assertJsonPath('props.usageDetail.byModel.0.costUsd', 8)
        ->assertJsonPath('props.usageDetail.byModel.1.costUsd', 4)
        ->assertJsonPath('props.usageDetail.itemCount', 2)
        ->assertJsonCount(1, 'props.usageDetail.items')
        ->assertJsonPath('props.usageDetail.items.0.title', 'Rework billing')
        ->assertJsonPath('props.usageDetail.items.0.detail', 'acme/api #842')
        ->assertJsonPath('props.usageDetail.items.0.costUsd', 10);
});

it('lists thread work per thread with its turns added up', function (): void {
    $thread = Thread::factory()->create(['title' => 'Flaky checkout test', 'repo' => 'acme/api']);
    usageRun($this->shared, TaskRunKind::Initial, 1, 0, ['thread_id' => $thread->id, 'recorded_cost_usd' => 1.5, 'model_usage' => ['claude-opus-5-5' => ['input' => 1, 'output' => 1, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => 1.5]]]);
    usageRun($this->shared, TaskRunKind::FollowUp, 1, 0, ['thread_id' => $thread->id, 'recorded_cost_usd' => 2.0]);

    usageDetail($this->shared, 'thread')
        ->assertJsonPath('props.usageDetail.byPart', null)
        ->assertJsonPath('props.usageDetail.byModel.1', ['name' => 'Other', 'costUsd' => 2])
        ->assertJsonPath('props.usageDetail.items.0.title', 'Flaky checkout test')
        ->assertJsonPath('props.usageDetail.items.0.detail', 'acme/api · 2 turns')
        ->assertJsonPath('props.usageDetail.items.0.costUsd', 3.5)
        ->assertJsonPath('props.usageDetail.items.0.url', route('threads.show', $thread, false));
});

it('refuses the detail of an account the person cannot see', function (): void {
    $other = ClaudeAccount::factory()->create(['name' => 'Someone else']);
    usageRun($other, TaskRunKind::Review, 1, 3.0);

    usageDetail($other, 'fast')->assertRedirect();
});

it('lists only the own questions of the person, a row per day, while the total counts everyone', function (): void {
    usageRun($this->shared, TaskRunKind::Ask, 1, 0, ['recorded_cost_usd' => 1.0, 'driver_user_id' => $this->user->id]);
    usageRun($this->shared, TaskRunKind::Ask, 1, 0, ['recorded_cost_usd' => 5.0, 'driver_user_id' => User::factory()->create()->id]);

    usageDetail($this->shared, 'ask')
        ->assertJsonPath('props.usageDetail.byModel', [['name' => 'Other', 'costUsd' => 6]])
        ->assertJsonPath('props.usageDetail.itemCount', 1)
        ->assertJsonPath('props.usageDetail.items.0.title', 'Your questions of December 16')
        ->assertJsonPath('props.usageDetail.items.0.detail', '1 question')
        ->assertJsonPath('props.usageDetail.items.0.costUsd', 1);
});
