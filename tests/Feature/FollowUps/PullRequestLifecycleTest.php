<?php

use App\Enums\TaskMode;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;

it('stamps the whole follow-up chain when its pull request closes', function (bool $isMerged, string $column) {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    $url = 'https://github.com/acme/web/pull/9';
    $root = YakTask::factory()->success()->create(['repo' => 'acme/web', 'pr_url' => $url, 'branch_name' => 'yak/CH-1']);
    $child = YakTask::factory()->create(['parent_task_id' => $root->id, 'repo' => 'acme/web', 'pr_url' => $url, 'branch_name' => 'yak/CH-1']);
    $grandchild = YakTask::factory()->create(['parent_task_id' => $child->id, 'repo' => 'acme/web', 'pr_url' => $url, 'branch_name' => 'yak/CH-1']);
    $payload = [
        'action' => 'closed',
        'pull_request' => ['html_url' => $url, 'number' => 9, 'merged' => $isMerged, 'user' => ['login' => 'yak-bot[bot]'], 'head' => ['ref' => 'yak/CH-1', 'sha' => 'a'], 'base' => ['ref' => 'main', 'sha' => 'b']],
        'repository' => ['full_name' => 'acme/web'],
    ];
    $send = fn (string $secret) => $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), $secret),
    ]);

    $send('wrong')->assertForbidden();
    expect($root->fresh()->{$column})->toBeNull();

    $send('secret')->assertOk();
    expect($root->fresh()->{$column})->not->toBeNull()
        ->and($child->fresh()->{$column})->not->toBeNull()
        ->and($grandchild->fresh()->{$column})->not->toBeNull()
        ->and($grandchild->fresh()->prIsOpen())->toBeFalse();
})->with([
    'merged' => [true, 'pr_merged_at'],
    'closed without a merge' => [false, 'pr_closed_at'],
]);

it('reports whether the pull request is open and in which state', function (string $state, array $attributes, bool $isOpen, ?string $prState) {
    $task = YakTask::factory()->{$state}()->make($attributes);

    expect($task->prIsOpen())->toBe($isOpen)->and($task->prState())->toBe($prState);
})->with([
    'open' => ['success', [], true, 'open'],
    'merged' => ['merged', [], false, 'merged'],
    'closed' => ['closedWithoutMerge', [], false, 'closed'],
    'none' => ['pending', ['pr_url' => null], false, null],
]);

it('walks a conversation in creation order from any of its tasks', function () {
    $root = YakTask::factory()->success()->create();
    $child = YakTask::factory()->create(['parent_task_id' => $root->id, 'created_at' => now()->addMinute()]);
    $grandchild = YakTask::factory()->create(['parent_task_id' => $child->id, 'created_at' => now()->addMinutes(2)]);

    expect($child->conversation()->pluck('id')->all())->toBe([$root->id, $child->id, $grandchild->id])
        ->and($root->followUps()->pluck('id')->all())->toBe([$child->id])
        ->and($child->parent->id)->toBe($root->id)
        ->and(YakTask::factory()->success()->create()->conversation())->toHaveCount(1);
});

it('picks the parentless task as the root for a pull request, else the oldest one, never a review', function () {
    $url = 'https://github.com/acme/web/pull/9';
    YakTask::factory()->success()->create(['mode' => TaskMode::Review, 'pr_url' => $url]);

    expect(YakTask::followUpRootForPr($url))->toBeNull();

    $other = YakTask::factory()->success()->create();
    $child = YakTask::factory()->success()->create(['pr_url' => $url, 'parent_task_id' => $other->id]);

    expect(YakTask::followUpRootForPr($url)->id)->toBe($child->id);

    $root = YakTask::factory()->success()->create(['pr_url' => $url, 'created_at' => now()->addMinute()]);

    expect(YakTask::followUpRootForPr($url)->id)->toBe($root->id);
});
