<?php

use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\TaskRequester;

it('takes the person who started the task, then the Slack user who asked, and matches nobody by name', function () {
    $starter = User::factory()->create(['slack_user_id' => 'U2']);
    $slackUser = User::factory()->create(['slack_user_id' => 'U1']);
    User::factory()->withGitHub(1, 'octo')->create(['name' => 'octo']);
    $requesters = app(TaskRequester::class);
    $started = YakTask::factory()->create(['started_by_user_id' => $starter->id, 'slack_user_id' => 'U1']);
    $fromSlack = YakTask::factory()->create(['source' => 'slack', 'slack_user_id' => 'U1']);
    $fromGitHub = YakTask::factory()->create(['source' => 'github', 'author_name' => 'octo']);

    expect($requesters->for($started)?->id)->toBe($starter->id)
        ->and($requesters->for($fromSlack)?->id)->toBe($slackUser->id)
        ->and($requesters->for($fromGitHub))->toBeNull()
        ->and($requesters->isRequester($started, $starter, null))->toBeTrue()
        ->and($requesters->isRequester($started, $slackUser, 'U1'))->toBeFalse()
        ->and($requesters->isRequester($fromSlack, null, 'U1'))->toBeTrue()
        ->and($requesters->isRequester($fromSlack, $slackUser, null))->toBeTrue()
        ->and($requesters->isRequester($fromSlack, $starter, 'U9'))->toBeFalse()
        ->and($requesters->isRequester($fromGitHub, null, null))->toBeFalse()
        ->and($requesters->isRequester($fromGitHub, $starter, ''))->toBeFalse()
        ->and($requesters->isRequester(YakTask::factory()->create(['slack_user_id' => '']), null, ''))->toBeFalse();
});

it('gives the decision to the owner once the requester handed the thread on, also for a request from Slack', function (array $asked) {
    $requester = User::factory()->create(['slack_user_id' => 'U1']);
    $owner = User::factory()->create(['slack_user_id' => 'U2']);
    $task = YakTask::factory()->create($asked === [] ? ['started_by_user_id' => $requester->id] : $asked);
    $task->thread->update(['owner_user_id' => $owner->id, 'former_owner_ids' => [$requester->id]]);
    $requesters = app(TaskRequester::class);

    expect($requesters->isRequester($task, $requester, 'U1'))->toBeFalse()
        ->and($requesters->isRequester($task, null, 'U1'))->toBeFalse()
        ->and($requesters->isRequester($task, $owner, 'U2'))->toBeTrue()
        ->and($requesters->for($task)?->id)->toBe($requester->id);
})->with(['started in Yak' => [[]], 'asked in Slack' => [['source' => 'slack', 'slack_user_id' => 'U1']]]);
