<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\PrReviewPipelineData;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\YakTask;

/**
 * @param  array<string, mixed>  $attributes
 */
function reviewsG3Task(array $attributes = [], array $context = []): YakTask
{
    return (new YakTask)->forceFill([
        'mode' => TaskMode::Review,
        'status' => TaskStatus::Success,
        'started_at' => now()->subMinutes(20),
        ...$attributes,
        'context' => json_encode(['pr_number' => 50, 'head_sha' => 'abc1234def', ...$context]),
    ]);
}

/** A review as it comes from the database, without one: the graph only reads it. */
function reviewsG3Stored(array $attributes): PrReview
{
    return (new PrReview)->forceFill(['repo' => 'acme/widgets', 'pr_number' => 50, ...$attributes])->setRelation('candidates', collect())->setRelation('comments', collect());
}

function reviewsG3Candidate(array $attributes): PrReviewCandidate
{
    return (new PrReviewCandidate)->forceFill($attributes + ['severity' => 'consider', 'file_path' => 'app/A.php', 'line_number' => 3, 'claim' => 'A claim', 'outcome' => null]);
}

/**
 * @param  array<string, mixed>  $decision
 * @param  array<string, mixed>  $attributes
 */
function reviewsG3PipelineReview(YakTask $task, array $decision, array $attributes = [], ?array $deep = null): PrReview
{
    $pipeline = [
        'first' => ['model' => 'sonnet', 'started_at' => now()->subMinutes(20)->toIso8601String(), 'finished_at' => now()->subMinutes(15)->toIso8601String(), 'steps' => 12, 'cost_usd' => 0.4],
        'decision' => $decision + ['ran' => false, 'skip' => '', 'reasons' => [], 'changed_lines' => 30, 'large_change_lines' => 400],
        'posted_first_at' => now()->subMinutes(15)->toIso8601String(),
        ...($deep === null ? [] : ['deep' => $deep]),
    ];

    return reviewsG3Stored(['risk_assessment' => ['event' => 'COMMENT'], 'pipeline' => $pipeline, ...$attributes])->setRelation('task', $task);
}

function reviewsG3Plan(string $status, array $extra = []): array
{
    return [
        'should_run' => true,
        'reasons' => [['code' => 'risk', 'text' => 'it touches billing']],
        'is_critical' => false,
        'specialists' => [['name' => 'logic', 'model' => 'fable', 'runs' => 2, 'file_orders' => []], ['name' => 'security', 'model' => 'fable', 'runs' => 1, 'file_orders' => []]],
        'optional_specialists' => [['name' => 'data', 'model' => 'sonnet']],
        'status' => $status,
        'failure' => null,
        'fast' => ['decision' => ['event' => 'COMMENT']],
        ...$extra,
    ];
}

function reviewsG3Agent(string $name, int $run, string $state, int $steps = 5): array
{
    return ['id' => "tool-{$name}-{$run}", 'name' => $name, 'run' => $run, 'state' => $state, 'steps' => $steps, 'step_limit' => 50, 'tool_uses' => 3, 'started_at' => now()->subMinutes(10)->toIso8601String(), 'finished_at' => $state === 'running' ? null : now()->subMinutes(5)->toIso8601String()];
}

function reviewsG3Deep(array $extra = []): array
{
    return [
        'state' => 'running', 'started_at' => now()->subMinutes(12)->toIso8601String(), 'finished_at' => null, 'failure' => null, 'cost_usd' => null,
        'lead' => ['model' => 'opus', 'steps' => 9, 'step_limit' => 100],
        'agents' => [],
        'merge' => ['state' => 'waiting', 'candidates' => null],
        'prove' => ['state' => 'waiting', 'total' => null, 'current' => null, 'candidates' => []],
        ...$extra,
    ];
}

test('a first review that is still running has no review row and everything after it waits', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Running], ['review_check_run_id' => 77]);

    $pipeline = PrReviewPipelineData::for($task, null);

    expect($pipeline['state'])->toBe('running')
        ->and($pipeline['first']['state'])->toBe('running')
        ->and($pipeline['first']['startedAt'])->not->toBeNull()
        ->and($pipeline['decision']['state'])->toBe('waiting')
        ->and($pipeline['lead']['state'])->toBe('waiting')
        ->and($pipeline['prove']['state'])->toBe('waiting')
        ->and($pipeline['postDeep']['state'])->toBe('waiting')
        ->and($pipeline['check']['state'])->toBe('running');

    expect(PrReviewPipelineData::for(reviewsG3Task(['status' => TaskStatus::Running]), null)['check']['state'])->toBe('skipped');
});

test('a review that waits for a worker is queued, with no step running and no time counted', function () {
    $pipeline = PrReviewPipelineData::for(reviewsG3Task(['status' => TaskStatus::Pending]), null);

    expect($pipeline['state'])->toBe('queued')
        ->and($pipeline['first']['state'])->toBe('waiting')
        ->and($pipeline['first']['startedAt'])->toBeNull()
        ->and($pipeline['lead']['state'])->toBe('waiting');
});

test('a first review alone explains why no deep review ran', function () {
    $task = reviewsG3Task();
    $review = reviewsG3PipelineReview($task, ['skip' => 'no_trigger', 'changed_lines' => 30, 'large_change_lines' => 400]);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['state'])->toBe('done')
        ->and($pipeline['first']['state'])->toBe('done')
        ->and($pipeline['first']['model'])->toBe('sonnet')
        ->and($pipeline['decision']['result'])->toBe('not_needed')
        ->and($pipeline['decision']['reasons'])->toBe([
            'the change is small (30 lines of code, the limit is 400)',
            'it touches no risk area',
            'the first check found nothing that blocks the merge',
            'the first check did not ask for a closer look',
        ])
        ->and($pipeline['postFirst']['state'])->toBe('done')
        ->and($pipeline['postFirst']['event'])->toBe('COMMENT')
        ->and(array_column([$pipeline['lead'], $pipeline['merge'], $pipeline['prove'], $pipeline['postDeep']], 'state'))->toBe(['skipped', 'skipped', 'skipped', 'skipped'])
        ->and($pipeline['specialists'])->toBe([]);
});

test('a repository with the deep review off has no check', function () {
    $task = reviewsG3Task();
    $pipeline = PrReviewPipelineData::for($task, reviewsG3PipelineReview($task, ['skip' => 'repository_off']));

    expect($pipeline['decision']['result'])->toBe('off')
        ->and($pipeline['decision']['reasons'])->toBe(['This repository has the deep check off.'])
        ->and($pipeline['check']['state'])->toBe('skipped');
});

test('a failed plan says the first review stands alone', function () {
    $task = reviewsG3Task();
    $pipeline = PrReviewPipelineData::for($task, reviewsG3PipelineReview($task, ['skip' => 'planner_failed']));

    expect($pipeline['decision']['result'])->toBe('failed')
        ->and($pipeline['decision']['reasons'])->toBe(['Yak could not plan a deep check, so the first check stands alone.']);
});

test('a deep review in progress shows done, running and not started runs', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Running], ['review_check_run_id' => 77]);
    $deep = reviewsG3Deep(['agents' => [reviewsG3Agent('logic', 1, 'done'), reviewsG3Agent('security', 1, 'done'), reviewsG3Agent('logic', 2, 'running', 7)]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true, 'reasons' => ['it touches billing']], ['deep_review' => reviewsG3Plan('running')], $deep);

    $pipeline = PrReviewPipelineData::for($task, $review);
    $logic = $pipeline['specialists'][0];

    expect($pipeline['state'])->toBe('running')
        ->and($pipeline['decision']['result'])->toBe('yes')
        ->and($pipeline['decision']['reasons'])->toBe(['it touches billing'])
        ->and($pipeline['lead']['state'])->toBe('running')
        ->and($pipeline['lead']['stepLimit'])->toBe(100)
        ->and($logic['state'])->toBe('running')
        ->and(array_column($logic['runs'], 'state'))->toBe(['done', 'running'])
        ->and($logic['runs'][1]['steps'])->toBe(7)
        ->and($logic['runs'][0]['candidates'])->toBeNull()
        ->and($pipeline['specialists'][1]['state'])->toBe('done')
        ->and(count($pipeline['specialists']))->toBe(3)
        ->and($pipeline['specialists'][2])->toMatchArray(['name' => 'data', 'state' => 'skipped', 'reason' => 'Not selected by the lead for this change.'])
        ->and($pipeline['check']['state'])->toBe('running');

    $planned = reviewsG3PipelineReview(reviewsG3Task(['status' => TaskStatus::Running]), ['ran' => true], ['deep_review' => reviewsG3Plan('running')], reviewsG3Deep(['agents' => [reviewsG3Agent('logic', 1, 'running')]]));
    $notStarted = PrReviewPipelineData::for($planned->task, $planned)['specialists'][0]['runs'][1];

    expect($notStarted['state'])->toBe('waiting');
});

test('a deep review that waits for a slot shows a waiting lead', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Running]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('pending')]);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['lead']['state'])->toBe('waiting')
        ->and($pipeline['specialists'][0]['state'])->toBe('waiting');
});

test('proving shows rows from the lead markers', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Running]);
    $rows = [];
    foreach ([1 => 'reproduced', 2 => 'traced', 3 => null, 4 => null, 5 => null] as $n => $outcome) {
        $rows[] = ['n' => $n, 'severity' => 'should_fix', 'file' => "app/File{$n}.php", 'line' => $n, 'claim' => "Claim {$n}", 'outcome' => $outcome];
    }
    $deep = reviewsG3Deep([
        'agents' => [reviewsG3Agent('logic', 1, 'done'), reviewsG3Agent('logic', 2, 'done'), reviewsG3Agent('security', 1, 'done')],
        'merge' => ['state' => 'done', 'candidates' => 5],
        'prove' => ['state' => 'running', 'total' => 5, 'current' => 3, 'candidates' => $rows],
    ]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('running')], $deep);

    $prove = PrReviewPipelineData::for($task, $review)['prove'];

    expect($prove['state'])->toBe('running')
        ->and($prove['total'])->toBe(5)
        ->and($prove['done'])->toBe(2)
        ->and($prove['current'])->toBe(3)
        ->and(array_column($prove['candidates'], 'state'))->toBe(['done', 'done', 'running', 'waiting', 'waiting']);

    expect(PrReviewPipelineData::for($task, $review)['merge'])->toBe(['state' => 'done', 'candidates' => 5]);
});

test('a finished deep review reads candidates from the table and the check from the tally', function () {
    $task = reviewsG3Task([], ['review_check_run_id' => 77, 'review_check_completed' => true]);
    $deep = reviewsG3Deep(['state' => 'done', 'agents' => [reviewsG3Agent('logic', 1, 'done'), reviewsG3Agent('logic', 2, 'done'), reviewsG3Agent('security', 1, 'done')]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], [
        'deep_review' => reviewsG3Plan('done', ['tally' => ['blocking' => 1, 'should_fix' => 0, 'questions' => 0, 'nits' => 0]]),
        'risk_assessment' => ['event' => 'REQUEST_CHANGES'],
    ], $deep);
    $review->setRelation('candidates', collect([
        reviewsG3Candidate(['raised_by' => ['logic#1', 'security#1'], 'outcome' => 'reproduced', 'severity' => 'must_fix']),
        reviewsG3Candidate(['raised_by' => ['logic#1'], 'outcome' => 'refuted']),
    ]));

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['state'])->toBe('done')
        ->and(array_column($pipeline['prove']['candidates'], 'n'))->toBe([1, 2])
        ->and(array_column($pipeline['prove']['candidates'], 'outcome'))->toBe(['reproduced', 'refuted'])
        ->and($pipeline['prove']['done'])->toBe(2)
        ->and($pipeline['merge']['candidates'])->toBe(2)
        ->and($pipeline['specialists'][0]['runs'][0]['candidates'])->toBe(2)
        ->and($pipeline['specialists'][0]['runs'][1]['candidates'])->toBe(0)
        ->and($pipeline['specialists'][1]['runs'][0]['candidates'])->toBe(1)
        ->and($pipeline['postDeep'])->toMatchArray(['state' => 'done', 'event' => 'REQUEST_CHANGES'])
        ->and($pipeline['check'])->toBe(['state' => 'done', 'conclusion' => 'neutral', 'title' => 'Done · 1 blocks merge'])
        ->and($pipeline['specialists'][2])->toMatchArray(['name' => 'data', 'state' => 'skipped', 'reason' => 'Not selected by the lead for this change.', 'runs' => []]);
});

test('a failed deep review fails the lead and skips the rest', function () {
    $task = reviewsG3Task([], ['review_check_run_id' => 77, 'review_check_completed' => true]);
    $deep = reviewsG3Deep(['state' => 'failed', 'failure' => 'The lead ran out of time.', 'agents' => [reviewsG3Agent('logic', 1, 'done')]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('failed', ['failure' => 'The lead ran out of time.'])], $deep);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['state'])->toBe('failed')
        ->and($pipeline['lead'])->toMatchArray(['state' => 'failed', 'failure' => 'The lead ran out of time.'])
        ->and($pipeline['merge']['state'])->toBe('skipped')
        ->and($pipeline['prove']['state'])->toBe('skipped')
        ->and($pipeline['postDeep']['state'])->toBe('skipped')
        ->and($pipeline['specialists'][0]['runs'][1]['state'])->toBe('failed')
        ->and($pipeline['check']['title'])->toBe('First check posted. The deep check did not finish.');
});

test('a killed worker never shows a running node', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Failed], ['review_check_run_id' => 77]);
    $deep = reviewsG3Deep(['agents' => [reviewsG3Agent('logic', 1, 'running')], 'prove' => ['state' => 'running', 'total' => 2, 'current' => 1, 'candidates' => [['n' => 1, 'severity' => 'consider', 'file' => 'a.php', 'line' => null, 'claim' => 'x', 'outcome' => null]]]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('running')], $deep);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['state'])->toBe('failed')
        ->and($pipeline['lead']['state'])->toBe('failed')
        ->and($pipeline['lead']['failure'])->not->toBeNull()
        ->and($pipeline['specialists'][0]['runs'][0]['state'])->toBe('failed')
        ->and($pipeline['prove']['state'])->toBe('failed')
        ->and($pipeline['prove']['candidates'][0]['state'])->toBe('failed')
        ->and($pipeline['merge']['state'])->toBe('skipped')
        ->and($pipeline['check']['state'])->toBe('failed');
});

test('a review stored before the pipeline existed gives no pipeline', function () {
    $task = reviewsG3Task();
    $review = reviewsG3Stored(['pipeline' => null]);

    expect(PrReviewPipelineData::for($task, $review))->toBeNull();
});

test('the check of a first review alone counts every finding, also one outside the diff', function () {
    $task = reviewsG3Task([], ['review_check_run_id' => 77, 'review_check_completed' => true]);
    $review = reviewsG3PipelineReview($task, ['skip' => 'no_trigger']);
    $review->pipeline = [...$review->pipeline, 'first_tally' => ['blocking' => 0, 'should_fix' => 1, 'questions' => 0, 'nits' => 0]];

    expect(PrReviewPipelineData::for($task, $review)['check'])->toBe(['state' => 'done', 'conclusion' => 'neutral', 'title' => 'Done · 1 should fix']);
});

test('a stored pipeline without a decision gives no pipeline', function () {
    $task = reviewsG3Task();
    $review = reviewsG3Stored(['pipeline' => ['deep' => reviewsG3Deep()]]);

    expect(PrReviewPipelineData::for($task, $review))->toBeNull();
});

test('the deep post time is the finish time of the deep run, a line of 0 is no line and a bare name counts for run 1', function () {
    $task = reviewsG3Task();
    $deep = reviewsG3Deep(['state' => 'done', 'finished_at' => '2026-12-03T10:00:00+00:00', 'agents' => [reviewsG3Agent('security', 1, 'done')]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('done', ['tally' => ['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0]])], $deep);
    $review->setRelation('candidates', collect([reviewsG3Candidate(['raised_by' => ['security'], 'line_number' => 0])]));

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['postDeep']['at'])->toBe('2026-12-03T10:00:00+00:00')
        ->and($pipeline['prove']['candidates'][0]['line'])->toBeNull()
        ->and($pipeline['specialists'][1]['runs'][0]['candidates'])->toBe(1);
});

test('proof rows of a deep run that ended without being stored are failed or skipped, never running or waiting', function () {
    $rows = [];
    foreach ([1 => 'traced', 2 => null, 3 => null] as $n => $outcome) {
        $rows[] = ['n' => $n, 'severity' => 'consider', 'file' => "a{$n}.php", 'line' => null, 'claim' => "Claim {$n}", 'outcome' => $outcome];
    }
    $deep = reviewsG3Deep(['state' => 'failed', 'prove' => ['state' => 'running', 'total' => 3, 'current' => 2, 'candidates' => $rows]]);

    foreach ([TaskStatus::Success, TaskStatus::Running] as $status) {
        $task = reviewsG3Task(['status' => $status]);
        $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('failed')], $deep);

        $prove = PrReviewPipelineData::for($task, $review)['prove'];

        expect(array_column($prove['candidates'], 'state'))->toBe(['done', 'failed', 'skipped'])
            ->and($prove['current'])->toBeNull();
    }
});

test('an optional specialist is left out until an agent has started', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Running]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('running')], reviewsG3Deep());

    expect(array_column(PrReviewPipelineData::for($task, $review)['specialists'], 'name'))->toBe(['logic', 'security']);
});

test('a dead task with a running deep run skips proof rows that are not the current one', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Failed]);
    $rows = [
        ['n' => 1, 'severity' => 'consider', 'file' => 'a.php', 'line' => null, 'claim' => 'One', 'outcome' => null],
        ['n' => 2, 'severity' => 'consider', 'file' => 'b.php', 'line' => null, 'claim' => 'Two', 'outcome' => null],
    ];
    $deep = reviewsG3Deep(['prove' => ['state' => 'running', 'total' => 2, 'current' => 1, 'candidates' => $rows]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('running')], $deep);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect(array_column($pipeline['prove']['candidates'], 'state'))->toBe(['failed', 'skipped'])
        ->and($pipeline['postDeep']['state'])->toBe('skipped');
});

test('a stored failed merge or prove node stays failed when the lead failed', function () {
    $task = reviewsG3Task();
    $deep = reviewsG3Deep(['state' => 'failed', 'merge' => ['state' => 'failed', 'candidates' => null], 'prove' => ['state' => 'failed', 'total' => null, 'current' => null, 'candidates' => []]]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('failed')], $deep);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['merge']['state'])->toBe('failed')
        ->and($pipeline['prove']['state'])->toBe('failed');
});

test('a completed check of a killed run reads as failed even when the plan still says running', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Failed], ['review_check_run_id' => 77, 'review_check_completed' => true]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('running')], reviewsG3Deep());

    expect(PrReviewPipelineData::for($task, $review)['check'])->toBe(['state' => 'done', 'conclusion' => 'neutral', 'title' => 'First check posted. The deep check did not finish.']);
});

test('garbage in the stored deep state never breaks the pipeline', function () {
    $task = reviewsG3Task(['status' => TaskStatus::Running]);
    $garbage = [['x' => ['y' => 1]], 'z'];
    $deep = reviewsG3Deep([
        'cost_usd' => $garbage,
        'finished_at' => $garbage,
        'failure' => $garbage,
        'lead' => ['model' => $garbage, 'steps' => $garbage, 'step_limit' => $garbage],
        'agents' => [['name' => $garbage, 'run' => $garbage, 'state' => $garbage, 'steps' => $garbage, 'step_limit' => $garbage], $garbage, 'text'],
        'merge' => ['state' => $garbage, 'candidates' => $garbage],
        'prove' => ['state' => $garbage, 'total' => $garbage, 'current' => $garbage, 'candidates' => [
            ['n' => 1, 'severity' => $garbage, 'file' => $garbage, 'line' => $garbage, 'claim' => $garbage, 'outcome' => $garbage],
            ['n' => $garbage, 'severity' => $garbage, 'file' => $garbage, 'claim' => $garbage],
            'text',
        ]],
    ]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('running')], $deep);
    $review->pipeline = [...$review->pipeline, 'first' => ['model' => $garbage, 'steps' => $garbage, 'cost_usd' => $garbage], 'decision' => $garbage];

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['lead']['costUsd'])->toBeNull()
        ->and($pipeline['prove']['candidates'][0]['file'])->toBe('')
        ->and($pipeline['first']['costUsd'])->toBeNull()
        ->and(json_encode($pipeline))->not->toBeFalse();
});

test('a deep review a newer round cancelled is skipped, not a stopped worker', function () {
    $task = reviewsG3Task();
    $review = reviewsG3PipelineReview($task, ['ran' => true, 'reasons' => ['it touches billing']], ['deep_review' => reviewsG3Plan('cancelled', ['cancelled_reason' => 'A newer check round started.'])]);

    $pipeline = PrReviewPipelineData::for($task, $review);

    expect($pipeline['state'])->toBe('done')
        ->and($pipeline['lead']['state'])->toBe('skipped')
        ->and($pipeline['lead']['failure'])->toBeNull()
        ->and($pipeline['postDeep']['state'])->toBe('skipped');
});

it('names the account a waiting deep review is held for, and the limit its steps have', function () {
    config(['yak.max_turns' => 80, 'yak.pr_review.deep.lead_model' => 'fable']);
    $task = reviewsG3Task(['status' => TaskStatus::Running]);
    $review = reviewsG3PipelineReview($task, ['ran' => true], ['deep_review' => reviewsG3Plan('pending', ['held' => ['account' => 'Team', 'percent' => 91, 'until' => '2026-03-11T12:00:00Z']])]);

    expect(PrReviewPipelineData::for($task, $review)['lead'])->toMatchArray(['state' => 'waiting', 'model' => 'fable', 'stepLimit' => 80, 'held' => ['account' => 'Team', 'percent' => 91, 'until' => '2026-03-11T12:00:00Z']])
        ->and(PrReviewPipelineData::for(reviewsG3Task(['status' => TaskStatus::Failed]), null))->toMatchArray(['state' => 'failed'])
        ->and(PrReviewPipelineData::for(reviewsG3Task(), null))->toBeNull();
});
