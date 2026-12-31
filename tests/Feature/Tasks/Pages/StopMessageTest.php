<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Tasks\StopMessage;
use Carbon\CarbonImmutable;

function tasksG6Stop(StopKind $kind): TaskStop
{
    return new TaskStop($kind, 'Summary.', 'detail', $kind === StopKind::NeedsYou ? 'your answer' : null);
}

it('gives each destination the next step that fits it', function (string $source, StopKind $kind, string $sourceStep, string $directStep) {
    $task = YakTask::factory()->create(['source' => $source, 'repo' => Repository::factory()->create()->slug, 'external_url' => 'https://linear.app/acme/issue/ENG-1']);
    $url = route('threads.show', Thread::query()->find($task->thread_id));
    $stop = tasksG6Stop($kind);

    expect(StopMessage::forSourceChannel($task, $stop))->toBe("Summary.\n\n" . str_replace('%url%', $url, $sourceStep))
        ->and(StopMessage::forDirectMessage($task, $stop))->toBe("Summary.\n\n" . str_replace('%url%', $url, $directStep));
})->with(function () {
    $retrying = 'Yak picks it back up on its own. Nothing needed from you.';
    $retry = 'Press Retry on the thread, or write a note there, and Yak will try again: %url%';
    $write = 'Write your answer on the thread and Yak will try again: %url%';

    return [
        'slack stopped' => ['slack', StopKind::YakStopped, 'Reply here and Yak will try again. Details: %url%', $retry],
        'slack needs you' => ['slack', StopKind::NeedsYou, 'Reply here with your answer and Yak will try again.', $write],
        'linear stopped' => ['linear', StopKind::YakStopped, 'Reply here and Yak will try again. Details: %url%', 'Reply in the Linear issue to try again: https://linear.app/acme/issue/ENG-1'],
        'linear needs you' => ['linear', StopKind::NeedsYou, 'Reply here with your answer and Yak will try again.', 'Reply in the Linear issue with your answer to try again: https://linear.app/acme/issue/ENG-1'],
        'dashboard stopped' => ['dashboard', StopKind::YakStopped, $retry, $retry],
        'dashboard needs you' => ['dashboard', StopKind::NeedsYou, $write, $write],
        'github stopped' => ['github', StopKind::YakStopped, $retry, $retry],
        'slack retrying' => ['slack', StopKind::YakRetrying, $retrying, $retrying],
        'email retrying' => ['email', StopKind::YakRetrying, $retrying, $retrying],
    ];
});

it('never says reply here in a direct message about a Linear task without an issue link', function () {
    $task = YakTask::factory()->create(['source' => 'linear', 'external_url' => null]);

    expect(StopMessage::forDirectMessage($task, tasksG6Stop(StopKind::YakStopped)))
        ->not->toContain('Reply here')
        ->toContain('Press Retry on the thread, or write a note there');
});

it('takes replies on linear and slack only', function (string $source, bool $takesReplies) {
    expect(StopMessage::acceptsReplies(YakTask::factory()->make(['source' => $source])))->toBe($takesReplies);
})->with([['slack', true], ['linear', true], ['email', false]]);

it('words a size limit for every destination', function () {
    $stop = TaskStop::sizeLimit('detail');

    expect(StopMessage::forSourceChannel(YakTask::factory()->create(['source' => 'slack']), $stop))
        ->toEndWith('Reply here to let Yak continue from where it stopped, or with a narrower scope.')
        ->and(StopMessage::forSourceChannel(YakTask::factory()->create(['source' => 'email']), $stop))
        ->toContain('Write a narrower scope on the thread and Yak will try again: ');
});

it('says review for a review, run for a setup run and gives a reference when there is no page', function () {
    $review = YakTask::factory()->create(['source' => 'github', 'mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => 7]);
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $setup = YakTask::factory()->create(['source' => 'dashboard', 'mode' => TaskMode::Setup, 'repo' => 'acme/widgets']);
    $orphan = YakTask::factory()->create(['source' => 'dashboard', 'thread_id' => null]);
    $stop = tasksG6Stop(StopKind::YakStopped);

    expect(StopMessage::forDirectMessage($review, $stop))
        ->toBe("Summary.\n\nPress Retry on the review, or write a note there, and Yak will try again: " . route('pr-reviews.for-pr', ['acme/widgets', 7]) . '#run-' . $review->public_id)
        ->and(StopMessage::forDirectMessage($setup, $stop))
        ->toBe("Summary.\n\nPress Retry on the run, or write a note there, and Yak will try again: " . route('repos.runs.show', [$repository, $setup]))
        ->and(StopMessage::forDirectMessage($orphan, $stop))
        ->toBe("Summary.\n\nPress Retry on the thread, or write a note there, and Yak will try again. Yak reference: `{$orphan->public_id}`");
});

it('tells a public pull request how to check again after the usage limit, with a reference and no link', function () {
    $review = YakTask::factory()->create(['source' => 'github', 'mode' => TaskMode::Review, 'repo' => 'acme/public-widgets', 'pr_number' => 7]);
    $stop = TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::now('UTC')->addMinutes(30));

    expect(StopMessage::forSourceChannel($review, $stop))
        ->toBe("Yak's Claude account hit its usage limit, so Yak stopped before finishing. The limit resets at " . now('UTC')->addMinutes(30)->format('H:i') . " UTC.\n\nYak won't start again by itself. Once the limit resets, comment `/yak check` on the pull request to check again. Yak reference: `{$review->public_id}`");
});
