<?php

use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

test('a private thread asks before opening a pull request and sends the acknowledgement', function () {
    // Opening runs in its own queued job, which then queues the pull request.
    Queue::fake()->except(OpenThreadPullRequestJob::class);
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $thread = Thread::factory()->private($owner)->create();
    ThreadDiff::factory()->for($thread)->withFiles(1)->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/work']);

    visit(route('threads.show', $thread))
        ->click('[data-testid="thread-header-open-pr"] [data-testid="open-pull-request"]')
        ->assertVisible('[data-testid="private-publish-dialog"]')
        ->click('[data-testid="private-publish-confirm"]')
        ->assertMissing('[data-testid="private-publish-dialog"]')
        ->assertNoJavaScriptErrors();

    Queue::assertPushed(CreatePullRequestJob::class);
});
