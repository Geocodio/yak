<?php

use App\Models\PendingSteeringMessage;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
});

/** @return list<string> */
function openItemKeys(object $test): array
{
    return array_column(app(ReviewAddressItems::class)->openItems($test->thread), 'key');
}

it('keeps a changes request on the plan after the teammate leaves a later comment review', function (): void {
    User::factory()->create(['github_login' => 'priya-shah', 'github_id' => 7001]);
    $request = PrTeammateReview::factory()->create(['author_github_id' => 7001, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'state' => 'changes_requested', 'body' => 'Add a header row.']);
    PrTeammateReview::factory()->create(['pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'state' => 'commented', 'body' => 'Also a typo.']);

    expect(openItemKeys($this))->toContain("review:{$request->id}");
});

it('brings a teammate thread back with a follow-up written after Yak took it on, even once the reply was posted later', function (): void {
    User::factory()->create(['github_login' => 'priya-shah', 'github_id' => 7001]);
    $this->travelTo(now()->subHour());
    $thread = PrTeammateReviewThread::factory()->create(['author_github_id' => 7001, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'comments' => [
        ['id' => 1, 'authorId' => 7001, 'author' => 'priya-shah', 'body' => 'Use the shared header list.', 'url' => null, 'createdAt' => now()->subMinute()->toIso8601String()],
    ]]);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
    $item = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'item_key' => "thread:{$thread->id}", 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'status' => 'fixed']);
    $thread->update(['comments' => [...$thread->comments, ['id' => 2, 'authorId' => 7001, 'author' => 'priya-shah', 'body' => 'And sort it.', 'url' => null, 'createdAt' => now()->addMinutes(5)->toIso8601String()]]]);
    $this->travelBack();

    $item->update(['reply_status' => 'posted']);

    expect(openItemKeys($this))->toContain("thread:{$thread->id}");
});

it('keeps the queued item of a teammate with write access when teammates comment during the turn', function (): void {
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/collaborators/*' => Http::response(['permission' => 'write', 'role_name' => 'write', 'user' => ['id' => 7002]])]);
    $teammateThread = PrTeammateReviewThread::factory()->create(['author_github_id' => 7002, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'sam-lee']);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread, mayLookUp: true));
    $this->partialMock(ThreadTurns::class, fn ($mock) => $mock->shouldReceive('steer')->andReturn(new PendingSteeringMessage));
    expect(ReviewAddressItem::query()->where('item_key', "thread:{$teammateThread->id}")->value('status'))->toBe('queued');
    cache()->flush();

    app(ReviewAddressFlow::class)->teammatesChanged($this->review->pr_url);

    expect(ReviewAddressItem::query()->where('item_key', "thread:{$teammateThread->id}")->value('status'))->toBe('queued');
});

it('withdraws an item Yak was already asking about when it is no longer open, and removes its question', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    addressFinding($this->review, 'should_fix');
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread));
    $row = ReviewAddressItem::query()->where('item_key', 'like', 'finding:%')->firstOrFail();
    $row->update(['status' => 'asking']);
    app(ReviewQuestionCards::class)->ask($this->thread, $run, [['item' => $row->item_key, 'header' => 'Scope', 'question' => 'Keep it?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]);

    $items->syncPlan($this->thread, $run, []);

    expect($row->refresh()->status)->toBe('withdrawn')
        ->and(app(ReviewQuestionCards::class)->open($this->thread)->steps[0]['removedReason'])->toBe('No longer open.');
});
