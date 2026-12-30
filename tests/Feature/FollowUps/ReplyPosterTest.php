<?php

use App\Channels\GitHub\AppService;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\ReviewReplyPoster;
use Mockery\MockInterface;

beforeEach(fn () => config()->set('yak.channels.github.installation_id', 77));

function followupsRepliedTask(array $attributes = []): YakTask
{
    return YakTask::factory()->awaitingCi()->create([
        'repo' => 'acme/web',
        'description' => "Inline comments:\n\n- [c:101] app/Foo.php:7 — why a queue here?\n- [c:102] app/Bar.php:3 — rename this",
        'review_replies' => [101 => 'Because the upload is slow.', 102 => 'Renamed.'],
        ...$attributes,
    ]);
}

function followupsReplyLogs(YakTask $task): array
{
    return TaskLog::where('yak_task_id', $task->id)->orderBy('id')->pluck('message')->all();
}

it('replies on each comment thread', function () {
    $github = $this->mock(AppService::class);
    $github->shouldReceive('replyToReviewComment')->once()->with(77, 'acme/web', 9, 101, 'Because the upload is slow.')->andReturn(['id' => 1]);
    $github->shouldReceive('replyToReviewComment')->once()->with(77, 'acme/web', 9, 102, 'Renamed.')->andReturn(['id' => 2]);
    $github->shouldNotReceive('commentOnPullRequest');
    $task = followupsRepliedTask();

    expect(app(ReviewReplyPoster::class)->post($task, 'acme/web', 9))->toBe(2)
        ->and(followupsReplyLogs($task))->toBe(['Replied on review comment', 'Replied on review comment']);
});

it('quotes the original in a pull request comment when the thread reply fails', function () {
    $github = $this->mock(AppService::class);
    $github->shouldReceive('replyToReviewComment')->once()->with(77, 'acme/web', 9, 101, 'Because the upload is slow.')->andThrow(new RuntimeException('gone'));
    $github->shouldReceive('replyToReviewComment')->once()->with(77, 'acme/web', 9, 102, 'Renamed.')->andReturn(['id' => 2]);
    $github->shouldReceive('commentOnPullRequest')->once()->withArgs(fn (int $installation, string $repo, int $number, string $body): bool => $installation === 77
        && $number === 9
        && str_contains($body, '> app/Foo.php:7 — why a queue here?')
        && str_contains($body, 'Because the upload is slow.'))->andReturn(true);
    $task = followupsRepliedTask();

    expect(app(ReviewReplyPoster::class)->post($task, 'acme/web', 9))->toBe(2)
        ->and(followupsReplyLogs($task))->toBe(['Thread reply failed; posted as a PR comment', 'Replied on review comment']);
});

it('keeps going and logs when the fallback comment fails too', function (Closure $fallback) {
    $github = $this->mock(AppService::class, function (MockInterface $mock) use ($fallback): void {
        $mock->shouldReceive('replyToReviewComment')->twice()->andThrow(new RuntimeException('nope'));
        $fallback($mock->shouldReceive('commentOnPullRequest')->twice());
    });
    $task = followupsRepliedTask();

    expect(app(ReviewReplyPoster::class)->post($task, 'acme/web', 9))->toBe(0)
        ->and(followupsReplyLogs($task))->toBe(['Review reply could not be posted', 'Review reply could not be posted']);
})->with([
    'GitHub refuses it' => [fn () => fn ($expectation) => $expectation->andReturn(false)],
    'it throws' => [fn () => fn ($expectation) => $expectation->andThrow(new RuntimeException('also nope'))],
]);

it('sends nothing when a reply may not or cannot be posted', function (array $attributes, int $installationId, array $logs) {
    config()->set('yak.channels.github.installation_id', $installationId);
    $github = $this->mock(AppService::class);
    $github->shouldNotReceive('replyToReviewComment');
    $github->shouldNotReceive('commentOnPullRequest');
    $task = followupsRepliedTask($attributes);

    expect(app(ReviewReplyPoster::class)->post($task, 'acme/web', 9))->toBe(0)
        ->and(followupsReplyLogs($task))->toBe($logs);
})->with([
    'no replies' => [['review_replies' => null], 77, []],
    'a comment id that is not in the review' => [['review_replies' => [555 => 'Answer.']], 77, ['Review reply skipped: comment id not in the review']],
    'no installation id' => [[], 0, ['Review replies skipped: no GitHub installation id']],
]);
