<?php

use App\Models\PendingSteeringMessage;
use App\Models\User;
use App\Services\Threads\Holds\HoldAnswerers;

/** @param  array<string, mixed>  $attributes */
function tasksG5Waiting(array $attributes = []): PendingSteeringMessage
{
    return (new PendingSteeringMessage)->forceFill(['source' => 'dashboard', 'author_user_id' => 7, ...$attributes]);
}

it('lets only the person who wrote a waiting message change its text', function () {
    expect(tasksG5Waiting()->canEditTextBy((new User)->forceFill(['id' => 7])))->toBeTrue()
        ->and(tasksG5Waiting()->canEditTextBy((new User)->forceFill(['id' => 8])))->toBeFalse()
        ->and(tasksG5Waiting()->canEditTextBy(null))->toBeFalse()
        ->and(tasksG5Waiting(['author_user_id' => null])->canEditTextBy((new User)->forceFill(['id' => 7])))->toBeFalse();
});

it('fixes the text of a message that Yak, a channel or a card owns', function (array $attributes) {
    expect(tasksG5Waiting($attributes)->canEditTextBy((new User)->forceFill(['id' => 7])))->toBeFalse();
})->with([
    'Slack reply' => [['source' => 'slack']],
    'Linear reply' => [['source' => 'linear']],
    'GitHub review' => [['source' => 'github_review']],
    'CI result' => [['source' => 'ci']],
    'stack report' => [['source' => 'stack']],
    'automation' => [['source' => 'automation']],
    'reviewer' => [['reviewer_login' => 'alice']],
    'held step' => [['held_job' => 'job']],
    'note set' => [['note_set' => ['notes' => []]]],
    'decision card' => [['decision' => ['id' => 1]]],
    'answered questions' => [['answered_questions' => ['q' => 'a']]],
    'taken back allowance' => [['intent' => HoldAnswerers::NARROWING_INTENT]],
]);

it('steers and holds only plain words of a person', function (array $attributes, bool $canSteer, bool $canBeHeld) {
    expect(tasksG5Waiting($attributes)->canSteer())->toBe($canSteer)
        ->and(tasksG5Waiting($attributes)->canBeHeld())->toBe($canBeHeld);
})->with([
    'a plain message' => [[], true, true],
    'a GitHub review' => [['reviewer_login' => 'alice', 'starts_as' => 'follow_up_task'], false, false],
    'a note set' => [['note_set' => ['notes' => []]], false, false],
    'a held start' => [['held_job' => 'job'], false, false],
    'a stack report' => [['source' => 'stack'], false, false],
    'an automation' => [['source' => 'automation'], false, false],
    'a note of Yak' => [['source' => 'system'], true, false],
    'an agent' => [['source' => 'agent'], true, false],
    'a taken back allowance' => [['intent' => HoldAnswerers::NARROWING_INTENT], true, false],
]);
