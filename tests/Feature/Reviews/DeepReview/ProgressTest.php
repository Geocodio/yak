<?php

use App\Models\PrReview;
use App\Services\DeepReview\DeepReviewProgress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @return list<array<string, mixed>>
 */
function reviewsG2Stream(): array
{
    $lines = array_map(fn (string $raw): array => json_decode($raw, true), file(base_path('tests/Fixtures/deep-review/specialists-stream.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));

    return array_values(array_filter($lines, fn (array $line): bool => ! isset($line['fixture'])));
}

function reviewsG2Start(string $id, string $type = 'review-logic', string $prompt = 'Run 1 of 1.'): array
{
    return ['type' => 'system', 'subtype' => 'task_started', 'tool_use_id' => $id, 'subagent_type' => $type, 'prompt' => $prompt];
}

function reviewsG2Ended(string $id, array $extra = []): array
{
    return ['type' => 'system', 'subtype' => 'task_notification', 'tool_use_id' => $id, 'status' => 'completed', ...$extra];
}

function reviewsG2Lead(string $text): array
{
    return ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $text]]]];
}

function reviewsG2Stored(PrReview $review): array
{
    return $review->fresh()->pipeline['deep'];
}

beforeEach(function () {
    $this->review = PrReview::factory()->create(['pipeline' => ['first' => ['state' => 'done'], 'decision' => 'x']]);
    $this->progress = new DeepReviewProgress($this->review, 'opus', 300, 50);
});

it('tracks the specialists and the lead from a recorded stream, beside the other pipeline keys', function () {
    foreach (reviewsG2Stream() as $line) {
        if (($line['type'] ?? '') !== 'result') {
            $this->progress->observe($line);
        }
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

    // Without markers the first tool call of the lead ends the merge.
    $this->progress->observe(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'p1', 'name' => 'Bash', 'input' => ['command' => 'ls']]]]]);
    $stored = reviewsG2Stored($this->review);
    $pipeline = $this->review->fresh()->pipeline;

    expect($stored['merge'])->toBe(['state' => 'done', 'candidates' => null])
        ->and($stored['prove'])->toBe(['state' => 'running', 'total' => null, 'current' => null, 'candidates' => []])
        ->and($stored['agents'])->toHaveCount(3)->and($stored['state'])->toBe('running')
        ->and($pipeline['first'])->toBe(['state' => 'done'])->and($pipeline['decision'])->toBe('x');
});

it('finds the same agents from the tool call and its result when no task lines arrive', function () {
    foreach (reviewsG2Stream() as $line) {
        if (($line['type'] ?? '') !== 'system') {
            $this->progress->observe($line);
        }
    }

    $agents = array_column($this->progress->state()['agents'], null, 'id');

    expect($agents)->toHaveCount(3)
        ->and($agents['toolu_logic_1'])->toMatchArray(['name' => 'logic', 'run' => 1, 'state' => 'done', 'steps' => 2])
        ->and($agents['toolu_logic_2'])->toMatchArray(['name' => 'logic', 'run' => 2, 'state' => 'failed'])
        ->and($agents['toolu_tests_1'])->toMatchArray(['name' => 'tests', 'run' => 1, 'state' => 'done']);
});

it('takes only well formed specialist types, numbers their runs and lets the first end win', function () {
    foreach (['general-purpose', 'review-', 'review-Bad Name', 'review-' . str_repeat('a', 41), 'review-<b>x</b>'] as $index => $type) {
        $this->progress->observe(reviewsG2Start("bad{$index}", $type));
    }

    expect($this->progress->state()['agents'])->toBe([])->and($this->progress->state()['merge']['state'])->toBe('waiting');

    $this->progress->observe(reviewsG2Start('a', prompt: 'Read the files.'));
    $this->progress->observe(reviewsG2Start('b', prompt: 'Read the files.'));
    $this->progress->observe(reviewsG2Ended('a', ['usage' => ['tool_uses' => 3]]));
    $this->progress->observe(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'a', 'is_error' => true]]]]);
    // A dispatch of the lead is not the start of the proofs.
    $this->progress->observe(reviewsG2Ended('b'));
    $this->progress->observe(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'c', 'name' => 'Agent', 'input' => ['subagent_type' => 'review-tests', 'prompt' => 'Run 1 of 1.']]]]]);

    expect(array_column($this->progress->state()['agents'], 'run'))->toBe([1, 2, 1])
        ->and($this->progress->state()['agents'][0])->toMatchArray(['state' => 'done', 'tool_uses' => 3])
        ->and($this->progress->state()['prove']['state'])->toBe('waiting')
        ->and($this->progress->state()['merge']['state'])->toBe('waiting');

    foreach (range(1, 100) as $number) {
        $this->progress->observe(reviewsG2Start("id{$number}", prompt: "Run {$number} of 100."));
    }

    expect($this->progress->state()['agents'])->toHaveCount(40);
});

it('marks running specialists failed and stores the end when it finishes', function () {
    $this->progress->observe(reviewsG2Start('a'));
    $this->travel(5)->minutes();

    $this->progress->finish('failed', 'The agent run timed out.', 1.25);

    $deep = reviewsG2Stored($this->review);

    expect($deep)->toMatchArray(['state' => 'failed', 'failure' => 'The agent run timed out.', 'cost_usd' => 1.25, 'finished_at' => now()->toIso8601String()])
        ->and($deep['agents'][0])->toMatchArray(['state' => 'failed', 'finished_at' => now()->toIso8601String()]);
});

it('writes when a specialist starts or ends and throttles the steps in between', function () {
    $this->progress->observe(reviewsG2Start('a'));
    $step = ['type' => 'assistant', 'parent_tool_use_id' => 'a', 'agent_id' => 'x', 'message' => ['content' => []]];
    $steps = fn (): int => reviewsG2Stored($this->review)['agents'][0]['steps'];

    $this->progress->observe($step);
    $this->progress->observe($step);
    expect($steps())->toBe(0);

    $this->travel(6)->seconds();
    $this->progress->observe($step);
    expect($steps())->toBe(3);

    // The lead's steps are throttled the same way.
    $this->progress->observe(reviewsG2Lead('Working.'));
    $this->travel(6)->seconds();
    $this->progress->observe(reviewsG2Lead('Still working.'));
    expect(reviewsG2Stored($this->review)['lead']['steps'])->toBe(2);

    $this->progress->observe($step);
    $this->progress->observe(reviewsG2Ended('a', ['usage' => ['tool_uses' => 1]]));
    expect(reviewsG2Stored($this->review)['agents'][0])->toMatchArray(['state' => 'done', 'steps' => 4]);
});

it('keeps tracking and logs once when a write fails, and leaves the stored state as it was', function () {
    Log::spy();
    $progress = new DeepReviewProgress($this->review, 'opus', 300, 50);

    $progress->observe(reviewsG2Start('a'));
    $progress->observe(reviewsG2Ended('a'));
    $progress->finish('done', null, NAN);
    $progress->finish('done', null, NAN);

    Log::shouldHaveReceived('warning')->once();
    expect($progress->state()['agents'][0]['state'])->toBe('done')
        ->and(reviewsG2Stored($this->review)['state'])->toBe('running')
        ->and($this->review->fresh()->pipeline['first'])->toBe(['state' => 'done']);
});

it('writes no progress for a review stored without a pipeline', function () {
    $review = PrReview::factory()->create(['pipeline' => null]);
    $progress = new DeepReviewProgress($review, 'opus', 300, 50);

    $progress->observe(reviewsG2Start('a'));
    $progress->finish('done');
    $progress->discard();

    expect(DB::table('pr_reviews')->where('id', $review->id)->value('pipeline'))->toBeNull();
});

it('starts a retried run from an empty state, and discards it without touching the rest', function () {
    $this->progress->observe(reviewsG2Start('a'));
    expect(reviewsG2Stored($this->review)['agents'])->toHaveCount(1);

    $retry = new DeepReviewProgress($this->review, 'opus', 300, 50);

    expect(reviewsG2Stored($this->review))->toMatchArray(['agents' => [], 'state' => 'running'])
        ->and(reviewsG2Stored($this->review)['lead']['steps'])->toBe(0);

    $retry->discard();

    expect($this->review->fresh()->pipeline)->toBe(['first' => ['state' => 'done'], 'decision' => 'x']);
});

it('follows the merge and each proof from the lead markers', function () {
    $this->progress->observe(reviewsG2Lead("Merged.\n[[yak:candidates 3]]\n[[yak:candidate 1 | should_fix | app/Billing/RefundService.php:58 | A webhook retry refunds the order twice.]]\n[[yak:candidate 2 | consider | app/Foo.php | nit: rename it]]"));
    $deep = $this->progress->state();

    expect($deep['merge'])->toBe(['state' => 'done', 'candidates' => 3])
        ->and($deep['prove'])->toMatchArray(['state' => 'running', 'total' => 3, 'current' => null])
        ->and($deep['prove']['candidates'][0])->toBe(['n' => 1, 'severity' => 'should_fix', 'file' => 'app/Billing/RefundService.php', 'line' => 58, 'claim' => 'A webhook retry refunds the order twice.', 'outcome' => null])
        ->and($deep['prove']['candidates'][1])->toMatchArray(['n' => 2, 'file' => 'app/Foo.php', 'line' => null]);

    $this->progress->observe(reviewsG2Lead('[[yak:proving 1]]'));
    expect(reviewsG2Stored($this->review)['prove'])->current->toBe(1)->candidates->toHaveCount(2);

    $this->progress->observe(reviewsG2Lead("[[yak:proved 1 reproduced]]\n[[yak:proving 2]]"));
    expect($this->progress->state()['prove']['current'])->toBe(2)
        ->and($this->progress->state()['prove']['candidates'][0]['outcome'])->toBe('reproduced');

    $this->progress->finish('done');
    expect(reviewsG2Stored($this->review)['prove']['state'])->toBe('done')
        ->and(reviewsG2Stored($this->review)['merge']['state'])->toBe('done');
});

it('replaces a repeated candidate row in number order, and keeps no row for an unannounced proof', function () {
    $this->progress->observe(reviewsG2Lead("[[yak:candidates 2]]\n[[yak:proving 2]]\n[[yak:proved 2 traced]]"));

    expect($this->progress->state()['prove'])->candidates->toBe([])->current->toBeNull();

    $this->progress->observe(reviewsG2Lead("[[yak:candidate 2 | must_fix | a.php:1 | First.]]\n[[yak:candidate 2 | must_fix | a.php:2 | Second.]]\n[[yak:proved 2 refuted]]\n[[yak:candidate 2 | must_fix | a.php:3 | Third.]]"));
    $rows = $this->progress->state()['prove']['candidates'];

    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['n' => 2, 'line' => 3, 'claim' => 'Third.', 'outcome' => 'refuted']);

    $this->progress->observe(reviewsG2Lead('[[yak:candidate 1 | must_fix | b.php:1 | Earlier number.]]'));

    expect(array_column($this->progress->state()['prove']['candidates'], 'n'))->toBe([1, 2]);
});

it('reads file paths with non-ASCII characters and square brackets', function () {
    $this->progress->observe(reviewsG2Lead("[[yak:candidates 2]]\n[[yak:candidate 1 | must_fix | app/Ångström/Łódź.php:4 | Påstanden er ą og Å.]]\n[[yak:candidate 2 | should_fix | app/[locale]/page.tsx:12 | The locale is not checked.]]"));
    $rows = $this->progress->state()['prove']['candidates'];

    expect($rows[0])->toMatchArray(['file' => 'app/Ångström/Łódź.php', 'line' => 4, 'claim' => 'Påstanden er ą og Å.'])
        ->and($rows[1])->toMatchArray(['file' => 'app/[locale]/page.tsx', 'line' => 12]);
});

it('writes once for a line that holds several markers', function () {
    $updates = 0;
    DB::listen(function ($query) use (&$updates): void {
        $updates += preg_match('/^update [`"]pr_reviews/i', $query->sql);
    });

    $this->progress->observe(reviewsG2Lead("[[yak:candidates 3]]\n[[yak:candidate 1 | must_fix | a.php:1 | One.]]\n[[yak:candidate 2 | must_fix | a.php:2 | Two.]]\n[[yak:candidate 3 | consider | a.php:3 | Three.]]\n[[yak:proving 1]]"));

    expect($updates)->toBe(1)->and(reviewsG2Stored($this->review)['prove']['candidates'])->toHaveCount(3);
});

it('ignores markers that are not on a text line of the lead, or not valid UTF-8', function () {
    $this->progress->observe(['type' => 'assistant', 'parent_tool_use_id' => 'a', 'agent_id' => 'x', 'message' => ['content' => [['type' => 'text', 'text' => '[[yak:candidates 3]]']]]]);
    $this->progress->observe(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'a', 'content' => '[[yak:candidates 3]]']]]]);
    $this->progress->observe(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'z', 'name' => 'Bash', 'input' => ['command' => '[[yak:candidates 3]]']]]]]);

    expect($this->progress->state()['prove']['total'])->toBeNull()->and($this->progress->state()['merge']['state'])->toBe('waiting');

    $this->progress->observe(reviewsG2Lead("[[yak:candidates 2]]\n\xC3\x28"));

    expect($this->progress->state()['prove']['total'])->toBeNull();
});

it('ignores malformed, oversized and hostile markers', function () {
    foreach (['[[yak:candidates 500]]', '[[yak:candidates 61]]', '[[yak:candidates 0]]', 'prefix [[yak:candidates 3]]', '[[yak:proving 1]]'] as $text) {
        $this->progress->observe(reviewsG2Lead($text));
    }

    expect($this->progress->state()['prove'])->total->toBeNull()->current->toBeNull();

    foreach ([
        '[[yak:candidates 3]]',
        '[[yak:candidate 9 | must_fix | a.php:1 | Out of range.]]',
        '[[yak:candidate 1 | urgent | a.php:1 | Bad severity.]]',
        '[[yak:candidate 1 | must_fix | ' . str_repeat('f', 301) . ' | Long file.]]',
        '[[yak:candidate 1 | must_fix | a.php:1 | ' . "\u{200B}" . ']]',
        '[[yak:proved 1 maybe]]',
        '[[yak:proved 7 traced]]',
        '[[yak:proving 7]]',
        '[[yak:candidates 5]]',
    ] as $text) {
        $this->progress->observe(reviewsG2Lead($text));
    }

    expect($this->progress->state()['prove'])->candidates->toBe([])->current->toBeNull()->total->toBe(3);

    $this->progress->observe(reviewsG2Lead('[[yak:candidate 1 | must_fix | a.php:1 | <img src=x onerror=alert(1)> @everyone #12 ' . str_repeat('x', 5000) . ']]'));
    $claim = $this->progress->state()['prove']['candidates'][0]['claim'];

    expect(mb_strlen($claim))->toBeLessThan(260)->and($claim)->not->toContain('<img')->and($claim)->not->toContain(' @everyone');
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
