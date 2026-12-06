<?php

use App\Models\Artifact;
use App\Models\YakTask;
use Tests\Support\VisibilityRoutes;

return [
    'appThreads' => ['app.threads.shared-files.team-share'],
    'appThreadProbes' => [
        'app.threads.shared-files.team-share' => VisibilityRoutes::probe('PUT', '/threads/{thread}/files/{sharedFile}/team-share', true, ['shared' => true]),
    ],
    'sweepWorld' => function (array $world): array {
        $task = YakTask::query()->where('thread_id', $world['thread']->id)->firstOrFail();
        $file = Artifact::factory()->shared('report.html')->create(['yak_task_id' => $task->id]);

        return ['{sharedFile}' => (string) $file->public_id];
    },
    'sweepTables' => ['artifacts'],
];
