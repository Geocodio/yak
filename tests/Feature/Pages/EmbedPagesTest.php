<?php

use App\Enums\DeploymentStatus;
use App\Enums\StopKind;
use App\Enums\ThreadAgentStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageState;
use App\Models\Artifact;
use App\Models\BranchDeployment;
use App\Models\PendingSteeringMessage;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadWalkthrough;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\SavedPage;

/*
 * The pages that the iPhone app's web view shows (the `app-embed` session), saved for the page tests in tests/Pages/embed.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    Storage::fake('artifacts');
    // The page tests serve the pages on this host, so the signed links of the saved pages point there too.
    URL::forceRootUrl('http://yak.test');
    [$this->jane, $this->device] = embedPhone();
    $this->jane->forceFill(['name' => 'Jane Cooper', 'email' => 'jane@example.com'])->save();
    actingAsEmbed(embedSessionData($this->jane, $this->device));
});

/** A thread of Jane, as the app opens it. */
function embedThread(string $title, array $attributes = []): Thread
{
    return Thread::factory()->create([...$attributes, 'public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'owner_user_id' => test()->jane->id, 'title' => $title, 'repo' => 'acme/app']);
}

/**
 * @param  list<string>  $alsoFetches  further parts of the thread that the page fetches, such as `agents/aone/log`
 */
function saveEmbedThread(string $name, Thread $thread, array $alsoFetches = []): void
{
    $addresses = array_map(fn (string $part): string => "/threads/{$thread->public_id}/{$part}", ['events', 'stack', ...$alsoFetches]);

    SavedPage::matches("thread/embed/{$name}", test()->get(route('app.embed.threads.show', $thread)), $addresses);
}

it('saves an embed thread with a question, a changed file, a sent file, shared files, a walkthrough and an agent', function (): void {
    $thread = embedThread('Add a retry to the import job', ['branch' => 'yak/retry']);
    $publisher = app(ThreadEventPublisher::class);

    $first = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'description' => 'Read [File #1] first', 'branch_name' => 'yak/retry', 'pr_url' => null, 'started_at' => now()]);
    $run = TaskRun::factory()->create(['yak_task_id' => $first->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now()->subMinutes(10), 'num_turns' => 3, 'total_ms' => 60_000]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed]);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => $first->id, 'original_name' => 'archive.zip', 'mime_type' => 'application/zip', 'reference' => 'File #1']);
    Storage::disk('artifacts')->put($attachment->disk_path, 'notes');
    Artifact::factory()->shared('research-report.html')->create(['yak_task_id' => $first->id, 'size_bytes' => 212_000]);

    $agent = ThreadAgent::factory()->finished(ThreadAgentStatus::Completed)->create(['thread_id' => $thread->id, 'task_id' => 'aone', 'tool_use_id' => 'toolu_agent', 'description' => 'Build company mockups', 'summary' => 'Company pages are done.']);
    $publisher->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => 'running']);
    $publisher->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [
        ['type' => 'tool_use', 'id' => 't1', 'name' => 'Edit', 'input' => ['file_path' => 'app/Jobs/ImportJob.php', 'old_string' => 'a', 'new_string' => 'b']],
        ['type' => 'tool_use', 'id' => $agent->tool_use_id, 'name' => 'Agent', 'input' => ['description' => $agent->description]],
        ['type' => 'text', 'text' => 'The retry is in.', 'html' => '<p>The retry is in.</p>'],
    ]]);
    $publisher->append($thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => 't1', 'isError' => false, 'text' => 'ok']);
    $publisher->append($thread->id, 'entry', ['role' => 'user', 'agentId' => $agent->task_id, 'kind' => 'prompt', 'text' => 'Build the company list page.']);
    $publisher->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'a1', 'agentId' => $agent->task_id, 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_step1', 'name' => 'Bash', 'input' => ['command' => 'echo agent-step-one']]]]);
    $publisher->append($thread->id, 'entry', ['role' => 'tool_result', 'agentId' => $agent->task_id, 'toolUseId' => 'toolu_step1', 'isError' => false, 'text' => 'agent-step-one']);
    $publisher->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => 'completed']);
    ThreadWalkthrough::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $first->id, 'number' => 1, 'anchor_sequence' => 2]);
    Artifact::create(['yak_task_id' => $first->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$first->id}/walkthrough.mp4", 'size_bytes' => 1]);

    PendingSteeringMessage::query()->create(['root_task_id' => $first->id, 'text' => 'Queued on the server', 'source' => 'thread', 'mode' => 'queue', 'uuid' => '8d1d9a4e-5d46-4b0e-9f3e-2f2b5f6a7c11', 'send_key' => 'key-queued']);

    YakTask::factory()->withClarificationQuestions([
        ['id' => 'scope', 'header' => 'Scope', 'question' => 'Which scope?', 'options' => [['label' => 'Small', 'description' => 'Only the import job'], ['label' => 'Large', 'description' => 'Every job']], 'multi_select' => false],
    ])->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'started_by_user_id' => $this->jane->id]);

    saveEmbedThread('conversation', $thread, ['agents/aone/log']);
});

it('saves an embed thread that continues a parent thread', function (): void {
    $parent = Thread::factory()->create(['public_id' => 'parent01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Build the importer']);
    $thread = Thread::factory()->child($parent)->create(['public_id' => 'thread01', 'title' => 'Build the client', 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);

    saveEmbedThread('child', $thread);
});

it('saves an embed thread that stopped and can move to another repository', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'acme/site', 'is_active' => true]);
    $task = YakTask::factory()->failed()->create(['repo' => 'acme/app', 'pr_url' => null, 'source' => 'dashboard', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'CI failed twice on the same test.']);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $thread->update(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);

    saveEmbedThread('stopped', $thread);
});

it('saves an embed thread that waits for a sandbox', function (): void {
    config(['yak.threads.awake_cap' => 2, 'yak.threads.person_awake_cap' => 5, 'yak.threads.eviction_grace_minutes' => 10]);
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'c-1']);
    Thread::factory()->paused()->create(['owner_user_id' => $this->jane->id, 'last_activity_at' => now()->subMinutes(3)]);
    $thread = embedThread('Add a retry to the import job', ['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    saveEmbedThread('waiting', $thread);
});

it('saves the deployment pages of the embed', function (): void {
    $deployment = BranchDeployment::factory()->create(['public_id' => 'branch01', 'status' => DeploymentStatus::Running, 'branch_name' => 'yak/retry-uploads']);

    SavedPage::matches('embed/deployments', $this->get('/app/embed/deployments'));
    SavedPage::matches('embed/deployment', $this->get("/app/embed/deployments/{$deployment->public_id}"));
});

it('saves the pull request review pages of the embed', function (): void {
    $thread = embedThread('Retry failed uploads');
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/17']);
    $review = PrReview::factory()->create(['repo' => 'acme/app', 'pr_number' => 17, 'yak_task_id' => $task->id]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id]);

    SavedPage::matches('embed/pr-reviews', $this->get('/app/embed/pr-reviews'));
    SavedPage::matches('embed/pr-review', $this->get('/app/embed/pr-reviews/acme/app/17'));
});
