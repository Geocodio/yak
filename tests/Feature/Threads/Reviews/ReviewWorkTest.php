<?php

use App\Http\Resources\ReviewStatusData;
use App\Models\PrTeammateReview;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewWork;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->row = ThreadRepository::query()->where('pull_request_url', $this->url)->sole();
});

/** @return array{0: array<int, string>, 1: int} what is left by row id, and how many queries it took */
function reviewWorkOf(ThreadRepository ...$rows): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work = ReviewWork::for(new Collection(array_map(fn (ThreadRepository $row): ThreadRepository => $row->fresh(), $rows)));

    return [$work, count(DB::getQueryLog()) - count($rows)];
}

it('asks nothing more about a pull request that a teammate only commented on', function (): void {
    [, $queries] = reviewWorkOf($this->row);
    PrTeammateReview::factory()->create(['pr_url' => $this->url, 'repo' => 'acme/app', 'pr_number' => 214, 'state' => 'commented', 'author_login' => 'priya']);

    expect(reviewWorkOf($this->row))->toBe([[], $queries]);
});

it('waits for a deep review on hold, also on an older pull request that Yak did not open', function (): void {
    $this->review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Team', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);
    $this->row->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null, 'review_rounds' => null, 'review_acted_at' => null])->save();

    expect(ReviewLoop::isHeldBacklog($this->row->fresh()))->toBeTrue()
        ->and(ReviewStatusData::for($this->row->fresh())['key'])->toBe('deep_waiting')
        ->and(reviewWorkOf($this->row)[0])->toBe([$this->row->id => 'reviewing']);
});
