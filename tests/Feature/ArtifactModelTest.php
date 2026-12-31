<?php

use App\Models\Artifact;
use App\Models\YakTask;

it('finds artifacts by their role, whatever the file is called', function () {
    $task = YakTask::factory()->create();
    $idOf = [];
    foreach (['cut' => 'reviewer-cut.mp4', 'thumbnail' => 'reviewer-cut-thumbnail.jpg', 'raw' => 'walkthrough.webm', 'preview' => 'preview.png', 'manifest' => 'storyboard.json', '' => 'director-cut.mp4'] as $role => $filename) {
        $idOf[$role] = Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => $role ?: null, 'filename' => $filename])->id;
    }

    expect(Artifact::cut()->pluck('id')->all())->toBe([$idOf['cut']])
        ->and(Artifact::thumbnail()->pluck('id')->all())->toBe([$idOf['thumbnail']])
        ->and(Artifact::rawFootage()->pluck('id')->all())->toBe([$idOf['raw']])
        ->and(Artifact::preview()->pluck('id')->all())->toBe([$idOf['preview']])
        ->and(Artifact::role('manifest')->pluck('id')->all())->toBe([$idOf['manifest']]);
});

it('fills in missing roles when the role migration runs again, and keeps the ones that are set', function () {
    $task = YakTask::factory()->create();
    $legacy = Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => null, 'filename' => 'walkthrough.mp4']);
    $unknown = Artifact::factory()->for($task, 'task')->create(['type' => 'file', 'role' => null, 'filename' => 'notes.txt']);
    $set = Artifact::factory()->for($task, 'task')->create(['type' => 'screenshot', 'role' => 'still', 'filename' => 'home.png']);

    (require database_path('migrations/2026_08_28_171900_add_role_to_artifacts_table.php'))->up();

    expect([$legacy->refresh()->role, $unknown->refresh()->role, $set->refresh()->role])->toBe(['cut', null, 'still']);
});
