<?php

use App\Enums\SteeringMode;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\SteeringText;

it('carries no person line on a drained CI result', function () {
    $task = YakTask::factory()->create(['source' => 'slack']);
    $message = PendingSteeringMessage::queueFor($task, 'CI failed on the pull request.', 'ci');

    $text = PendingSteeringMessage::renderForTurn(collect([$message]), Thread::query()->find($task->thread_id));

    expect($text)->toBe('- CI failed on the pull request.');
});

it('gives a channel message steered mid-turn the same speaker line as when it is drained', function (string $source, ?string $authorName) {
    $task = YakTask::factory()->create(['source' => $source]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $message = PendingSteeringMessage::queueFor($task, 'Please also cover the empty state.', $source, authorName: $authorName, mode: SteeringMode::Steer);

    $steered = SteeringText::for($thread, $message);
    $drained = PendingSteeringMessage::renderForTurn(collect([$message]), $thread);

    expect($steered)->toBe($drained)
        ->and($steered)->toStartWith('[Yak: steer from');
})->with([
    'slack' => ['slack', 'Jonas Lund'],
    'linear' => ['linear', 'Sam Example'],
    'github' => ['github_review', 'reviewer-without-account'],
]);
