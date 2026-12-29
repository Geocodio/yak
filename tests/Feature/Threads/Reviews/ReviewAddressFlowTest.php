<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\PullRequestThreadHoldData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\PendingSteeringMessage;
use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\ReviewAddressRules;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewFixTurn;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->finding = addressFinding($this->review, 'must_fix');
});

it('posts the request as the person\'s message with its chip, joins a running turn and refuses what the thread does not hold', function (): void {
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()
        ->withArgs(fn (Thread $thread, User $person, ThreadMessageInput $input): bool => $input->text === 'Address the review feedback on #214' && $input->intent === ReviewAddressFlow::INTENT_ADDRESS && $person->is($this->jane))
        ->andReturn(new ThreadMessageResult('sent', 'u', null));
    $this->actingAs($this->jane);

    $this->post(route('threads.reviews.address', $this->thread), ['number' => 214])->assertSessionHas('success');

    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => '3f0c1c52-6f0e-4b1c-9a53-0c8f5a1d2101', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #214', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);
    $this->post(route('threads.reviews.address', $this->thread), ['number' => 214])->assertSessionHas('success', 'Yak is already addressing the review feedback.');

    $guest = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $guest->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'targets_external_pr' => true]);
    addressPullRequest($guest, 214);

    $this->post(route('threads.reviews.address', $guest), ['number' => 214])->assertSessionHas('error', 'This thread does not hold #214, so it cannot address its review.');
    $this->post(route('threads.reviews.address', $this->thread), ['number' => 999])->assertSessionHas('error', 'This thread does not hold #999, so it cannot address its review.');
    expect(ThreadReviewsData::for($guest, $this->jane)['address']['pullRequests'][0]['canAddress'])->toBeFalse();
});

it('lets nobody address a thread they cannot drive', function (): void {
    $this->thread->update(['visibility' => 'private']);

    expect(fn () => app(ReviewAddressFlow::class)->addressable($this->thread, User::factory()->create(), 214))
        ->toThrow(ThreadActionRefused::class, 'You cannot send messages to this thread.');
});

it('covers the pull requests of sub-threads from the main thread and leaves their follow-up review to them', function (): void {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/128']);
    addressPullRequest($child, 128);
    addressFinding(addressReview(128));
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    actAs($this->jane);
    $tool = fn (string $name, array $input = []): string => app(YakToolRouter::class)->handle($this->thread, new YakToolCall('c1', $name, $input))->content;

    expect($tool('review_items'))->toContain('#214 (acme/app), held by this thread')
        ->toContain("#128 (acme/app), held by sub-thread {$child->public_id}")
        ->and(ReviewAddressItem::query()->distinct()->pluck('pr_number')->sort()->values()->all())->toBe([128, 214])
        ->and($tool('request_follow_up_review', ['pr' => 128]))->toContain('A sub-thread holds #128')
        ->and(ReviewAddressRules::text($this->thread))->toContain('Handle most feedback on your own')->toContain('Ask only when the answer is not in the repository');

    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()
        ->withArgs(fn ($thread, $person, ThreadMessageInput $input): bool => $input->text === 'Address the review feedback on #214 and #128')
        ->andReturn(new ThreadMessageResult('sent', 'u', null));
    ThreadTurns::activeTurn($this->thread)?->update(['turn_state' => 'completed']);
    $this->actingAs($this->jane)->post(route('threads.reviews.address', $this->thread))->assertSessionHas('success');
});

it('lets late deep review results join the running plan and withdraws their questions', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    $withdrawn = addressFinding($this->review);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread));
    app(ReviewQuestionCards::class)->ask($this->thread, $run, [['item' => "finding:{$withdrawn->id}", 'header' => 'Scope', 'question' => 'Keep it?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]);
    $withdrawn->update(['resolution_status' => 'withdrawn']);
    $added = addressFinding($this->review, 'must_fix', ['source' => PrReviewFinding::SOURCE_DEEP]);
    $steered = [];
    $this->partialMock(ThreadTurns::class)->shouldReceive('steer')->andReturnUsing(function ($thread, string $text) use (&$steered) {
        $steered[] = $text;

        return new PendingSteeringMessage;
    });

    app(ReviewAddressFlow::class)->deepReviewFinished($this->review->pr_url);

    expect(ReviewAddressItem::query()->where('item_key', "finding:{$withdrawn->id}")->value('status'))->toBe('withdrawn')
        ->and(ReviewAddressItem::query()->where('item_key', "finding:{$added->id}")->value('status'))->toBe('queued')
        ->and(app(ReviewQuestionCards::class)->open($this->thread)->steps[0]['removedReason'])->toBe('Deep review withdrew this finding.')
        ->and($steered[0])->toContain("New on the plan: finding:{$added->id}")->toContain("Off the plan, do not work on them: finding:{$withdrawn->id}");
});

it('keeps a finding that two fixes did not solve out of a running fix turn when a late review brings it back', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => ReviewFixTurn::SOURCE, 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread));
    foreach ([1, 2] as $try) {
        ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->review->pr_url, 'item_key' => 'finding:9001', 'status' => 'fixed', 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'completed'])->id]);
    }
    addressFinding($this->review, 'must_fix', ['repeats_finding_id' => 9001]);
    $new = addressFinding($this->review, 'must_fix');
    $this->partialMock(ThreadTurns::class)->shouldReceive('steer')->andReturn(new PendingSteeringMessage);

    app(ReviewAddressFlow::class)->deepReviewFinished($this->review->pr_url);

    expect(ReviewAddressItem::query()->where('task_run_id', $run->id)->pluck('item_key')->all())
        ->toEqualCanonicalizing(["finding:{$this->finding->id}", "finding:{$new->id}"]);
});

it('stops the address turn when the pull request merges, drops the cards and says what is left', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    $items = app(ReviewAddressItems::class);
    $items->syncPlan($this->thread, $run, $items->openItems($this->thread));
    app(ReviewQuestionCards::class)->ask($this->thread, $run, [['header' => 'Scope', 'question' => 'Keep it?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]);
    $this->partialMock(ThreadTurns::class)->shouldReceive('steer')->once()
        ->withArgs(fn ($thread, string $text): bool => str_contains($text, '#214 was merged') && str_contains($text, '(1 item)'))
        ->andReturn(new PendingSteeringMessage);

    app(ReviewAddressFlow::class)->pullRequestEnded($this->review->pr_url, true);

    expect(app(ReviewQuestionCards::class)->open($this->thread))->toBeNull()
        ->and(ReviewAddressItem::query()->sole()->status)->toBe('skipped')
        ->and(ThreadReviewsData::for($this->thread, $this->jane)['address']['plan']['closedNote'])->toBe('#214 was merged before Yak finished.');
});

it('offers a thread to a pull request no thread holds, and opens the one that does', function (): void {
    expect(PullRequestThreadHoldData::for('acme/app', 214, $this->jane))->toMatchArray(['isHeld' => true, 'threadUrl' => route('threads.show', $this->thread->public_id)])
        ->and(PullRequestThreadHoldData::for('acme/app', 77, $this->jane))->toBe(['isHeld' => false, 'threadUrl' => null, 'startUrl' => route('threads.new', ['address' => 'acme/app#77'])]);

    YakTask::query()->whereKey($this->review->yak_task_id)->update(['branch_name' => 'feature/usage-export', 'description' => 'Review PR #214: Export usage as CSV']);
    $this->actingAs($this->jane);

    expect(PullRequestThreadHoldData::start('acme/app#214'))->toBe([
        'work' => ['repo' => 'acme/app', 'branch' => 'feature/usage-export', 'pullRequest' => ['number' => 214, 'title' => 'Export usage as CSV'], 'thread' => null],
        'text' => 'Address the review feedback on #214',
    ]);

    $this->withoutVite()->get('/pr-reviews/for/acme/app/214')->assertInertia(fn (Assert $page) => $page->where('threadHold.isHeld', true));
    $this->get(route('threads.new', ['address' => 'acme/app#214']))->assertInertia(fn (Assert $page) => $page->where('addressStart.text', 'Address the review feedback on #214'));

    $review = addressReview(9, repo: 'app');
    YakTask::query()->whereKey($review->yak_task_id)->update(['branch_name' => 'feature/x', 'description' => 'Review PR #9: Fix it']);

    expect(PullRequestThreadHoldData::start('app#9'))->toMatchArray(['text' => 'Address the review feedback on #9'])
        ->and(PullRequestThreadHoldData::start('app#9')['work']['repo'] ?? null)->toBe('app');
});
