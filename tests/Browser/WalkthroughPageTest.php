<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;

it('shows the title, the video and the pull request link', function () {
    $thread = Thread::factory()->private(User::factory()->create())->create();
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_title' => 'Add the coverage map to the repository page']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'github', 'pr_url' => 'https://github.com/acme/app/pull/7']);
    Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => 'cut', 'filename' => 'reviewer-cut.mp4', 'disk_path' => "{$task->id}/reviewer-cut.mp4"]);
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'duration_seconds' => 88.0]);
    $this->actingAs(User::factory()->create());

    visit(route('walkthroughs.show', $task))
        ->assertVisible('[data-testid="walkthrough-video"]')
        ->assertSee('Add the coverage map to the repository page')
        ->assertVisible('[data-testid="walkthrough-pr-link"]')
        ->assertSee('1:28')
        ->screenshot(filename: 'walkthrough-page')
        ->assertNoJavascriptErrors();
});
