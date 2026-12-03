<?php

use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\User;
use App\Models\YakTask;

/**
 * @return array<string, mixed>
 */
function pipelineGraphAgent(string $name, int $run, string $state, int $steps = 24): array
{
    return [
        'id' => "tool-{$name}-{$run}", 'name' => $name, 'run' => $run, 'state' => $state, 'steps' => $steps, 'step_limit' => 50, 'tool_uses' => 3,
        'started_at' => now()->subMinutes(10)->toIso8601String(),
        'finished_at' => $state === 'running' ? null : now()->subMinutes(5)->subSeconds($steps)->toIso8601String(),
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function pipelineGraphRows(array $outcomes): array
{
    $claims = ['A webhook retry refunds the order twice.', 'Any signed-in user can download the finance export.', 'The invoice list runs one customer query per row.', 'The refund total ignores partial refunds already issued.', 'The retry loop never stops when the provider keeps timing out.'];
    $rows = [];

    foreach (array_values($outcomes) as $index => $outcome) {
        $rows[] = ['n' => $index + 1, 'severity' => $index === 0 ? 'must_fix' : 'should_fix', 'file' => 'app/Billing/RefundService.php', 'line' => 40 + $index, 'claim' => $claims[$index], 'outcome' => $outcome];
    }

    return $rows;
}

/**
 * Seeds one review run of acme/widgets #482 in the given state of the review pipeline.
 */
function seedPipelineRun(string $scenario): YakTask
{
    $isLive = in_array($scenario, ['specialists', 'proving'], true);
    $task = seedReviewRun([
        'status' => $isLive ? TaskStatus::Running : TaskStatus::Success,
        'started_at' => now()->subMinutes(20),
        'context' => json_encode(['pr_number' => 482, 'head_sha' => 'abc1234def', 'author' => 'dana-k', 'review_scope' => 'full', 'review_check_run_id' => 77, 'review_check_completed' => ! $isLive]),
    ], 482, 'acme/widgets');

    $first = ['model' => 'opus', 'started_at' => now()->subMinutes(20)->toIso8601String(), 'finished_at' => now()->subMinutes(18)->toIso8601String(), 'steps' => 27, 'cost_usd' => 1.12];
    $attributes = ['yak_task_id' => $task->id, 'repo' => 'acme/widgets', 'pr_number' => 482, 'risk_assessment' => ['event' => 'REQUEST_CHANGES', 'mode' => 'enforce', 'reasons' => []]];

    if ($scenario === 'first-only') {
        PrReview::factory()->create([...$attributes, 'risk_assessment' => ['event' => 'APPROVE', 'mode' => 'enforce', 'reasons' => []], 'pipeline' => [
            'first' => $first,
            'decision' => ['ran' => false, 'skip' => 'no_trigger', 'reasons' => [], 'changed_lines' => 38, 'large_change_lines' => 400],
            'posted_first_at' => now()->subMinutes(18)->addSeconds(3)->toIso8601String(),
        ]]);

        return $task;
    }

    $plan = [
        'should_run' => true,
        'reasons' => [['code' => 'risk', 'text' => 'the change touches billing']],
        'is_critical' => true,
        'specialists' => [
            ['name' => 'logic', 'model' => 'fable', 'runs' => 3, 'file_orders' => []],
            ['name' => 'security', 'model' => 'fable', 'runs' => 2, 'file_orders' => []],
            ['name' => 'tests', 'model' => 'sonnet', 'runs' => 1, 'file_orders' => []],
            ['name' => 'performance', 'model' => 'opus', 'runs' => 1, 'file_orders' => []],
        ],
        'optional_specialists' => [['name' => 'compatibility', 'model' => 'opus']],
        'status' => match ($scenario) {
            'finished' => 'done',
            'failed' => 'failed',
            default => 'running',
        },
        'failure' => $scenario === 'failed' ? 'The sandbox ended while the lead agent proved candidate 4.' : null,
        'fast' => ['decision' => ['event' => 'REQUEST_CHANGES']],
        'tally' => ['blocking' => 1, 'should_fix' => 2, 'questions' => 0, 'nits' => 0],
    ];
    $allDone = [
        pipelineGraphAgent('logic', 1, 'done', 38), pipelineGraphAgent('logic', 2, 'done', 41), pipelineGraphAgent('logic', 3, 'done', 46),
        pipelineGraphAgent('security', 1, 'done', 29), pipelineGraphAgent('security', 2, 'done', 44),
        pipelineGraphAgent('tests', 1, 'done', 22), pipelineGraphAgent('performance', 1, 'done', 24),
    ];
    $deep = [
        'state' => match ($scenario) {
            'finished' => 'done',
            'failed' => 'failed',
            default => 'running',
        },
        'started_at' => now()->subMinutes(17)->toIso8601String(), 'finished_at' => $isLive ? null : now()->subMinute()->toIso8601String(),
        'failure' => null, 'cost_usd' => $isLive ? 2.3 : 7.92,
        'lead' => ['model' => 'opus', 'steps' => $scenario === 'specialists' ? 9 : 58, 'step_limit' => 300],
        'agents' => $allDone,
        'merge' => ['state' => 'done', 'candidates' => 5],
        'prove' => ['state' => 'running', 'total' => 5, 'current' => null, 'candidates' => []],
    ];

    if ($scenario === 'specialists') {
        $deep['agents'] = [
            pipelineGraphAgent('logic', 1, 'done', 38), pipelineGraphAgent('logic', 2, 'done', 41), pipelineGraphAgent('logic', 3, 'running', 33),
            pipelineGraphAgent('security', 1, 'done', 29), pipelineGraphAgent('security', 2, 'running', 40),
            pipelineGraphAgent('tests', 1, 'done', 22),
        ];
        $deep['merge'] = ['state' => 'waiting', 'candidates' => null];
        $deep['prove'] = ['state' => 'waiting', 'total' => null, 'current' => null, 'candidates' => []];
    }

    if ($scenario === 'proving') {
        $deep['prove'] = ['state' => 'running', 'total' => 5, 'current' => 3, 'candidates' => pipelineGraphRows(['reproduced', 'traced', null, null, null])];
    }

    if ($scenario === 'failed') {
        $deep['agents'][4] = pipelineGraphAgent('security', 2, 'failed', 17);
        $deep['prove'] = ['state' => 'running', 'total' => 5, 'current' => 4, 'candidates' => pipelineGraphRows(['reproduced', 'reproduced', 'traced', null, null])];
    }

    $review = PrReview::factory()->create([...$attributes, 'deep_review' => $plan, 'pipeline' => [
        'first' => $first,
        'decision' => ['ran' => true, 'skip' => '', 'reasons' => ['the first review found a problem that blocks the merge', 'the change is large (612 lines)'], 'changed_lines' => 612, 'large_change_lines' => 400],
        'posted_first_at' => now()->subMinutes(18)->addSeconds(3)->toIso8601String(),
        'deep' => $deep,
    ]]);

    if ($scenario === 'finished') {
        foreach (pipelineGraphRows(['reproduced', 'reproduced', 'traced', 'refuted', 'unproven']) as $row) {
            PrReviewCandidate::factory()->create(['pr_review_id' => $review->id, 'raised_by' => ['logic#1'], 'severity' => $row['severity'], 'file_path' => $row['file'], 'line_number' => $row['line'], 'claim' => $row['claim'], 'outcome' => $row['outcome']]);
        }
    }

    return $task;
}

it('shows a finished deep review as a graph and the decision reasons on a click', function () {
    $this->actingAs(User::factory()->create());
    seedPipelineRun('finished');

    visit('/pr-reviews/for/acme/widgets/482')
        ->assertVisible('[data-testid="review-pipeline"]')
        ->assertAttribute('[data-testid="pipeline-node-prove"]', 'data-state', 'done')
        ->assertSeeIn('[data-testid="pipeline-node-prove"]', '5 of 5 proven')
        ->assertPresent('[data-testid="pipeline-node-run-logic-3"]')
        ->assertPresent('[data-testid="pipeline-node-specialist-tests"]')
        ->assertAttribute('[data-testid="pipeline-node-specialist-compatibility"]', 'data-state', 'skipped')
        ->click('[data-testid="pipeline-node-decision"]')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'A deep review runs because')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'the change is large (612 lines)')
        ->click('[data-testid="pipeline-show-all"]')
        ->assertSeeIn('[data-testid="pipeline-node-prove"]', 'Refuted')
        ->click('[data-testid="pipeline-candidate-3"]')
        ->assertAttribute('[data-testid="pipeline-candidate-3"]', 'aria-pressed', 'true')
        ->click('[data-testid="pipeline-show-all"]')
        ->assertAttribute('[data-testid="pipeline-prove-summary"]', 'aria-pressed', 'true')
        ->assertNoJavaScriptErrors();
});

it('shows a first review only run with the decision and its reasons selected', function () {
    $this->actingAs(User::factory()->create());
    seedPipelineRun('first-only');

    visit('/pr-reviews/for/acme/widgets/482')
        ->assertSeeIn('[data-testid="pipeline-node-decision"]', 'Not needed')
        ->assertAttribute('[data-testid="pipeline-node-merge"]', 'data-state', 'skipped')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'the change is small (38 lines, the limit is 400)')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'it touches no risk area')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'the first review found nothing that blocks the merge')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'the first review did not ask for a closer look')
        ->assertNoJavaScriptErrors();
});

it('keeps the selected node across a poll while specialists run', function () {
    $this->actingAs(User::factory()->create());
    seedPipelineRun('specialists');

    $page = visit('/pr-reviews/for/acme/widgets/482')
        ->assertAttribute('[data-testid="pipeline-node-run-logic-3"]', 'aria-pressed', 'true')
        ->click('[data-testid="pipeline-node-first"]')
        ->assertSeeIn('[data-testid="pipeline-detail"]', 'One agent reads the whole change');

    $page->wait(6)
        ->assertAttribute('[data-testid="pipeline-node-first"]', 'aria-pressed', 'true')
        ->assertNoJavaScriptErrors();
});

it('shows no graph for a review stored without pipeline data', function () {
    $this->actingAs(User::factory()->create());
    $task = seedReviewRun(['status' => TaskStatus::Success], 482, 'acme/widgets');
    PrReview::factory()->create(['yak_task_id' => $task->id, 'repo' => 'acme/widgets', 'pr_number' => 482, 'pipeline' => null, 'summary' => 'Looks consistent.']);

    visit('/pr-reviews/for/acme/widgets/482')
        ->assertPresent('[data-testid="review-runs"]')
        ->assertMissing('[data-testid="review-pipeline"]')
        ->assertNoJavaScriptErrors();
});

it('fits the whole graph in its card at 1440 pixels with the context panel open', function () {
    $this->actingAs(User::factory()->create());
    seedPipelineRun('finished');

    $page = visit('/pr-reviews/for/acme/widgets/482')->resize(1440, 1000)->assertVisible('[data-testid="pipeline-node-check"]');

    $width = $page->script('(() => { const scroller = document.querySelector("[data-testid=review-pipeline] [data-pipeline-scroller]"); return [scroller.scrollWidth, scroller.clientWidth]; })()');
    expect($page->script('document.querySelector("[data-testid=sidebar-panel]").getBoundingClientRect().width'))->toBeGreaterThan(0)
        ->and($width[0])->toBeLessThanOrEqual($width[1]);
    $page->assertNoJavaScriptErrors();
});

it('fits the graph in its card when the text renders wider than usual', function () {
    $this->actingAs(User::factory()->create());
    seedPipelineRun('finished');

    $page = visit('/pr-reviews/for/acme/widgets/482')->resize(1440, 1000)->assertVisible('[data-testid="pipeline-node-check"]');
    $page->script('(() => { const style = document.createElement("style"); style.textContent = "[data-testid=review-pipeline] * { letter-spacing: 0.6px !important; }"; document.head.append(style); return true; })()');

    $width = $page->wait(0.5)->script('(() => { const scroller = document.querySelector("[data-testid=review-pipeline] [data-pipeline-scroller]"); return [scroller.scrollWidth, scroller.clientWidth]; })()');
    expect($page->script('document.querySelector("[data-testid=sidebar-panel]").getBoundingClientRect().width'))->toBeGreaterThan(0)
        ->and($width[0])->toBeLessThanOrEqual($width[1]);
    $page->assertNoJavaScriptErrors();
});
