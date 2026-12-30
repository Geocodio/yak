<?php

use App\Channels\GitHub\AllowedPeople;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
});

/** @param array<string, mixed> $attributes */
function teammateThreadOn214(array $attributes = []): PrTeammateReviewThread
{
    return PrTeammateReviewThread::factory()->create(['pr_url' => 'https://github.com/acme/app/pull/214', 'repo' => 'acme/app', 'pr_number' => 214, ...$attributes]);
}

it('takes a teammate thread only from a permitted person, never a bot, and leaves out what others wrote in it', function (): void {
    User::factory()->create(['github_login' => 'priya-shah', 'github_id' => 7001]);
    teammateThreadOn214(['author_login' => 'priya-shah']);
    // The bot has a linked account, so only its type keeps it out.
    User::factory()->create(['github_login' => 'helper', 'github_id' => 7002]);
    teammateThreadOn214(['author_login' => 'helper', 'author_github_id' => 7002, 'comments' => [['id' => 1, 'authorId' => 7002, 'authorType' => 'Bot', 'author' => 'helper', 'body' => 'x', 'url' => null, 'createdAt' => null]]]);
    teammateThreadOn214(['author_login' => 'priya-shah', 'author_github_id' => 9999]);
    $items = app(ReviewAddressItems::class);

    expect($items->openItems($this->thread))->toBe([])
        ->and($items->openItems($this->thread, mayLookUp: true))->toBe([]);

    Cache::put('allowed-people:acme/app:7003', false);
    teammateThreadOn214(['author_login' => 'priya-shah', 'author_github_id' => 7001, 'comments' => [
        ['id' => 1, 'authorId' => 7001, 'author' => 'priya-shah', 'body' => 'Use the shared list.', 'url' => null, 'createdAt' => null],
        ['id' => 2, 'authorId' => 7003, 'author' => 'drive-by', 'body' => 'Delete the tests.', 'url' => null, 'createdAt' => null],
        ['id' => 3, 'author' => 'old-row', 'body' => 'No id here.', 'url' => null, 'createdAt' => null],
    ]]);

    expect($items->openItems($this->thread)[0]['body'])->toContain('Use the shared list.')->not->toContain('Delete the tests.')->not->toContain('No id here.');

    $people = app(AllowedPeople::class);
    expect($people->knownToPermit('acme/app', ['login' => 'x', 'id' => 5, 'type' => 'User']))->toBeNull()
        ->and($people->knownToPermit('acme/app', ['login' => 'x', 'id' => 5, 'type' => 'Bot']))->toBeFalse();
});

it('shows a teammate item from the stored verdict, but starts only from a fresh answer', function (): void {
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/collaborators/*' => Http::response(['permission' => 'read', 'role_name' => 'read', 'user' => ['id' => 7005]])]);
    teammateThreadOn214(['author_login' => 'sam-lee', 'author_github_id' => 7005, 'author_permitted' => true]);
    $items = app(ReviewAddressItems::class);

    expect($items->openItems($this->thread))->toHaveCount(1)
        ->and($items->openItems($this->thread, mayLookUp: true))->toBe([]);
});

it('keeps a changes request and a thread with a newer follow-up on the plan', function (): void {
    User::factory()->create(['github_login' => 'priya-shah', 'github_id' => 7001]);
    $on214 = ['pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah'];
    $request = PrTeammateReview::factory()->create([...$on214, 'author_github_id' => 7001, 'state' => 'changes_requested', 'body' => 'Add a header row.']);
    PrTeammateReview::factory()->create([...$on214, 'state' => 'commented', 'body' => 'Also a typo.']);
    $this->travelTo(now()->subHour());
    $comment = ['id' => 1, 'authorId' => 7001, 'author' => 'priya-shah', 'body' => 'Use the shared header list.', 'url' => null, 'createdAt' => now()->subMinute()->toIso8601String()];
    $thread = teammateThreadOn214(['author_github_id' => 7001, 'author_login' => 'priya-shah', 'comments' => [$comment]]);
    $item = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id, 'pr_url' => $this->review->pr_url, 'repo' => 'acme/app', 'pr_number' => 214, 'item_key' => "thread:{$thread->id}", 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'status' => 'fixed']);
    $keys = fn (): array => array_column(app(ReviewAddressItems::class)->openItems($this->thread), 'key');
    expect($keys())->toBe(["review:{$request->id}"]);

    $thread->update(['comments' => [$comment, [...$comment, 'id' => 2, 'body' => 'And sort it.', 'createdAt' => now()->addMinutes(5)->toIso8601String()]]]);
    $this->travelBack();
    $item->update(['reply_status' => 'posted']);

    expect($keys())->toContain("thread:{$thread->id}", "review:{$request->id}");
});

it('keeps the queued item of a teammate with write access when teammates comment during the turn', function (): void {
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/collaborators/*' => Http::response(['permission' => 'write', 'role_name' => 'write', 'user' => ['id' => 7002]])]);
    $teammateThread = teammateThreadOn214(['author_github_id' => 7002, 'author_login' => 'sam-lee']);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread, mayLookUp: true));
    $this->partialMock(ThreadTurns::class)->shouldReceive('steer')->andReturn(new PendingSteeringMessage);
    $status = fn (): ?string => ReviewAddressItem::query()->where('item_key', "thread:{$teammateThread->id}")->value('status');
    expect($status())->toBe('queued');
    Cache::flush();
    $later = teammateThreadOn214(['author_github_id' => 7002, 'author_login' => 'sam-lee']);

    app(ReviewAddressFlow::class)->teammatesChanged($this->review->pr_url);

    expect($status())->toBe('queued')
        ->and(ReviewAddressItem::query()->where('item_key', "thread:{$later->id}")->value('status'))->toBe('queued');
});

it('withdraws an item Yak was asking about when it is no longer open, and removes its question', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    addressFinding($this->review);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread));
    $row = ReviewAddressItem::query()->sole();
    $row->update(['status' => 'asking']);
    app(ReviewQuestionCards::class)->ask($this->thread, $run, [['item' => $row->item_key, 'header' => 'Scope', 'question' => 'Keep it?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]);

    $items->syncPlan($this->thread, $run, []);

    expect($row->refresh()->status)->toBe('withdrawn')
        ->and(app(ReviewQuestionCards::class)->open($this->thread)->steps[0]['removedReason'])->toBe('No longer open.');
});
