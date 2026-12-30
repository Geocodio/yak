<?php

use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Services\DeepReview\FirstReviewStatus;
use App\Services\DeepReview\ReviewCheck;
use App\Support\TaskPageUrl;
use Tests\Support\ReviewJobWorld;

const REVIEW_RUNNING_LABELS = '**A deep check is running.** It runs because the first check found a problem that blocks the merge. Yak will add a second comment with findings it tried in the sandbox.';
const REVIEW_RUNNING_PLAIN = '**First check done. A deep check is still running** because the first check found a problem that blocks the merge. It checks its findings by running code, so it can take ten minutes or more. Watch *Yak check* on this pull request.';

/**
 * Approval is enforced, so the body after the status line carries the policy note.
 *
 * @param  array<string, mixed>  $context
 */
function reviewJobWithCheck(string $style = 'labels', array $context = []): ReviewJobWorld
{
    $world = new ReviewJobWorld(['pr_review_deep_enabled' => true, 'pr_review_comment_style' => $style], $context);
    $world->repository->setApproval(2, 'enforce', null);
    $world->findings = [ReviewJobWorld::finding()];

    return $world;
}

it('shows the review as a check and a status line from the start to the deep review', function (string $style, string $running, string $finished) {
    $world = reviewJobWithCheck($style);

    $world->run();

    [$create, $updates] = [$world->checkCreates, $world->checkUpdates];
    $posted = $world->reviews[0][3];
    expect($create)->toHaveCount(1)
        ->and($create[0])->toBe([12345, 'acme/widgets', [
            'name' => 'Yak check', 'head_sha' => 'abc123', 'status' => 'in_progress',
            'details_url' => TaskPageUrl::for($world->task),
            'output' => ['title' => 'Yak is checking it', 'summary' => 'The first check is running.'],
        ]])
        ->and($world->context()['review_check_run_id'])->toBe(8800)
        ->and($updates)->toHaveCount(2)
        ->and([$updates[0][2], $updates[1][2]])->toBe([8800, 8800])
        ->and($updates[0][3])->toMatchArray(['name' => 'Yak check', 'status' => 'in_progress', 'output' => ['title' => 'First check posted. Deep check running.', 'summary' => 'The first check is posted. The deeper check tests its findings by running code.']])
        ->and($updates[1][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])->toHaveKey('completed_at')
        ->and($updates[1][3]['output']['title'])->toBe('Done · 2 block merge')
        ->and($posted)->toStartWith($running . "\n\n")
        ->and($world->statusEdits)->toBe([[12345, 'acme/widgets', 42, 7001, $finished . substr($posted, strlen($running))]]);
    if ($style === 'labels') {
        expect($posted)->toBe($running . "\n\n" . $world->review()->deep_review['fast']['body']);
    }
})->with([
    'labels' => ['labels', REVIEW_RUNNING_LABELS, '**The deep check is finished.** See the next comment.'],
    'plain' => ['plain', REVIEW_RUNNING_PLAIN, '**First check.** The deep check is finished. See its result below.'],
]);

it('says on the status line and the check that the deep review did not finish', function (string $style, string $line) {
    $world = reviewJobWithCheck($style);
    $world->deep = ReviewJobWorld::result('s-deep', isError: true);

    $world->run();

    $last = end($world->checkUpdates);
    expect($world->statusEdits)->toHaveCount(1)
        ->and($world->statusEdits[0][3])->toBe(7001)
        ->and($world->statusEdits[0][4])->toStartWith($line . "\n\n")
        ->and($world->comments)->toHaveCount(1)
        ->and($world->checkUpdates)->toHaveCount(2)
        ->and($last[3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($last[3]['output']['title'])->toBe('First check posted. The deep check did not finish.');
})->with([
    'labels' => ['labels', '**The deep check did not finish.** This check stands alone.'],
    'plain' => ['plain', '**First check.** The deep check did not finish, so this check stands alone.'],
]);

it('completes the check right after the first review when no deep review runs', function () {
    $world = reviewJobWithCheck();
    $world->findings = [];

    $world->run();

    expect($world->checkUpdates)->toHaveCount(1)
        ->and($world->checkUpdates[0][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'success'])
        ->and($world->checkUpdates[0][3]['output']['title'])->toBe('Done · no problems found');
});

it('counts the questions of the deep review in the completed title', function () {
    $world = reviewJobWithCheck('plain');
    $world->findings = [ReviewJobWorld::finding(line: 13)];
    $world->deep = ReviewJobWorld::result('s-deep', ReviewJobWorld::deepReply([
        'severity' => 'should_fix', 'claim' => 'A retry may run twice.', 'outcome' => 'unproven', 'evidence' => '',
        'proof_command' => null, 'proof_output' => null, 'question' => 'Do two workers pick the job up?',
    ]));

    $world->run();

    expect(end($world->checkUpdates)[3]['output']['title'])->toBe('Done · 1 blocks merge, 1 question')
        ->and(end($world->checkUpdates)[3]['conclusion'])->toBe('neutral');
});

it('says on the check that the Claude usage limit stopped the review', function (string $pass) {
    $world = reviewJobWithCheck();
    $world->{$pass} = AgentRunResult::classifiedFailure(TaskStop::claudeAccountUnavailable(false, '', now()->addHours(2)->toImmutable()), 'usage_limit');

    $world->run();

    expect(end($world->checkUpdates)[3]['conclusion'])->toBe('neutral')
        ->and(end($world->checkUpdates)[3]['output']['title'])->toStartWith('Stopped at a usage limit, resets ');
})->with(['deep review' => 'deep', 'first review' => 'fast']);

it('completes the check once as neutral when the review job fails', function () {
    $world = reviewJobWithCheck();
    $world->fast = ReviewJobWorld::result('s-fast', isError: true);

    $world->run();
    $world->job()->failed(new RuntimeException('again'));

    expect($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->checkUpdates)->toHaveCount(1)
        ->and($world->checkUpdates[0][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($world->checkUpdates[0][3]['output']['title'])->toBe('Yak could not finish its check');
});

it('completes a running check when the job fails for good', function () {
    $world = reviewJobWithCheck(context: ['review_check_run_id' => 8800]);

    $world->job()->failed(new RuntimeException('The job timed out.'));

    expect($world->checkUpdates)->toHaveCount(1)
        ->and($world->checkUpdates[0][2])->toBe(8800)
        ->and($world->checkUpdates[0][3])->toMatchArray(['status' => 'completed', 'conclusion' => 'neutral'])
        ->and($world->checkUpdates[0][3]['output']['title'])->toBe('Yak could not finish its check')
        ->and($world->context()['review_check_completed'])->toBeTrue();
});

it('leaves the check alone when the job fails for good and there is nothing to complete', function (bool $deepEnabled, array $context) {
    $world = new ReviewJobWorld(['pr_review_deep_enabled' => $deepEnabled], $context);

    $world->job()->failed(new RuntimeException('The job timed out.'));

    expect($world->checkUpdates)->toBe([])->and($world->checkCreates)->toBe([]);
})->with([
    'already completed' => [true, ['review_check_run_id' => 8800, 'review_check_completed' => true]],
    'deep review off' => [false, []],
]);

it('creates no check for a repository with the deep review off, even when the review fails', function () {
    $world = new ReviewJobWorld;
    $world->fast = ReviewJobWorld::result('s-fast', isError: true);

    $world->run();

    expect($world->checkCreates)->toBe([])->and($world->checkUpdates)->toBe([]);
});

it('reviews anyway when GitHub will not show the check', function (int|Throwable|null $checkRunId, bool $canUpdate, int $updates) {
    $world = reviewJobWithCheck('plain');
    $world->checkRunId = $checkRunId;
    $world->checkUpdateWorks = $canUpdate;

    $world->run();

    $hasCheck = $checkRunId === 8800;
    expect($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->review()->deep_review['status'])->toBe('done')
        ->and($world->reviews)->toHaveCount(2)
        ->and($world->checkCreates)->toHaveCount(1)
        ->and($world->checkUpdates)->toHaveCount($updates)
        // Without a check the status line does not send the reader to one.
        ->and(strstr($world->reviews[0][3], "\n\n", true))->toBe($hasCheck ? REVIEW_RUNNING_PLAIN : str_replace(' Watch *Yak check* on this pull request.', '', REVIEW_RUNNING_PLAIN));
})->with([
    'the app may not create checks' => [null, true, 0],
    'creating fails' => [fn () => new RuntimeException('GitHub is down'), true, 0],
    'updating fails' => [8800, false, 2],
]);

it('changes nothing else when the status line cannot be edited', function () {
    $world = reviewJobWithCheck();
    $world->statusEditWorks = false;

    $world->run();

    expect($world->statusEdits)->toHaveCount(1)
        ->and($world->review()->deep_review['status'])->toBe('done')
        ->and($world->review()->github_review_id)->toBe(7002)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->comments)->toBe([]);
});

it('completes the check of an earlier attempt after the deep review of a retry', function () {
    $world = reviewJobWithCheck(context: ['review_check_run_id' => 8800]);
    $world->fast = null;
    $world->postedReview(['deep_review' => ReviewJobWorld::pendingPlan()]);

    $world->run();

    expect($world->checkCreates)->toBe([])
        ->and($world->checkUpdates)->toHaveCount(1)
        ->and($world->checkUpdates[0][2])->toBe(8800)
        ->and($world->checkUpdates[0][3]['status'])->toBe('completed');
});

it('completes the check of a retried job whose deep review was already done', function () {
    $world = reviewJobWithCheck(context: ['review_check_run_id' => 8800]);
    $world->fast = null;
    $world->postedReview(['deep_review' => ['status' => 'done', 'should_run' => true, 'tally' => ['blocking' => 1, 'should_fix' => 0, 'questions' => 0]]]);

    $world->run();

    expect($world->checkUpdates)->toHaveCount(1)
        ->and($world->checkUpdates[0][3]['output']['title'])->toBe('Done · 1 blocks merge');
});

it('still completes the check when something throws after the deep review posted', function () {
    $world = reviewJobWithCheck();
    $status = mock(FirstReviewStatus::class);
    $status->shouldReceive('finish')->once()->andThrow(new RuntimeException('something after the post'));
    $status->shouldReceive('finish');
    app()->instance(FirstReviewStatus::class, $status);

    $world->run();

    expect($world->review()->deep_review['status'])->toBe('done')
        ->and(end($world->checkUpdates)[3]['status'])->toBe('completed')
        ->and(end($world->checkUpdates)[3]['output']['title'])->toBe('Done · 2 block merge')
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('starts no check and keeps the context when the repository settings cannot be read', function () {
    $world = reviewJobWithCheck();
    $repository = Mockery::mock(Repository::class)->makePartial();
    $repository->shouldReceive('settings')->andThrow(new RuntimeException('config unreadable'));
    $metadata = ['head_sha' => 'abc123'];

    app(ReviewCheck::class)->start($world->task, $repository, $metadata);

    expect($metadata)->toBe(['head_sha' => 'abc123'])->and($world->checkCreates)->toBe([]);
});
