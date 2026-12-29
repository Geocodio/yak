<?php

use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\ClaudeAuthException;
use App\Models\PrReviewCandidate;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Services\DeepReview\DeepReviewPlanner;
use App\Services\DeepReview\DeepReviewPrompts;
use App\Services\DeepReview\DeepReviewPublisher;
use Carbon\CarbonImmutable;
use Tests\Support\ReviewJobWorld;

function reviewJobWithDeepPass(): ReviewJobWorld
{
    $world = new ReviewJobWorld(['pr_review_deep_enabled' => true]);
    $world->findings = [ReviewJobWorld::finding()];

    return $world;
}

it('runs the deep pass after the first review when it finds a problem that blocks the merge', function () {
    config()->set('yak.max_turns', 123);
    config()->set('yak.pr_review.default_path_excludes', ['vendor/**', '*.min.js', '**/*.min.js']);
    $world = reviewJobWithDeepPass();
    $world->numstat = "10\t2\tapp/Foo.php\x00-\t-\tpublic/logo.png\x005\t5\tvendor/lib.php\x00";

    $world->run();

    [$fast, $deep] = $world->agent->calls;
    $task = $world->task->fresh();
    $review = $world->review();
    expect($world->agent->calls)->toHaveCount(2)
        ->and($fast->agents)->toBe([])
        ->and($deep->model)->toBe(config('yak.pr_review.deep.lead_model'))
        ->and($deep->resumeSessionId)->toBeNull()
        ->and($deep->timeoutSeconds)->toBeGreaterThan(3400)->toBeLessThanOrEqual(3600 - 180)
        ->and($deep->prompt)->toContain('about ' . max(5, intdiv($deep->timeoutSeconds, 60) - 5) . ' minutes and 123 steps of your own')
        ->and($deep->agents['review-logic']['prompt'])->toContain('**Title:** Retry', 'Null check missing.')
        ->and($world->reviews)->toHaveCount(2)
        ->and($review->github_review_id)->toBe(7002)
        ->and($review->deep_review['status'])->toBe('done')
        ->and($review->deep_review['fast_github_review_id'])->toBe(7001)
        ->and($review->deep_review['reasons'][0]['code'])->toBe('must_fix')
        ->and($review->deep_review['fast']['summary'])->toBe('Adds retry.')
        ->and($review->deep_review['fast']['findings'])->toBe([[
            'number' => 1, 'file' => 'app/Foo.php', 'line' => 12, 'severity' => 'must_fix',
            'category' => 'Correctness', 'body' => 'Null check missing.', 'comment_id' => 7101,
        ]])
        ->and($review->pipeline['decision']['ran'])->toBeTrue()
        ->and($review->pipeline['decision']['skip'])->toBe('')
        ->and($review->pipeline['decision']['reasons'])->toBe(array_column($review->deep_review['reasons'], 'text'))
        ->and(PrReviewCandidate::where('pr_review_id', $review->id)->count())->toBe(1)
        ->and(TaskRun::where('kind', TaskRunKind::ReviewDeep)->count())->toBe(1)
        ->and(TaskRun::where('kind', TaskRunKind::Review)->sole())
        ->lines_added->toBe(10)->lines_removed->toBe(2)->files_changed->toBe(2)->commits->toBe(0)
        ->and($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toEndWith(', deep review done')
        ->and($task->session_id)->toBe('s-fast')
        ->and((float) $task->cost_usd)->toBe(0.5);

    // The workspace is reset before the diff for the specialists is written.
    $commands = collect($world->commands);
    $reset = $commands->search(fn (string $command): bool => str_contains($command, "git reset --hard 'abc123'") && str_contains($command, 'git clean -fd'));
    $diff = $commands->search(fn (string $command): bool => str_contains($command, DeepReviewPrompts::DIFF_PATH));
    expect($reset)->toBeInt()
        ->and($diff)->toBeGreaterThan($reset)
        ->and($commands[$diff])->toContain('mkdir -p', "git diff 'def456'...'abc123' -- '.' ':(exclude,glob)vendor/**'", "':(exclude,glob)*.min.js' ':(exclude,glob)**/*.min.js'", "> '" . DeepReviewPrompts::DIFF_PATH . "'");
});

it('stores the lead and its specialists on the pipeline while the deep run streams', function () {
    $world = reviewJobWithDeepPass();
    foreach (file(base_path('tests/Fixtures/deep-review/specialists-stream.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
        $line = json_decode($raw, true);
        if (! isset($line['fixture'])) {
            $world->deepStream[] = $line;
        }
    }
    $world->deepStream[] = ['type' => 'assistant', 'message' => ['id' => 'm-merge', 'model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 1, 'output_tokens' => 9], 'content' => [['type' => 'text', 'text' => 'Merging.']]]];

    $world->run();

    $deep = $world->review()->pipeline['deep'];
    expect(TaskRun::where('kind', TaskRunKind::ReviewDeep)->sole()->part_usage)
        ->toBe(['merge' => ['claude-opus-5-5' => ['input' => 1, 'output' => 9, 'cache_read' => 0, 'cache_creation' => 0]]])
        ->and($deep['state'])->toBe('done')
        ->and($deep['finished_at'])->not->toBeNull()
        ->and($deep['cost_usd'])->toBe(0.25)
        ->and($deep['lead']['model'])->toBe(config('yak.pr_review.deep.lead_model'))
        ->and($deep['lead']['steps'])->toBe(5)
        ->and(array_column($deep['agents'], 'state', 'id'))->toBe(['toolu_logic_1' => 'done', 'toolu_logic_2' => 'failed', 'toolu_tests_1' => 'done'])
        ->and($world->review()->pipeline['first'])->not->toBeNull();
});

it('holds an approval while the deep review of a large change runs', function () {
    $world = reviewJobWithDeepPass()->enforceApproval();
    $world->findings = [];
    $world->numstat = "1500\t0\tapp/Foo.php\x003000\t0\ttests/FooTest.php\x00";
    $world->deep = new RuntimeException('stop here');

    $world->run();

    [, , , $body, $event] = $world->reviews[0];
    expect($event)->toBe('COMMENT')
        ->and($body)->toStartWith('**A deep review is running.** It runs because the change is large')
        ->toContain('Yak will add a second review with sandbox-checked findings.', 'Decision: COMMENT.', 'A deep review is still running.')
        ->and($world->review()->pipeline['decision']['changed_lines'])->toBe(1500)
        ->and($world->review()->deep_review['fast']['decision']['candidate'])->toBe('COMMENT');
});

it('keeps a request for changes while the deep review runs', function () {
    $world = reviewJobWithDeepPass();
    $world->repository->setApproval(2, 'enforce', null);
    $world->deep = new RuntimeException('stop here');

    $world->run();

    [, , , $body, $event] = $world->reviews[0];
    expect($event)->toBe('REQUEST_CHANGES')
        ->and($body)->toStartWith('**A deep review is running.** It runs because the first review found a problem that blocks the merge.')
        ->toContain('Decision: REQUEST_CHANGES.')->not->toContain('A deep review is still running.')
        ->and($world->review()->deep_review['fast']['decision']['event'])->toBe('REQUEST_CHANGES');
});

it('posts the first review alone when the deep review cannot be planned, and never approves then', function (string $approval, string $event) {
    $world = reviewJobWithDeepPass();
    if ($approval === 'would approve') {
        $world->enforceApproval();
        $world->findings = [];
    } elseif ($approval === 'would ask for changes') {
        $world->repository->setApproval(2, 'enforce', null);
    }
    $planner = mock(DeepReviewPlanner::class);
    $planner->shouldReceive('plan')->andThrow(new RuntimeException('classifier down'));
    app()->instance(DeepReviewPlanner::class, $planner);

    $world->run();

    $review = $world->review();
    $isHeld = $approval === 'would approve';
    expect($world->agent->calls)->toHaveCount(1)
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->reviews[0][4])->toBe($event)
        ->and($world->reviews[0][3])->not->toContain($approval === 'off' ? 'deep review' : 'deep review is running')
        ->and(str_contains($world->reviews[0][3], 'The deep review could not be planned. Approval is held.'))->toBe($isHeld)
        ->and(in_array('The deep review could not be planned. Approval is held.', $review->risk_assessment['reasons'], true))->toBe($isHeld)
        ->and($review->deep_review)->toBeNull()
        ->and($review->pipeline['decision']['ran'])->toBeFalse()
        ->and($review->pipeline['decision']['skip'])->toBe('planner_failed')
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);

    if ($isHeld) {
        expect($review->risk_assessment['candidate'])->toBe('COMMENT')
            ->and($world->reviews[0][3])->toContain('Decision: COMMENT.');
    }
})->with([
    'would approve' => ['would approve', 'COMMENT'],
    'would ask for changes' => ['would ask for changes', 'REQUEST_CHANGES'],
    'approval off' => ['off', 'COMMENT'],
]);

it('plans and runs no deep pass when the repository has it off', function () {
    $world = new ReviewJobWorld;
    $world->findings = [ReviewJobWorld::finding()];

    $world->run();

    $run = TaskRun::where('yak_task_id', $world->task->id)->sole();
    expect($world->agent->calls)->toHaveCount(1)
        ->and(implode("\n", $world->commands))->not->toContain('numstat')
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->reviews[0][3])->not->toContain('deep review')
        ->and($world->review()->deep_review)->toBeNull()
        ->and($world->review()->pipeline['decision']['skip'])->toBe('repository_off')
        ->and($world->task->fresh()->result_summary)->not->toContain('deep review')
        ->and($world->statusEdits)->toBe([])
        ->and($world->checkCreates)->toBe([])
        ->and($world->checkUpdates)->toBe([])
        ->and($world->context())->not->toHaveKey('review_check_run_id')
        ->and($run->kind)->toBe(TaskRunKind::Review)
        ->and($run->teardown_ms)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull();
});

it('records why no deep pass ran when nothing calls for one', function () {
    $world = reviewJobWithDeepPass();
    $world->findings = [];

    $world->run();

    $pipeline = $world->review()->pipeline;
    expect($world->agent->calls)->toHaveCount(1)
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->review()->deep_review)->toBeNull()
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($pipeline['decision']['ran'])->toBeFalse()
        ->and($pipeline['decision']['skip'])->toBe('no_trigger')
        ->and($pipeline['decision']['reasons'])->toBe([])
        ->and($pipeline['decision']['large_change_lines'])->toBe((int) config('yak.pr_review.deep.large_change_lines'))
        ->and($pipeline['first']['steps'])->toBe(4)
        ->and($pipeline['first']['cost_usd'])->toBe(0.25)
        ->and($pipeline['first']['started_at'])->toBe(now()->toIso8601String())
        ->and($pipeline['first']['finished_at'])->toBe(now()->toIso8601String())
        ->and($pipeline['posted_first_at'])->toBe(now()->toIso8601String())
        ->and($pipeline['first_tally'])->toBe(['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0]);
});

it('runs the deep pass when the first reviewer asks for it', function () {
    $world = reviewJobWithDeepPass();
    $world->findings = [];
    $world->fast = ReviewJobWorld::result('s-fast', "Looks fine.\n\n## Deep review\nyes");

    $world->run();

    expect($world->agent->calls)->toHaveCount(2)
        ->and($world->review()->deep_review['reasons'][0]['code'])->toBe('fast_pass_asked');
});

it('reads the deep result from the reply, wrapped in prose and a fence, and never from a sandbox file', function () {
    $world = reviewJobWithDeepPass();
    $world->deep = ReviewJobWorld::result('s-deep', "Here is the result.\n\n```json\n" . ReviewJobWorld::deepReply() . "\n```\n");

    $world->run();

    expect($world->review()->deep_review['status'])->toBe('done')
        ->and(array_filter($world->commands, fn (string $command): bool => str_contains($command, 'cat ')))->toBe([]);
});

it('keeps the first review and succeeds when the deep run fails', function (AgentRunResult|Throwable $outcome, string $failure, string $kind, ?string $resetsAt) {
    $world = reviewJobWithDeepPass();
    $world->deep = $outcome;

    $world->run();

    $task = $world->task->fresh();
    $review = $world->review();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->error_log)->toBeNull()
        ->and($task->result_summary)->toEndWith(', deep review failed')
        ->and($world->reviews)->toHaveCount(1)
        ->and($review->github_review_id)->toBe(7001)
        ->and($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure'])->toBe($failure)
        ->and($review->deep_review['failure_kind'])->toBe($kind)
        ->and($review->deep_review['resets_at'])->toBe($resetsAt)
        ->and($world->comments)->toHaveCount(1)
        ->and($world->comments[0])->toContain('The deep review did not finish.')->not->toContain('internal detail')
        ->and(TaskRun::where('kind', TaskRunKind::ReviewDeep)->sole()->finished_at)->not->toBeNull();

    if ($kind === 'usage_limit') {
        expect(TaskLog::where('yak_task_id', $task->id)->where('message', 'like', 'Deep review%failed')->pluck('level')->unique()->all())->toBe(['info']);
    }
})->with([
    'the run fails' => [fn () => AgentRunResult::failure('boom: internal detail', ''), 'The agent run failed.', 'other', null],
    'the run times out' => [fn () => AgentRunResult::failure('The agent run timed out after 600 seconds', '{}'), 'The agent run timed out.', 'timeout', null],
    'the Claude usage limit' => [fn () => AgentRunResult::classifiedFailure(TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-17 14:00:00', 'UTC')), 'usage_limit'), "Yak's Claude account hit its usage limit, so Yak stopped before finishing. The limit resets at 14:00 UTC on 17 December 2026.", 'usage_limit', '2026-12-17T14:00:00+00:00'],
    'the reply holds no result' => [fn () => ReviewJobWorld::result('s-deep', 'I could not finish.'), 'The deep review did not return a valid result.', 'output', null],
    'the result is invalid' => [fn () => ReviewJobWorld::result('s-deep', '{"version": 9}'), 'The deep review did not return a valid result.', 'output', null],
    'Claude cannot sign in' => [fn () => new ClaudeAuthException('token expired'), 'Claude could not sign in.', 'other', null],
]);

it('succeeds when the comment about a failed deep review cannot be posted', function () {
    $world = reviewJobWithDeepPass();
    $world->deep = ReviewJobWorld::result('s-deep', 'nothing');
    $world->commentFails = true;

    $world->run();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->review()->deep_review['status'])->toBe('failed');
});

it('never turns a posted deep review into a failure when something throws after the post', function () {
    $world = reviewJobWithDeepPass();
    $publisher = mock(DeepReviewPublisher::class);
    $publisher->shouldReceive('publish')->once()->andReturnUsing(function ($review): void {
        $review->update(['deep_review' => [...$review->deep_review, 'status' => 'done']]);

        throw new RuntimeException('dispatch failed after the post');
    });
    app()->instance(DeepReviewPublisher::class, $publisher);

    $world->run();

    expect($world->review()->deep_review['status'])->toBe('done')
        ->and($world->comments)->toBe([])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('names an optional-when rule for every specialist that can be optional', function () {
    foreach (['performance', 'data', 'deployment', 'compatibility'] as $name) {
        expect(config("yak.pr_review.deep.specialists.{$name}.optional_when"))->toBeString()->not->toBeEmpty();
    }
});
