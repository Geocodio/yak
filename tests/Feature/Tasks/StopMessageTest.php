<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Tasks\StopMessage;
use Carbon\CarbonImmutable;

function stopFor(StopKind $kind): TaskStop
{
    return new TaskStop($kind, 'Summary.', 'detail', $kind === StopKind::NeedsYou ? 'your answer' : null);
}

dataset('next steps', function () {
    $retrying = 'Yak picks it back up on its own. Nothing needed from you.';

    return [
        'slack stopped' => ['slack', StopKind::YakStopped, 'Reply here and Yak will try again. Details: %url%', 'Press Retry on the thread, or write a note there, and Yak will try again: %url%'],
        'slack needs you' => ['slack', StopKind::NeedsYou, 'Reply here with your answer and Yak will try again.', 'Write your answer on the thread and Yak will try again: %url%'],
        'linear stopped' => ['linear', StopKind::YakStopped, 'Reply here and Yak will try again. Details: %url%', 'Reply in the Linear issue to try again: https://linear.app/acme/issue/ENG-1'],
        'linear needs you' => ['linear', StopKind::NeedsYou, 'Reply here with your answer and Yak will try again.', 'Reply in the Linear issue with your answer to try again: https://linear.app/acme/issue/ENG-1'],
        'dashboard stopped' => ['dashboard', StopKind::YakStopped, 'Press Retry on the thread, or write a note there, and Yak will try again: %url%', 'Press Retry on the thread, or write a note there, and Yak will try again: %url%'],
        'dashboard needs you' => ['dashboard', StopKind::NeedsYou, 'Write your answer on the thread and Yak will try again: %url%', 'Write your answer on the thread and Yak will try again: %url%'],
        'github stopped' => ['github', StopKind::YakStopped, 'Press Retry on the thread, or write a note there, and Yak will try again: %url%', 'Press Retry on the thread, or write a note there, and Yak will try again: %url%'],
        'slack retrying' => ['slack', StopKind::YakRetrying, $retrying, $retrying],
        'email retrying' => ['email', StopKind::YakRetrying, $retrying, $retrying],
    ];
});

test('each destination gets the next step that fits it', function (string $source, StopKind $kind, string $sourceStep, string $directStep) {
    $task = YakTask::factory()->create(['source' => $source, 'repo' => Repository::factory()->create()->slug, 'external_url' => 'https://linear.app/acme/issue/ENG-1']);
    $url = route('threads.show', Thread::query()->find($task->thread_id));
    $stop = stopFor($kind);

    expect(StopMessage::forSourceChannel($task, $stop))->toBe("Summary.\n\n" . str_replace('%url%', $url, $sourceStep))
        ->and(StopMessage::forDirectMessage($task, $stop))->toBe("Summary.\n\n" . str_replace('%url%', $url, $directStep));
})->with('next steps');

test('a Linear direct message never says reply here', function () {
    $task = YakTask::factory()->create(['source' => 'linear', 'external_url' => null]);

    expect(StopMessage::forDirectMessage($task, stopFor(StopKind::YakStopped)))
        ->not->toContain('Reply here')
        ->toContain('Press Retry on the thread, or write a note there');
});

test('only linear and slack accept replies', function () {
    expect(StopMessage::acceptsReplies(YakTask::factory()->make(['source' => 'slack'])))->toBeTrue()
        ->and(StopMessage::acceptsReplies(YakTask::factory()->make(['source' => 'linear'])))->toBeTrue()
        ->and(StopMessage::acceptsReplies(YakTask::factory()->make(['source' => 'email'])))->toBeFalse();
});

test('a size limit reads naturally on every destination', function () {
    $stop = TaskStop::sizeLimit('detail');
    $slack = YakTask::factory()->create(['source' => 'slack']);
    $email = YakTask::factory()->create(['source' => 'email']);

    expect(StopMessage::forSourceChannel($slack, $stop))->toEndWith('Reply here to let Yak continue from where it stopped, or with a narrower scope.')
        ->and(StopMessage::forSourceChannel($email, $stop))->toContain('Write a narrower scope on the thread and Yak will try again: ');
});

test('a review says review and a setup run says run', function () {
    $review = YakTask::factory()->create(['source' => 'github', 'mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => 7]);
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $setup = YakTask::factory()->create(['source' => 'dashboard', 'mode' => TaskMode::Setup, 'repo' => 'acme/widgets']);

    expect(StopMessage::forDirectMessage($review, stopFor(StopKind::YakStopped)))
        ->toBe("Summary.\n\nPress Retry on the review, or write a note there, and Yak will try again: " . route('pr-reviews.for-pr', ['acme/widgets', 7]) . '#run-' . $review->public_id)
        ->and(StopMessage::forDirectMessage($setup, stopFor(StopKind::YakStopped)))
        ->toBe("Summary.\n\nPress Retry on the run, or write a note there, and Yak will try again: " . route('repos.runs.show', [$repository, $setup]));
});

test('a task with no page gets the step without a link or a reference', function () {
    $task = YakTask::factory()->create(['source' => 'dashboard', 'thread_id' => null]);

    expect(StopMessage::forDirectMessage($task, stopFor(StopKind::YakStopped)))
        ->toBe("Summary.\n\nPress Retry on the thread, or write a note there, and Yak will try again.");
});

test('a review stopped by the Claude usage limit says so on a public pull request, with its reference and no link', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00:00', 'UTC'));
    $review = YakTask::factory()->create(['source' => 'github', 'mode' => TaskMode::Review, 'repo' => 'acme/public-widgets', 'pr_number' => 7]);
    $stop = TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-16 12:30:00', 'UTC'));

    expect(StopMessage::forSourceChannel($review, $stop))
        ->toBe("Yak's Claude account hit its usage limit, so Yak stopped before finishing. The limit resets at 12:30 UTC.\n\nYak won't start again by itself. Once the limit resets, comment `/yak review` on the pull request to run the review again. Yak reference: `{$review->public_id}`");
});

test('the Claude account stop names a rejected account, a reset later today, a reset on another day, or no reset', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00:00', 'UTC'));

    expect(TaskStop::claudeAccountUnavailable(true, 'detail')->summary)->toBe("Claude rejected Yak's account, so Yak stopped before finishing.")
        ->and(TaskStop::claudeAccountUnavailable(false, 'detail')->summary)->toBe("Yak's Claude account hit its usage limit, so Yak stopped before finishing.")
        ->and(TaskStop::claudeAccountUnavailable(false, 'detail', CarbonImmutable::parse('2026-12-16 12:30:00', 'UTC'))->summary)->toEndWith('The limit resets at 12:30 UTC.')
        ->and(TaskStop::claudeAccountUnavailable(false, 'detail', CarbonImmutable::parse('2026-12-19 01:00:00', 'UTC'))->summary)->toEndWith('The limit resets on Sat 19 Dec at 01:00 UTC.');
});
