<?php

use App\Models\PrReview;
use App\Services\DeepReview\DeepReviewProgress;
use Illuminate\Support\Carbon;

/**
 * @return list<array<string, mixed>>
 */
function deepProgressFixtureLines(?callable $filter = null): array
{
    $lines = [];

    foreach (file(base_path('tests/Fixtures/runner-streams/deep-review-specialists.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
        $line = json_decode($raw, true);

        if (! isset($line['fixture']) && ($filter === null || $filter($line))) {
            $lines[] = $line;
        }
    }

    return $lines;
}

function deepProgressStored(PrReview $review): array
{
    return $review->fresh()->pipeline['deep'];
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 10:00:00');
    $this->review = PrReview::factory()->create(['pipeline' => ['first' => ['state' => 'done'], 'decision' => 'x']]);
    $this->progress = new DeepReviewProgress($this->review, 'opus', 300, 50);
});

afterEach(fn () => Carbon::setTestNow());

it('tracks the specialists and the lead from a recorded stream', function () {
    foreach (deepProgressFixtureLines() as $line) {
        $this->progress->observe($line);
    }

    $deep = $this->progress->state();
    $agents = array_column($deep['agents'], null, 'id');

    expect($deep['agents'])->toHaveCount(3)
        ->and($deep['lead'])->toBe(['model' => 'opus', 'steps' => 4, 'step_limit' => 300])
        ->and($agents['toolu_logic_1'])->toMatchArray(['name' => 'logic', 'run' => 1, 'state' => 'done', 'steps' => 2, 'tool_uses' => 4, 'step_limit' => 50])
        ->and($agents['toolu_logic_2'])->toMatchArray(['name' => 'logic', 'run' => 2, 'state' => 'failed', 'steps' => 1, 'tool_uses' => 1])
        ->and($agents['toolu_tests_1'])->toMatchArray(['name' => 'tests', 'run' => 1, 'state' => 'done', 'steps' => 1, 'tool_uses' => 2])
        ->and($agents['toolu_tests_1']['finished_at'])->not->toBeNull()
        ->and($deep['merge']['state'])->toBe('running')
        ->and($deep['prove'])->toBe(['state' => 'waiting', 'total' => null, 'current' => null, 'candidates' => []]);
});

it('keeps the other pipeline keys and stores the deep state', function () {
    foreach (deepProgressFixtureLines() as $line) {
        $this->progress->observe($line);
    }

    $pipeline = $this->review->fresh()->pipeline;

    expect($pipeline['first'])->toBe(['state' => 'done'])
        ->and($pipeline['decision'])->toBe('x')
        ->and($pipeline['deep']['agents'])->toHaveCount(3)
        ->and($pipeline['deep']['state'])->toBe('running');
});

it('finds the same agents from the tool call and its result when no task lines arrive', function () {
    $withoutTaskLines = deepProgressFixtureLines(fn (array $line): bool => ($line['type'] ?? '') !== 'system');

    foreach ($withoutTaskLines as $line) {
        $this->progress->observe($line);
    }

    $agents = array_column($this->progress->state()['agents'], null, 'id');

    expect($agents)->toHaveCount(3)
        ->and($agents['toolu_logic_1'])->toMatchArray(['name' => 'logic', 'run' => 1, 'state' => 'done', 'steps' => 2])
        ->and($agents['toolu_logic_2'])->toMatchArray(['name' => 'logic', 'run' => 2, 'state' => 'failed'])
        ->and($agents['toolu_tests_1'])->toMatchArray(['name' => 'tests', 'run' => 1, 'state' => 'done']);
});

it('numbers a run from earlier runs of the same name when the prompt has no run number', function () {
    foreach ([['a', 'review-logic'], ['b', 'review-logic']] as [$id, $type]) {
        $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => $id, 'subagent_type' => $type, 'prompt' => 'Read the files.']);
    }

    expect(array_column($this->progress->state()['agents'], 'run'))->toBe([1, 2]);
});

it('ignores unknown or malformed agent types', function () {
    foreach (['general-purpose', 'review-', 'review-Bad Name', 'review-' . str_repeat('a', 41), 'review-<b>x</b>'] as $index => $type) {
        $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => "id{$index}", 'subagent_type' => $type, 'prompt' => 'Run 1 of 1.']);
    }

    expect($this->progress->state()['agents'])->toBe([])
        ->and($this->progress->state()['merge']['state'])->toBe('waiting');
});

it('caps the agents at forty', function () {
    foreach (range(1, 100) as $number) {
        $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => "id{$number}", 'subagent_type' => 'review-logic', 'prompt' => "Run {$number} of 100."]);
    }

    expect($this->progress->state()['agents'])->toHaveCount(40);
});

it('lets the first end signal win', function () {
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_notification', 'tool_use_id' => 'a', 'status' => 'completed', 'usage' => ['tool_uses' => 3]]);
    $this->progress->observe(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'a', 'is_error' => true]]]]);

    expect($this->progress->state()['agents'][0])->toMatchArray(['state' => 'done', 'tool_uses' => 3]);
});

it('marks running specialists failed and stores the end when it finishes', function () {
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    Carbon::setTestNow('2026-12-03 10:05:00');

    $this->progress->finish('failed', 'The agent run timed out.', 1.25);

    $deep = deepProgressStored($this->review);

    expect($deep['state'])->toBe('failed')
        ->and($deep['failure'])->toBe('The agent run timed out.')
        ->and($deep['cost_usd'])->toBe(1.25)
        ->and($deep['finished_at'])->toStartWith('2026-12-03T10:05:00')
        ->and($deep['agents'][0]['state'])->toBe('failed')
        ->and($deep['agents'][0]['finished_at'])->toStartWith('2026-12-03T10:05:00');
});

it('writes when a specialist starts or ends and throttles the steps in between', function () {
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    $step = ['type' => 'assistant', 'parent_tool_use_id' => 'a', 'agent_id' => 'x', 'message' => ['content' => []]];

    $this->progress->observe($step);
    $this->progress->observe($step);

    expect(deepProgressStored($this->review)['agents'][0]['steps'])->toBe(0);

    Carbon::setTestNow('2026-12-03 10:00:06');
    $this->progress->observe($step);

    expect(deepProgressStored($this->review)['agents'][0]['steps'])->toBe(3);

    $this->progress->observe($step);
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_notification', 'tool_use_id' => 'a', 'status' => 'completed', 'usage' => ['tool_uses' => 1]]);

    expect(deepProgressStored($this->review)['agents'][0])->toMatchArray(['state' => 'done', 'steps' => 4]);
});

it('tolerates a review row that no longer exists', function () {
    $progress = new DeepReviewProgress(new PrReview(['id' => 999999]), 'opus', 300, 50);
    $progress->observe(['type' => 'assistant', 'message' => ['content' => 'not a list']]);
    $progress->finish('done');

    expect($progress->state()['state'])->toBe('done');
});
