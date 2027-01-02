<?php

use App\Http\Resources\ReviewStatusData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\PrReviewComment;
use App\Models\PrReviewRating;
use App\Models\PrTeammateReviewThread;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewQuestionCards;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->run = loopCaseTurn($this->thread);
});

/** @return array<string, mixed> */
function loopCaseTab(?Thread $thread = null): array
{
    return ThreadReviewsData::for($thread ?? test()->thread, test()->jane)['tabs'][0];
}

/** @param array<string, mixed> $attributes */
function loopCaseTabPlan(string $key, string $status, array $attributes = []): ReviewAddressItem
{
    return loopCasePlan(test()->thread, $key, $status, ['task_run_id' => test()->run->id, ...$attributes]);
}

/** @param array<string, mixed> $facts */
function loopCaseStepOf(string $key, string $id = 's1', array $facts = []): array
{
    return [...reviewStep($key), 'id' => $id, ...$facts];
}

it('gives each item the one state a person reads, from the finding, the open card, the turn and the plan', function (): void {
    $findings = [];
    $add = function (string $name, string $severity = 'should_fix', array $attributes = []) use (&$findings): string {
        $findings[$name] = addressFinding($this->review, $severity, $attributes);

        return "finding:{$findings[$name]->id}";
    };
    $asked = $add('asked', attributes: ['is_question' => true]);
    loopCaseTabPlan($add('fixing', 'must_fix'), 'fixing');
    loopCaseTabPlan($add('fixed', attributes: ['proof_status' => 'reproduced', 'category' => 'Security']), 'fixed', ['sha' => str_repeat('c', 40), 'reply_body' => 'Done.', 'reply_status' => 'failed', 'reply_error' => 'GitHub said no.']);
    loopCaseTabPlan($add('left', 'consider', ['body' => '`$rows` holds a query, not rows.', 'proof_status' => 'guessed']), 'handled', ['why' => 'The other exports use the same name.']);
    $add('withdrawn', attributes: ['resolution_status' => 'withdrawn']);
    $add('declined', attributes: ['resolution_status' => 'wont_fix']);
    $add('untouched');
    loopCaseTabPlan($add('skipped'), 'skipped');
    loopCaseTabPlan($add('held'), 'held');
    loopCaseTabPlan($add('wontfix'), 'wont_fix');
    loopCaseTabPlan($add('queued'), 'queued', ['request' => 'option:Stream it', 'requested_by_user_id' => $this->jane->id, 'task_run_id' => null]);
    loopCaseTabPlan($add('asking'), 'asking', ['choice' => ['label' => 'Stream', 'reason' => 'Small', 'options' => []]]);
    $decided = $add('decided');
    loopCaseTabPlan($decided, 'handled');
    loopCaseTabPlan($add('rejected', attributes: ['resolution_status' => 'still_outstanding']), 'fixed', ['created_at' => now()->subHour()]);
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'state' => 'sent', 'steps' => [loopCaseStepOf($decided, facts: ['sentAt' => now()->toIso8601String(), 'answer' => ['choices' => ['CSV'], 'other' => 'Keep it', 'byName' => 'Jane Cooper']])]]);
    app(ReviewQuestionCards::class)->ask($this->thread, $this->run, [[
        'item' => $asked, 'header' => 'File name', 'question' => 'What should the file be called?', 'found' => 'Every export is usage.csv.', 'why' => 'Months overwrite each other.', 'recommendation' => 'It keeps months apart.',
        'options' => [['label' => 'Team and month', 'example' => 'acme-usage-2026-11.csv', 'description' => 'Each month gets its own file.', 'recommended' => true], ['label' => 'Team only', 'description' => 'Months still collide.']],
    ]]);
    PrReviewRating::factory()->create(['pr_review_finding_id' => $findings['fixed']->id, 'user_id' => $this->jane->id, 'value' => 'up']);
    PrReviewRating::factory()->create(['pr_review_finding_id' => $findings['left']->id, 'user_id' => User::factory()->create()->id, 'value' => 'down']);

    $tab = loopCaseTab();
    $byId = collect($tab['items'])->keyBy('findingId');
    $item = fn (string $name): array => $byId[$findings[$name]->id];
    $states = fn (array $items): array => array_map(fn (string $name): string => $items[$findings[$name]->id]['state'], array_combine(array_keys($findings), array_keys($findings)));

    expect($states($byId->all()))->toBe(['asked' => 'decide', 'fixing' => 'fixing', 'fixed' => 'fixed', 'left' => 'already_fine', 'withdrawn' => 'withdrawn', 'declined' => 'wont_fix', 'untouched' => 'open', 'skipped' => 'left', 'held' => 'held', 'wontfix' => 'wont_fix', 'queued' => 'open', 'asking' => 'open', 'decided' => 'decided', 'rejected' => 'open'])
        ->and($item('asked'))->toMatchArray(['stepId' => 's1', 'question' => ['text' => 'What should the file be called?', 'threadId' => null]])
        ->and($item('fixed'))->toMatchArray(['sha' => 'ccccccc', 'commitUrl' => LOOP_CASE_URL . '/commits/' . str_repeat('c', 40), 'proof' => 'reproduced', 'category' => 'Security', 'confirmedInRound' => null, 'stepId' => null])
        ->and($item('fixed')['reply'])->toMatchArray(['threadId' => $this->thread->public_id, 'body' => 'Done.', 'status' => 'failed', 'error' => 'GitHub said no.'])
        ->and($item('fixed')['rating']['value'])->toBe('up')
        ->and($item('left'))->toMatchArray(['reason' => 'The other exports use the same name.', 'sentence' => '`$rows` holds a query, not rows.', 'proof' => null, 'reply' => null, 'request' => null])
        ->and($item('left')['rating']['value'])->toBeNull()
        ->and($item('decided')['answer'])->toBe(['choices' => ['CSV'], 'note' => 'Keep it', 'byName' => 'Jane Cooper'])
        ->and($item('queued')['request'])->toBe(['kind' => 'option', 'option' => 'Stream it', 'byName' => 'Jane Cooper', 'canUndo' => true])
        ->and($item('asking')['choice']['label'])->toBe('Stream')
        ->and(collect($tab['items'])->pluck('severity')->unique()->values()->all())->toBe(['must_fix', 'should_fix', 'consider'])
        ->and(array_column($tab['commits'], 'sha'))->toBe(['ccccccc']);

    $step = ThreadReviewsData::for($this->thread, $this->jane)['address']['questions']['steps'][0];
    expect($step)->toMatchArray(['found' => 'Every export is usage.csv.', 'why' => 'Months overwrite each other.', 'recommendation' => 'It keeps months apart.'])
        ->and($step['options'][0])->toMatchArray(['example' => 'acme-usage-2026-11.csv', 'description' => 'Each month gets its own file.']);

    // While a turn runs, what waits in the plan is being worked on, and none of it is a try yet.
    $this->run->update(['turn_state' => 'running']);
    $running = collect(loopCaseTab()['items'])->keyBy('findingId')->all();
    expect($states($running))->toMatchArray(['queued' => 'queued', 'asking' => 'fixing'])
        ->and($running[$findings['fixed']->id]['tries'])->toBe([])
        ->and($item('fixed')['tries'])->toHaveCount(1);
});

it('lists each round and deep review, the confirmed fixes, a teammate item and the checks', function (): void {
    $this->review->update(['deep_review' => ['status' => 'done'], 'pipeline' => ['deep' => ['finished_at' => '2026-01-02T03:04:05+00:00']], 'summary' => str_repeat('a', 300), 'github_review_id' => 555]);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $this->review->id]);
    $confirmed = addressFinding($this->review, 'must_fix', ['pr_review_comment_id' => $comment->id]);
    addressFinding($this->review, 'must_fix', ['source' => 'deep', 'proof_status' => 'reproduced']);
    addressFinding($this->review, 'should_fix', ['resolution_status' => 'withdrawn']);
    addressFinding($this->review, 'consider');
    addressFinding($this->review, 'should_fix', ['is_question' => true]);
    loopCaseTabPlan("finding:{$confirmed->id}", 'fixed', ['sha' => str_repeat('d', 40)]);
    loopCaseTabPlan('thread:0', 'fixed', ['kind' => 'teammate_thread', 'source' => 'teammate', 'author_login' => 'priya-shah', 'summary' => 'Please add a header row.', 'sha' => str_repeat('e', 40), 'updated_at' => now()->subHour()]);
    $open = PrTeammateReviewThread::factory()->create(['pr_url' => LOOP_CASE_URL, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'sam', 'author_github_id' => 7001, 'author_permitted' => true, 'body' => 'Rename it.']);
    $second = addressReview(214, ['review_scope' => 'incremental', 'verdict' => 'Approve', 'deep_review' => ['status' => 'running']]);
    $confirmed->update(['resolution_status' => 'fixed']);
    $comment->update(['resolved_in_review_id' => $second->id]);
    ThreadRepository::query()->update(['ci_status' => 'passing', 'ci_checks' => json_encode([['name' => 'tests', 'state' => 'passing'], ['name' => 'lint', 'state' => 'neutral'], ['name' => 'docs', 'state' => 'skipped'], ['name' => 'audit', 'state' => 'failing']])]);

    $tab = loopCaseTab();
    [$first, $deep, $next, $running] = $tab['rounds'];
    $items = collect($tab['items']);

    expect(array_column($tab['rounds'], 'key'))->toBe(['r1', 'deep1', 'r2', 'deep2'])
        ->and($first)->toMatchArray(['state' => 'done', 'sha' => 'a41c9e2', 'verdict' => 'Changes needed', 'summary' => str_repeat('a', 240) . '...', 'githubUrl' => LOOP_CASE_URL . '#pullrequestreview-555'])
        ->and($first['counts'])->toMatchArray(['found' => 4, 'mustFix' => 1, 'shouldFix' => 1, 'nits' => 1, 'questions' => 1, 'confirmed' => 0])
        ->and($deep)->toMatchArray(['kind' => 'deep', 'state' => 'done', 'at' => '2026-01-02T03:04:05+00:00'])
        ->and($deep['counts'])->toMatchArray(['found' => 1, 'mustFix' => 1, 'proved' => 1, 'withdrawn' => 1])
        ->and($next)->toMatchArray(['scope' => 'incremental', 'verdict' => 'Looks good'])
        ->and($next['counts']['confirmed'])->toBe(1)
        ->and($running['state'])->toBe('running')
        ->and($items->firstWhere('findingId', $confirmed->id))->toMatchArray(['state' => 'confirmed', 'confirmedInRound' => 2, 'foundIn' => ['kind' => 'round', 'round' => 1]])
        ->and($items->firstWhere('key', 'thread:0'))->toMatchArray(['state' => 'fixed', 'authorLogin' => 'priya-shah', 'sentence' => 'Please add a header row.', 'foundIn' => ['kind' => 'github', 'round' => null]])
        ->and($items->firstWhere('key', "thread:{$open->id}"))->toMatchArray(['state' => 'open', 'authorLogin' => 'sam', 'sentence' => 'Rename it.', 'source' => 'teammate'])
        ->and($items->pluck('source')->slice(-2)->values()->all())->toBe(['teammate', 'teammate'])
        ->and(array_column($tab['commits'], 'sha'))->toBe(['eeeeeee', 'ddddddd'])
        ->and($tab['commits'][1]['itemKeys'])->toBe(["finding:{$confirmed->id}"])
        ->and($tab['checks'])->toBe(['state' => 'passed', 'passed' => 3, 'total' => 4]);

    foreach (['failing' => 'failed', 'running' => 'running', null => 'none'] as $status => $state) {
        ThreadRepository::query()->update(['ci_status' => $status ?: null]);
        expect(loopCaseTab()['checks']['state'])->toBe($state);
    }

    foreach ([['status' => 'failed', 'state' => 'failed'], ['status' => 'pending', 'held' => ['until' => 'x'], 'state' => 'held']] as $deepReview) {
        $second->update(['deep_review' => array_diff_key($deepReview, ['state' => 0])]);
        expect(loopCaseTab()['rounds'][3]['state'])->toBe($deepReview['state']);
    }
});

it('lists a problem that came back once, with each try and what the next review said about it', function (): void {
    $first = addressFinding($this->review, 'must_fix', ['body' => 'A line break in a name starts a new row.', 'resolution_status' => 'still_outstanding']);
    $this->travel(5)->minutes();
    loopCaseTabPlan("finding:{$first->id}", 'fixed', ['why' => 'Put quotes around the name.', 'sha' => str_repeat('a', 40), 'review_answer' => 'A line break still starts a new row.']);
    $this->travel(5)->minutes();
    $second = addressFinding(addressReview(214), 'must_fix', ['repeats_finding_id' => $first->id]);
    $this->travel(5)->minutes();
    loopCaseTabPlan("finding:{$second->id}", 'held', ['why' => 'The import test failed.']);
    loopCaseTabPlan("finding:{$second->id}", 'skipped', ['task_run_id' => loopCaseTurn($this->thread)->id]);
    loopCaseTabPlan("finding:{$second->id}", 'fixing', ['task_run_id' => loopCaseTurn($this->thread)->id]);
    $this->travel(5)->minutes();
    $third = addressFinding(addressReview(214), 'must_fix', ['repeats_finding_id' => $second->id]);

    $items = loopCaseTab()['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['key' => "finding:{$third->id}", 'state' => 'open', 'earlierKeys' => ["finding:{$second->id}", "finding:{$first->id}"]])
        ->and($items[0]['tries'][0])->toBe(['round' => 1, 'outcome' => 'fixed', 'what' => 'Put quotes around the name.', 'sha' => 'aaaaaaa', 'commitUrl' => LOOP_CASE_URL . '/commits/' . str_repeat('a', 40), 'review' => 'A line break still starts a new row.'])
        ->and($items[0]['tries'][1])->toBe(['round' => 2, 'outcome' => 'failed', 'what' => 'The import test failed.', 'sha' => null, 'commitUrl' => null, 'review' => null])
        ->and(array_column($items[0]['tries'], 'outcome'))->toBe(['fixed', 'failed', 'left', 'not_pushed']);
});

it('lists every open question, also about a finding of a replaced review, and keeps what an earlier turn decided', function (): void {
    $replaced = addressFinding($this->review, 'must_fix');
    $settled = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    $forgotten = addressFinding($this->review, 'should_fix');
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'state' => 'open', 'steps' => [loopCaseStepOf("finding:{$replaced->id}"), loopCaseStepOf("finding:{$settled->id}", 's2')]]);
    $this->review->update(['dismissed_at' => now()]);
    $new = addressFinding(addressReview(214), 'must_fix');
    loopCaseTabPlan("finding:{$new->id}", 'handled');
    loopCaseTabPlan("finding:{$new->id}", 'queued', ['task_run_id' => loopCaseTurn($this->thread)->id]);
    $review = addressReview(214, ['review_scope' => 'incremental']);
    $ninth = addressFinding($review, 'must_fix', ['id' => 999_999_999]);
    $tenth = addressFinding($review, 'must_fix', ['id' => 1_000_000_000]);

    $tab = loopCaseTab();
    $items = collect($tab['items'])->keyBy('findingId');

    expect($items[$replaced->id]['state'])->toBe('decide')
        ->and($items[$settled->id])->toMatchArray(['state' => 'confirmed', 'foundIn' => ['kind' => 'round', 'round' => 1]])
        ->and($items->has($forgotten->id))->toBeFalse()
        ->and($items[$new->id]['state'])->toBe('already_fine')
        ->and(array_slice(array_values(array_intersect(array_column($tab['items'], 'findingId'), [$ninth->id, $tenth->id])), 0))->toBe([$ninth->id, $tenth->id])
        ->and(array_column($tab['rounds'], 'number'))->toBe([1, 2, 3]);

    app(ReviewQuestionCards::class)->withdrawSettled($this->thread);

    expect(ReviewQuestionCards::waitingItemKeys($this->thread->id))->toBe(["finding:{$replaced->id}"]);
});

it('shows the question of a sub-thread on its main thread, with the thread to answer in', function (): void {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    ThreadRepository::query()->where('thread_id', $this->thread->id)->update(['thread_id' => $child->id]);
    YakTask::query()->where('thread_id', $this->thread->id)->update(['pr_url' => null]);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'pr_url' => LOOP_CASE_URL]);
    $asked = addressFinding($this->review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    ReviewQuestionCard::factory()->create(['thread_id' => $child->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);
    $again = addressFinding(addressReview(214), 'should_fix', ['repeats_finding_id' => $asked->id]);

    $items = loopCaseTab()['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['key' => "finding:{$again->id}", 'state' => 'decide', 'question' => ['text' => 'Which name?', 'threadId' => $child->public_id]])
        ->and(loopCaseTab($child)['items'][0]['question'])->toBe(['text' => 'Which name?', 'threadId' => null]);
});

it('sends the note a person wrote with the answer, picked option or not', function (): void {
    $step = fn (string $id, string $header, string $question): array => [...loopCaseStepOf('', $id), 'itemKey' => null, 'header' => $header, 'question' => $question, 'options' => [['label' => 'Team', 'description' => '', 'recommended' => true], ['label' => 'Month', 'description' => '', 'recommended' => false]]];
    $cards = app(ReviewQuestionCards::class);
    $card = ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'steps' => [$step('s1', 'File name', 'What name?'), $step('s2', 'Volume', 'Big teams?')]]);

    $card = $cards->answer($card, $this->jane, ['s1' => ['choices' => ['Team'], 'other' => 'Add the month too'], 's2' => ['choices' => [], 'other' => 'Ask finance first']]);

    expect($cards->textForClaude($card->steps))->toContain('File name: What name? → Team; and they added: "Add the month too" (answered by Jane Cooper)')
        ->toContain('Volume: Big teams? → no option picked, they wrote: "Ask finance first" (answered by Jane Cooper)');
});

it('keeps what it reads for several pull requests at once apart, with the status each has on its own', function (): void {
    $pullRequests = [LOOP_CASE_URL => ['thread' => $this->thread, 'review' => $this->review]];

    foreach ([215, 216] as $number) {
        $child = Thread::factory()->child($this->thread)->create();
        $pullRequests[addressPullRequest($child, $number)->pull_request_url] = ['thread' => $child, 'review' => addressReview($number)];
    }

    $expected = [];

    foreach ($pullRequests as $url => ['thread' => $thread, 'review' => $review]) {
        $finding = addressFinding($review);
        $comment = PrTeammateReviewThread::factory()->create(['pr_url' => $url, 'pr_number' => $review->pr_number, 'repo' => 'acme/app']);
        $expected[$url] = ["finding:{$finding->id}", "thread:{$comment->id}"];
    }

    // Each has a state of its own: one is open, one waits for an answer, one has a fix that did not work.
    [, $asked, $held] = array_values($pullRequests);
    ReviewQuestionCard::factory()->create(['thread_id' => $asked['thread']->id, 'state' => 'open', 'steps' => [reviewStep($expected[$asked['review']->pr_url][0])]]);
    loopCasePlan($held['thread'], $expected[$held['review']->pr_url][0], 'held', ['pr_url' => $held['review']->pr_url, 'pr_number' => 216]);

    $tabs = collect(ThreadReviewsData::for($this->thread, $this->jane)['tabs'])->keyBy('url');

    expect($tabs->keys()->all())->toBe(array_keys($expected))
        ->and($tabs->pluck('status.key')->unique())->toHaveCount(2)
        ->and($tabs->pluck('status.counts')->map(fn (array $counts): array => [$counts['questions'], $counts['stuck']])->all())->toBe([[0, 0], [1, 0], [0, 1]]);

    foreach ($expected as $url => $keys) {
        $row = ThreadRepository::query()->where('pull_request_url', $url)->sole();

        expect(array_column($tabs[$url]['items'], 'key'))->toBe([$keys[0]])
            ->and(array_column($tabs[$url]['feedback']['items'], 'key'))->toBe([$keys[1]])
            ->and($tabs[$url]['status'])->toBe(ReviewStatusData::for($row));
    }
});
