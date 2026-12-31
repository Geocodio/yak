<?php

use App\Models\Artifact;
use App\Models\YakTask;
use App\Services\ChainMediaResolver;

it('takes the screenshots and videos of a run, without render inputs and shared files', function () {
    $task = YakTask::factory()->create();
    foreach ([['screenshot', null, 'legacy.png'], ['screenshot', 'screenshot', 'real.png'], ['video', 'raw', 'b.mp4'], ['screenshot', 'still', 'still.png'], ['video', 'shot', 'shot.webm'], ['screenshot', 'shared', 'chart.png'], ['research', null, 'c.html'], ['video_cut', 'cut', 'd.mp4']] as [$type, $role, $filename]) {
        Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => $type, 'role' => $role, 'filename' => $filename]);
    }

    expect(app(ChainMediaResolver::class)->forRun($task)->pluck('filename')->sort()->values()->all())->toBe(['b.mp4', 'legacy.png', 'real.png']);
});

it('takes the media of the newest run that has any', function () {
    $resolver = app(ChainMediaResolver::class);
    $root = YakTask::factory()->create();
    $child = YakTask::factory()->create(['parent_task_id' => $root->id]);

    $none = $resolver->latest($root->conversation());
    expect($none['run'])->toBeNull()
        ->and($none['artifacts'])->toBeEmpty();

    Artifact::factory()->create(['yak_task_id' => $root->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'old.png']);
    expect($resolver->latest($root->conversation())['run']->id)->toBe($root->id)
        ->and($resolver->newestWithRole($child, 'screenshot')->id)->toBe($root->id);

    Artifact::factory()->create(['yak_task_id' => $child->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'new.png']);
    $latest = $resolver->latest($root->conversation());
    expect($latest['run']->id)->toBe($child->id)
        ->and($latest['artifacts']->pluck('filename')->all())->toBe(['new.png'])
        ->and($resolver->newestWithRole($root, 'screenshot')->id)->toBe($child->id)
        ->and($resolver->newestWithRole($root, 'cut'))->toBeNull();
});
