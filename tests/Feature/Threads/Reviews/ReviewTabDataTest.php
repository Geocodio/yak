<?php

use App\Http\Resources\ThreadReviewsData;
use App\Models\PrReviewComment;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
});

function reviewTabOf(): array
{
    return ThreadReviewsData::for(test()->thread, test()->jane)['tabs'][0];
}

function tabPlanItem(string $key, string $status, array $attributes = []): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create(['thread_id' => test()->thread->id, 'task_run_id' => test()->run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => $key, 'status' => $status, ...$attributes]);
}

it('gives each item the one state a person reads, from the finding, the open card and the plan', function (): void {
    Http::preventStrayRequests();
    $asked = addressFinding($this->review, 'should_fix', ['is_question' => true, 'body' => 'Should the file be named after the team?']);
    $fixing = addressFinding($this->review, 'must_fix');
    $fixed = addressFinding($this->review, 'should_fix');
    $left = addressFinding($this->review, 'consider', ['body' => '`$rows` holds a query, not rows.']);
    $withdrawn = addressFinding($this->review, 'should_fix', ['resolution_status' => 'withdrawn']);
    $untouched = addressFinding($this->review, 'should_fix');
    tabPlanItem("finding:{$fixing->id}", 'fixing');
    tabPlanItem("finding:{$fixed->id}", 'fixed', ['sha' => str_repeat('c', 40)]);
    tabPlanItem("finding:{$left->id}", 'handled', ['why' => 'The other exports use the same name.']);
    app(ReviewQuestionCards::class)->ask($this->thread, $this->run, [[
        'item' => "finding:{$asked->id}", 'header' => 'File name', 'question' => 'What should the file be called?', 'found' => 'Every export is usage.csv.', 'why' => 'Months overwrite each other.', 'recommendation' => 'It keeps months apart.',
        'options' => [['label' => 'Team and month', 'example' => 'acme-usage-2026-11.csv', 'description' => 'Each month gets its own file.', 'recommended' => true], ['label' => 'Team only', 'description' => 'Months still collide.']],
    ]]);

    $items = collect(reviewTabOf()['items'])->keyBy('findingId');

    expect($items[$asked->id])->toMatchArray(['state' => 'decide', 'stepId' => 's1'])
        ->and($items[$fixing->id]['state'])->toBe('fixing')
        ->and($items[$fixed->id])->toMatchArray(['state' => 'fixed', 'sha' => 'ccccccc', 'commitUrl' => 'https://github.com/acme/app/pull/214/commits/' . str_repeat('c', 40)])
        ->and($items[$left->id])->toMatchArray(['state' => 'already_fine', 'reason' => 'The other exports use the same name.', 'sentence' => '`$rows` holds a query, not rows.'])
        ->and($items[$withdrawn->id]['state'])->toBe('withdrawn')
        ->and($items[$untouched->id]['state'])->toBe('open');

    $step = ThreadReviewsData::for($this->thread, $this->jane)['address']['questions']['steps'][0];
    expect($step)->toMatchArray(['found' => 'Every export is usage.csv.', 'why' => 'Months overwrite each other.', 'recommendation' => 'It keeps months apart.'])
        ->and($step['options'][0])->toMatchArray(['example' => 'acme-usage-2026-11.csv', 'description' => 'Each month gets its own file.']);
});

it('keeps findings of one severity in the order they were found when their ids gain a digit', function (): void {
    addressFinding($this->review, 'should_fix', ['id' => 99]);
    addressFinding($this->review, 'should_fix', ['id' => 100]);

    expect(array_column(reviewTabOf()['items'], 'findingId'))->toBe([99, 100]);
});

it('reads a fix a later round confirmed, with the round that confirmed it', function (): void {
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $this->review->id]);
    $finding = addressFinding($this->review, 'must_fix', ['pr_review_comment_id' => $comment->id]);
    tabPlanItem("finding:{$finding->id}", 'fixed', ['sha' => str_repeat('d', 40)]);
    $second = addressReview(214, ['review_scope' => 'incremental', 'verdict' => 'Approve']);
    $finding->update(['resolution_status' => 'fixed']);
    $comment->update(['resolved_in_review_id' => $second->id]);

    $tab = reviewTabOf();

    expect($tab['items'][0])->toMatchArray(['state' => 'confirmed', 'confirmedInRound' => 2])
        ->and(array_column($tab['rounds'], 'key'))->toBe(['r1', 'r2'])
        ->and($tab['rounds'][1]['counts']['confirmed'])->toBe(1)
        ->and($tab['commits'])->toHaveCount(1)
        ->and($tab['commits'][0]['itemKeys'])->toBe(["finding:{$finding->id}"]);
});

it('lists a deep review as its own round and a teammate\'s request as an item', function (): void {
    $this->review->update(['deep_review' => ['status' => 'done'], 'pipeline' => ['deep' => ['finished_at' => now()->toIso8601String()]]]);
    addressFinding($this->review, 'must_fix', ['source' => 'deep', 'proof_status' => 'reproduced']);
    addressFinding($this->review, 'should_fix', ['resolution_status' => 'withdrawn']);
    tabPlanItem('thread:9', 'fixed', ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'summary' => 'Please add a header row.', 'sha' => str_repeat('e', 40)]);

    $tab = reviewTabOf();
    $deep = collect($tab['rounds'])->firstWhere('kind', 'deep');
    $teammate = collect($tab['items'])->firstWhere('source', 'teammate');

    expect($deep['counts'])->toMatchArray(['found' => 1, 'proved' => 1, 'withdrawn' => 1])
        ->and($teammate)->toMatchArray(['state' => 'fixed', 'authorLogin' => 'priya-shah', 'sentence' => 'Please add a header row.', 'foundIn' => ['kind' => 'github', 'round' => null]]);
});

it('carries the checks of the pull request', function (): void {
    ThreadRepository::query()->where('pull_request_number', 214)->update(['ci_status' => 'passing', 'ci_checks' => json_encode([['name' => 'tests', 'state' => 'passing'], ['name' => 'lint', 'state' => 'passing']])]);

    expect(reviewTabOf()['checks'])->toBe(['state' => 'passed', 'passed' => 2, 'total' => 2]);
});

it('sends the note a person wrote with the answer, picked option or not', function (): void {
    $card = ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'steps' => [
        ['id' => 's1', 'pr' => 214, 'header' => 'File name', 'question' => 'What name?', 'why' => null, 'findingId' => null, 'itemKey' => null, 'multiSelect' => false, 'options' => [['label' => 'Team', 'description' => '', 'recommended' => true], ['label' => 'Month', 'description' => '', 'recommended' => false]], 'addedInVersion' => 1, 'removedReason' => null, 'answer' => null],
        ['id' => 's2', 'pr' => 214, 'header' => 'Volume', 'question' => 'Big teams?', 'why' => null, 'findingId' => null, 'itemKey' => null, 'multiSelect' => false, 'options' => [['label' => 'No', 'description' => '', 'recommended' => true], ['label' => 'Yes', 'description' => '', 'recommended' => false]], 'addedInVersion' => 1, 'removedReason' => null, 'answer' => null],
    ]]);

    $cards = app(ReviewQuestionCards::class);
    $card = $cards->answer($card, $this->jane, ['s1' => ['choices' => ['Team'], 'other' => 'Add the month too'], 's2' => ['choices' => [], 'other' => 'Ask finance first']]);
    $text = $cards->textForClaude($card->steps);

    expect($text)->toContain('File name: What name? → Team; and they added: "Add the month too" (answered by Jane Cooper)')
        ->toContain('Volume: Big teams? → no option picked, they wrote: "Ask finance first" (answered by Jane Cooper)');
});

it('lists every open question, also about a finding of a replaced review, and none about a settled one', function (): void {
    $replaced = addressFinding($this->review, 'must_fix');
    $settled = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    $forgotten = addressFinding($this->review, 'should_fix');
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$replaced->id}"), [...reviewStep("finding:{$settled->id}"), 'id' => 's2']]]);
    $this->review->update(['dismissed_at' => now()]);
    $current = addressReview(214, ['verdict' => 'Request changes']);
    $new = addressFinding($current, 'must_fix');

    $items = collect(reviewTabOf()['items'])->keyBy('findingId');

    expect($items[$replaced->id]['state'])->toBe('decide')
        ->and($items[$settled->id]['state'])->not->toBe('decide')
        ->and($items->has($forgotten->id))->toBeFalse()
        ->and($items[$new->id]['state'])->toBe('open');

    app(ReviewQuestionCards::class)->withdrawSettled($this->thread);

    expect(ReviewQuestionCards::waitingItemKeys($this->thread->id))->toBe(["finding:{$replaced->id}"]);
});

it('keeps what an earlier turn decided when a later plan only queued the item', function (): void {
    $finding = addressFinding($this->review, 'should_fix');
    tabPlanItem("finding:{$finding->id}", 'handled', ['why' => 'The other exports use the same name.']);
    tabPlanItem("finding:{$finding->id}", 'queued', ['task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id])->id]);

    expect(reviewTabOf()['items'][0]['state'])->toBe('already_fine');
});

it('lists a problem that came back once, with each try and what the next review said about it', function (): void {
    $this->run->update(['turn_state' => 'completed']);
    $first = addressFinding($this->review, 'must_fix', ['body' => 'A line break in a name starts a new row.', 'resolution_status' => 'still_outstanding']);
    $this->travel(5)->minutes();
    tabPlanItem("finding:{$first->id}", 'fixed', ['why' => 'Put quotes around the name.', 'sha' => str_repeat('a', 40), 'review_answer' => 'A line break still starts a new row.']);
    $this->travel(5)->minutes();
    $second = addressFinding(addressReview(214), 'must_fix', ['body' => 'The fix also changes the stored name.', 'repeats_finding_id' => $first->id]);
    $this->travel(5)->minutes();
    tabPlanItem("finding:{$second->id}", 'held', ['why' => 'The import test failed.']);
    $this->travel(5)->minutes();
    $third = addressFinding(addressReview(214), 'must_fix', ['repeats_finding_id' => $second->id]);

    $items = reviewTabOf()['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['key' => "finding:{$third->id}", 'state' => 'open', 'earlierKeys' => ["finding:{$second->id}", "finding:{$first->id}"]])
        ->and($items[0]['tries'])->toBe([
            ['round' => 1, 'outcome' => 'fixed', 'what' => 'Put quotes around the name.', 'sha' => 'aaaaaaa', 'commitUrl' => 'https://github.com/acme/app/pull/214/commits/' . str_repeat('a', 40), 'review' => 'A line break still starts a new row.'],
            ['round' => 2, 'outcome' => 'failed', 'what' => 'The import test failed.', 'sha' => null, 'commitUrl' => null, 'review' => null],
        ]);
});

it('does not count what a running turn does as a try', function (): void {
    $finding = addressFinding($this->review, 'must_fix');
    tabPlanItem("finding:{$finding->id}", 'fixed', ['sha' => str_repeat('a', 40)]);
    $this->run->update(['turn_state' => 'running']);

    expect(reviewTabOf()['items'][0]['tries'])->toBe([]);

    $this->run->update(['turn_state' => 'completed']);

    expect(reviewTabOf()['items'][0]['tries'])->toHaveCount(1);
});

it('shows the question of a sub-thread on its main thread, with the thread to answer in', function (): void {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    ThreadRepository::query()->where('thread_id', $this->thread->id)->update(['thread_id' => $child->id]);
    YakTask::query()->where('thread_id', $this->thread->id)->update(['pr_url' => null]);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214']);
    $asked = addressFinding($this->review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    ReviewQuestionCard::factory()->create(['thread_id' => $child->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);
    $again = addressFinding(addressReview(214), 'should_fix', ['repeats_finding_id' => $asked->id]);

    $itemsOf = fn (Thread $thread): array => ThreadReviewsData::for($thread, $this->jane)['tabs'][0]['items'];

    expect($itemsOf($this->thread))->toHaveCount(1)
        ->and($itemsOf($this->thread)[0])->toMatchArray(['key' => "finding:{$again->id}", 'state' => 'decide', 'question' => ['text' => 'Which name?', 'threadId' => $child->public_id]])
        ->and($itemsOf($child)[0]['question'])->toBe(['text' => 'Which name?', 'threadId' => null]);
});

it('lists findings of one severity in the order the review found them, also when their ids grow a digit', function (): void {
    $review = addressReview(214);
    $ninth = addressFinding($review, 'should_fix', ['id' => 999_999_999]);
    $tenth = addressFinding($review, 'should_fix', ['id' => 1_000_000_000]);

    expect(array_column(reviewTabOf()['items'], 'key'))->toBe(["finding:{$ninth->id}", "finding:{$tenth->id}"]);
});
