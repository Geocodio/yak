<?php

use App\Http\Resources\ThreadReviewsData;
use App\Models\PrReviewComment;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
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
