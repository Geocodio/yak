<?php

use App\Models\PrReview;
use App\Services\DeepReview\DeepReviewProgress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @return list<array<string, mixed>>
 */
function deepProgressFixtureLines(?callable $filter = null): array
{
    $lines = [];

    foreach (file(base_path('tests/Fixtures/deep-review/specialists-stream.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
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

it('keeps tracking and logs once when a write fails, and leaves the stored state as it was', function () {
    Log::spy();
    $progress = new DeepReviewProgress($this->review, 'opus', 300, 50);

    $progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    $progress->observe(['type' => 'system', 'subtype' => 'task_notification', 'tool_use_id' => 'a', 'status' => 'completed']);
    $progress->finish('done', null, NAN);
    $progress->finish('done', null, NAN);

    Log::shouldHaveReceived('warning')->once();
    expect($progress->state()['agents'][0]['state'])->toBe('done')
        ->and(deepProgressStored($this->review)['state'])->toBe('running')
        ->and($this->review->fresh()->pipeline['first'])->toBe(['state' => 'done']);
});

it('does not write progress for a review stored without a pipeline', function () {
    $review = PrReview::factory()->create(['pipeline' => null]);
    $progress = new DeepReviewProgress($review, 'opus', 300, 50);

    $progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    $progress->finish('done');
    $progress->discard();

    expect(DB::table('pr_reviews')->where('id', $review->id)->value('pipeline'))->toBeNull();
});

it('starts a retried run from an empty deep state', function () {
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    expect(deepProgressStored($this->review)['agents'])->toHaveCount(1);

    new DeepReviewProgress($this->review, 'opus', 300, 50);

    $deep = deepProgressStored($this->review);

    expect($deep['agents'])->toBe([])
        ->and($deep['state'])->toBe('running')
        ->and($deep['lead']['steps'])->toBe(0);
});

it('moves from merging to proving on the first lead tool call when no markers are written', function () {
    foreach (deepProgressFixtureLines(fn (array $line): bool => ($line['type'] ?? '') !== 'result') as $line) {
        $this->progress->observe($line);
    }

    expect($this->progress->state()['merge']['state'])->toBe('running')
        ->and($this->progress->state()['prove']['state'])->toBe('waiting');

    $this->progress->observe(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'p1', 'name' => 'Bash', 'input' => ['command' => 'ls']]]]]);

    $deep = deepProgressStored($this->review);

    expect($deep['merge'])->toBe(['state' => 'done', 'candidates' => null])
        ->and($deep['prove'])->toBe(['state' => 'running', 'total' => null, 'current' => null, 'candidates' => []]);
});

it('does not end the merge on a specialist dispatch', function () {
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => 'a', 'subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']);
    $this->progress->observe(['type' => 'system', 'subtype' => 'task_notification', 'tool_use_id' => 'a', 'status' => 'completed']);
    $this->progress->observe(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'b', 'name' => 'Agent', 'input' => ['subagent_type' => 'review-tests', 'prompt' => 'Run 1 of 1.']]]]]);

    expect($this->progress->state()['prove']['state'])->toBe('waiting');
});

function deepProgressLeadText(string $text): array
{
    return ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $text]]]];
}

it('follows the merge and each proof from the lead markers', function () {
    $this->progress->observe(deepProgressLeadText("Merged.\n[[yak:candidates 3]]\n[[yak:candidate 1 | should_fix | app/Billing/RefundService.php:58 | A webhook retry refunds the order twice.]]\n[[yak:candidate 2 | consider | app/Foo.php | nit: rename it]]"));

    $deep = $this->progress->state();

    expect($deep['merge'])->toBe(['state' => 'done', 'candidates' => 3])
        ->and($deep['prove'])->toMatchArray(['state' => 'running', 'total' => 3, 'current' => null])
        ->and($deep['prove']['candidates'][0])->toBe(['n' => 1, 'severity' => 'should_fix', 'file' => 'app/Billing/RefundService.php', 'line' => 58, 'claim' => 'A webhook retry refunds the order twice.', 'outcome' => null])
        ->and($deep['prove']['candidates'][1])->toMatchArray(['n' => 2, 'file' => 'app/Foo.php', 'line' => null]);

    $this->progress->observe(deepProgressLeadText('[[yak:proving 1]]'));
    expect(deepProgressStored($this->review)['prove']['current'])->toBe(1)
        ->and(deepProgressStored($this->review)['prove']['candidates'])->toHaveCount(2);

    $this->progress->observe(deepProgressLeadText("[[yak:proved 1 reproduced]]\n[[yak:proving 2]]"));
    $prove = $this->progress->state()['prove'];

    expect($prove['current'])->toBe(2)
        ->and($prove['candidates'][0]['outcome'])->toBe('reproduced');

    $this->progress->finish('done');

    expect(deepProgressStored($this->review)['prove']['state'])->toBe('done')
        ->and(deepProgressStored($this->review)['merge']['state'])->toBe('done');
});

it('replaces a repeated candidate row and keeps no row for a proof of an unannounced one', function () {
    $this->progress->observe(deepProgressLeadText("[[yak:candidates 2]]\n[[yak:proving 2]]\n[[yak:proved 2 traced]]"));

    expect($this->progress->state()['prove']['candidates'])->toBe([])
        ->and($this->progress->state()['prove']['current'])->toBeNull();

    $this->progress->observe(deepProgressLeadText("[[yak:candidate 2 | must_fix | a.php:1 | First.]]\n[[yak:candidate 2 | must_fix | a.php:2 | Second.]]\n[[yak:proved 2 refuted]]\n[[yak:candidate 2 | must_fix | a.php:3 | Third.]]"));

    $rows = $this->progress->state()['prove']['candidates'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['n' => 2, 'line' => 3, 'claim' => 'Third.', 'outcome' => 'refuted']);
});

it('reads markers with non-ASCII characters', function () {
    $this->progress->observe(deepProgressLeadText("[[yak:candidates 2]]\n[[yak:candidate 1 | must_fix | app/Ångström/Łódź.php:4 | Påstanden er ą og Å.]]"));

    expect($this->progress->state()['prove']['candidates'][0])->toMatchArray(['file' => 'app/Ångström/Łódź.php', 'line' => 4, 'claim' => 'Påstanden er ą og Å.']);
});

it('reads a candidate file path with square brackets', function () {
    $this->progress->observe(deepProgressLeadText("[[yak:candidates 1]]\n[[yak:candidate 1 | should_fix | app/[locale]/page.tsx:12 | The locale is not checked.]]"));

    expect($this->progress->state()['prove']['candidates'][0])->toMatchArray(['file' => 'app/[locale]/page.tsx', 'line' => 12]);
});

it('writes once for a line that holds several markers', function () {
    $updates = 0;
    DB::listen(function ($query) use (&$updates): void {
        $updates += str_starts_with(strtolower($query->sql), 'update "pr_reviews"') || str_starts_with(strtolower($query->sql), 'update `pr_reviews`') ? 1 : 0;
    });

    $this->progress->observe(deepProgressLeadText("[[yak:candidates 3]]\n[[yak:candidate 1 | must_fix | a.php:1 | One.]]\n[[yak:candidate 2 | must_fix | a.php:2 | Two.]]\n[[yak:candidate 3 | consider | a.php:3 | Three.]]\n[[yak:proving 1]]"));

    expect($updates)->toBe(1)
        ->and(deepProgressStored($this->review)['prove']['candidates'])->toHaveCount(3);
});

it('ignores text that is not valid UTF-8', function () {
    $this->progress->observe(deepProgressLeadText("[[yak:candidates 2]]\n\xC3\x28"));

    expect($this->progress->state()['prove']['total'])->toBeNull();
});

it('ignores malformed, oversized and hostile markers', function () {
    $this->progress->observe(deepProgressLeadText('[[yak:candidates 500]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:candidates 0]]'));
    $this->progress->observe(deepProgressLeadText('prefix [[yak:candidates 3]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:proving 1]]'));
    expect($this->progress->state()['prove']['total'])->toBeNull()
        ->and($this->progress->state()['prove']['current'])->toBeNull();

    $this->progress->observe(deepProgressLeadText('[[yak:candidates 3]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:candidate 9 | must_fix | a.php:1 | Out of range.]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:candidate 1 | urgent | a.php:1 | Bad severity.]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:proved 1 maybe]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:proving 7]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:candidate 1 | must_fix | ' . str_repeat('f', 301) . ' | Long file.]]'));
    $this->progress->observe(deepProgressLeadText('[[yak:candidates 5]]'));

    expect($this->progress->state()['prove']['candidates'])->toBe([])
        ->and($this->progress->state()['prove']['current'])->toBeNull()
        ->and($this->progress->state()['prove']['total'])->toBe(3);

    $this->progress->observe(deepProgressLeadText('[[yak:candidate 1 | must_fix | a.php:1 | <img src=x onerror=alert(1)> @everyone #12 ' . str_repeat('x', 5000) . ']]'));
    $claim = $this->progress->state()['prove']['candidates'][0]['claim'];

    expect(mb_strlen($claim))->toBeLessThan(260)
        ->and($claim)->not->toContain('<img')
        ->and($claim)->not->toContain(' @everyone');
});

it('ignores markers inside a specialist line, a tool result or a lead line that is not text', function () {
    $this->progress->observe(['type' => 'assistant', 'parent_tool_use_id' => 'a', 'agent_id' => 'x', 'message' => ['content' => [['type' => 'text', 'text' => '[[yak:candidates 3]]']]]]);
    $this->progress->observe(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'a', 'content' => '[[yak:candidates 3]]']]]]);
    $this->progress->observe(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'z', 'name' => 'Bash', 'input' => ['command' => '[[yak:candidates 3]]']]]]]);

    expect($this->progress->state()['prove']['total'])->toBeNull()
        ->and($this->progress->state()['merge']['state'])->toBe('waiting');
});

it('removes the deep state on discard and keeps the rest of the pipeline', function () {
    $this->progress->discard();

    expect($this->review->fresh()->pipeline)->toBe(['first' => ['state' => 'done'], 'decision' => 'x']);
});

it('adds up tokens per part and model, counting a message once', function () {
    $usage = fn (int $output): array => ['input_tokens' => 2, 'output_tokens' => $output, 'cache_read_input_tokens' => 100, 'cache_creation_input_tokens' => 10];
    $message = fn (string $id, string $model, int $output, array $content = []): array => ['id' => $id, 'model' => $model, 'role' => 'assistant', 'usage' => $usage($output), 'content' => $content];
    $dispatch = ['type' => 'tool_use', 'id' => 'toolu_logic_1', 'name' => 'Agent', 'input' => ['subagent_type' => 'review-logic', 'prompt' => 'Run 1 of 1.']];

    foreach ([
        ['type' => 'assistant', 'message' => $message('m1', 'claude-opus-5-5', 5, [['type' => 'text', 'text' => 'Planning.']])],
        ['type' => 'assistant', 'message' => $message('m2', 'claude-opus-5-5', 7, [$dispatch])],
        ['type' => 'assistant', 'message' => $message('m2', 'claude-opus-5-5', 7, [['type' => 'text', 'text' => 'Same message again.']])],
        ['type' => 'assistant', 'parent_tool_use_id' => 'toolu_logic_1', 'message' => $message('m3', 'claude-fable-5-2', 40)],
        ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_logic_1']]]],
        ['type' => 'assistant', 'message' => $message('m4', 'claude-opus-5-5', 3, [['type' => 'text', 'text' => 'Merging.']])],
        ['type' => 'assistant', 'message' => $message('m5', 'claude-opus-5-5', 11, [['type' => 'tool_use', 'id' => 'toolu_bash', 'name' => 'Bash', 'input' => []]])],
        ['type' => 'assistant', 'message' => $message('m6', 'claude-opus-5-5', 13, [['type' => 'text', 'text' => 'Proved.']])],
        ['type' => 'assistant', 'message' => ['id' => 'm7', 'model' => '<script>', 'usage' => $usage(99), 'content' => []]],
    ] as $line) {
        $this->progress->observe($line);
    }

    $tokens = fn (int $output, int $times = 1): array => ['input' => 2 * $times, 'output' => $output, 'cache_read' => 100 * $times, 'cache_creation' => 10 * $times];

    expect($this->progress->partUsage())->toBe([
        'planning' => ['claude-opus-5-5' => $tokens(12, 2)],
        'logic' => ['claude-fable-5-2' => $tokens(40)],
        'merge' => ['claude-opus-5-5' => $tokens(14, 2)],
        'proving' => ['claude-opus-5-5' => $tokens(13)],
    ]);
});
