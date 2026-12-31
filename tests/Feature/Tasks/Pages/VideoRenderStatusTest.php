<?php

use App\Models\Artifact;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Support\Tasks\VideoRenderStatus;

it('derives the render state from the artifacts and the newest metric', function (array $artifacts, ?array $metric, string $state, ?string $error = null) {
    $task = YakTask::factory()->success()->create();
    if ($metric !== null) {
        VideoMetric::create(['yak_task_id' => $task->id, 'render_ms' => 900, 'created_at' => now()->subMinutes(10), ...$metric]);
    }
    foreach ($artifacts as $artifact) {
        $factory = Artifact::factory()->for($task, 'task');
        match ($artifact) {
            'raw' => $factory->video()->create(),
            'cut' => $factory->videoCut()->create(),
            'shot' => $factory->create(['type' => 'video', 'role' => 'shot', 'filename' => 'shots/intro.webm', 'disk_path' => 'shots/intro.webm']),
        };
    }

    expect(VideoRenderStatus::for($task))->state->toBe($state)->error->toBe($error);
})->with([
    'no video artifacts' => [[], null, VideoRenderStatus::None],
    'raw footage without a cut' => [['raw'], null, VideoRenderStatus::Rendering],
    'shots without a cut' => [['shot'], null, VideoRenderStatus::Rendering],
    'a cut' => [['raw', 'cut'], null, VideoRenderStatus::Ready],
    'failed after the footage' => [['raw'], ['status' => VideoMetric::STATUS_FAILED, 'error' => 'ffmpeg exited with code 1'], VideoRenderStatus::Failed, 'ffmpeg exited with code 1'],
    'a cut newer than the failure wins' => [['raw', 'cut'], ['status' => VideoMetric::STATUS_FAILED, 'error' => 'transient'], VideoRenderStatus::Ready],
    'a rendered metric is no failure' => [['raw'], ['status' => VideoMetric::STATUS_RENDERED], VideoRenderStatus::Rendering],
    'a failure with nothing left to render' => [[], ['status' => VideoMetric::STATUS_FAILED, 'error' => 'old'], VideoRenderStatus::None],
]);
