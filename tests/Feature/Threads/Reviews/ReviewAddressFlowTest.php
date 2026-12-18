<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\TurnMessageKind;
use App\Http\Resources\PullRequestThreadHoldData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\PendingSteeringMessage;
use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Prompts\ReviewAddressRules;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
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

it('posts the request as the person\'s message with its chip, and a second press joins the running turn', function (): void {
    $this->mock(ThreadMessageSender::class, function ($mock): void {
        $mock->shouldReceive('send')->once()->withArgs(fn (Thread $thread, $user, ThreadMessageInput $input): bool => $input->text === 'Address the review feedback on #214' && $input->intent === ReviewAddressFlow::INTENT_ADDRESS && $user->is($this->jane))
            ->andReturn(new ThreadMessageResult('sent', 'u', null));
    });

    $this->actingAs($this->jane)->post(route('threads.reviews.address', $this->thread), ['number' => 214])->assertSessionHas('success');

    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => 'x', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #214', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    $this->actingAs($this->jane)->post(route('threads.reviews.address', $this->thread), ['number' => 214])->assertSessionHas('success', 'Yak is already addressing the review feedback.');
});

it('sends the ticked findings of a quick review as a short apply turn', function (): void {
    $nit = addressFinding($this->review, 'consider');
    $this->mock(ThreadMessageSender::class, function ($mock) use ($nit): void {
        $mock->shouldReceive('send')->once()->withArgs(fn ($thread, $user, ThreadMessageInput $input): bool => $input->intent === ReviewAddressFlow::INTENT_APPLY && $input->text === "Apply 1 review fix on #214: finding:{$nit->id} (app/Exports/UsageCsv.php:3).")
            ->andReturn(new ThreadMessageResult('sent', 'u', null));
    });

    $this->actingAs($this->jane)->post(route('threads.reviews.apply', [$this->thread, 214]), ['findings' => [$nit->id, 999999]])->assertSessionHas('success');
});

it('leaves a guest thread read-only and refuses a pull request the thread does not hold', function (): void {
    $guest = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $guest->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'targets_external_pr' => true]);
    addressPullRequest($guest, 214);

    $this->actingAs($this->jane)->post(route('threads.reviews.address', $guest), ['number' => 214])->assertSessionHas('error', 'This thread does not hold #214, so it cannot address its review.');
    $this->actingAs($this->jane)->post(route('threads.reviews.address', $this->thread), ['number' => 999])->assertSessionHas('error');

    expect(ThreadReviewsData::for($guest, $this->jane)['address']['pullRequests'][0]['canAddress'])->toBeFalse();
});

it('changes nothing while thread reviews are off', function (): void {
    config()->set('yak.pr_review.thread_reviews', false);

    expect(ThreadReviewsData::for($this->thread, $this->jane))->not->toHaveKey('address');
    expect(PullRequestThreadHoldData::for('acme/app', 214, $this->jane))->toBeNull();
    $this->actingAs($this->jane)->post(route('threads.reviews.address', $this->thread), ['number' => 214])->assertSessionHas('error', 'Addressing review feedback from a thread is off.');
});

it('covers the pull requests of sub-threads from the main thread, and leaves their follow-up review to them', function (): void {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/128']);
    addressPullRequest($child, 128);
    addressFinding(addressReview(128), 'should_fix');
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    actAs($this->jane);

    $listing = app(YakToolRouter::class)->handle($this->thread, new YakToolCall('c1', 'review_items', []))->content;

    expect($listing)->toContain('#214 (acme/app), held by this thread')
        ->and($listing)->toContain("#128 (acme/app), held by sub-thread {$child->public_id}")
        ->and(ReviewAddressItem::query()->distinct()->pluck('pr_number')->sort()->values()->all())->toBe([128, 214]);

    expect(app(YakToolRouter::class)->handle($this->thread, new YakToolCall('c2', 'request_follow_up_review', ['pr' => 128]))->content)->toContain('A sub-thread holds #128');

    $this->mock(ThreadMessageSender::class, fn ($mock) => $mock->shouldReceive('send')->once()->withArgs(fn ($thread, $user, ThreadMessageInput $input): bool => $input->text === 'Address the review feedback on #214 and #128')->andReturn(new ThreadMessageResult('sent', 'u', null)));
    ThreadTurns::activeTurn($this->thread)?->update(['turn_state' => 'completed']);
    $this->actingAs($this->jane)->post(route('threads.reviews.address', $this->thread))->assertSessionHas('success');
});

it('lets late deep review results join the running plan and withdraws their questions', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    $withdrawn = addressFinding($this->review, 'should_fix');
    app(ReviewAddressItems::class)->syncPlan($this->thread, $run, app(ReviewAddressItems::class)->openItems($this->thread));
    app(ReviewQuestionCards::class)->ask($this->thread, $run, [['item' => "finding:{$withdrawn->id}", 'header' => 'Scope', 'question' => 'Keep it?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]);
    $withdrawn->update(['resolution_status' => 'withdrawn']);
    $added = addressFinding($this->review, 'must_fix', ['source' => PrReviewFinding::SOURCE_DEEP]);
    $steered = [];
    $this->partialMock(ThreadTurns::class, function ($mock) use (&$steered): void {
        $mock->shouldReceive('steer')->andReturnUsing(function ($thread, string $text) use (&$steered) {
            $steered[] = $text;

            return new PendingSteeringMessage;
        });
    });

    app(ReviewAddressFlow::class)->deepReviewFinished($this->review->pr_url);

    expect(ReviewAddressItem::query()->where('item_key', "finding:{$withdrawn->id}")->value('status'))->toBe('withdrawn')
        ->and(ReviewAddressItem::query()->where('item_key', "finding:{$added->id}")->value('status'))->toBe('queued')
        ->and(app(ReviewQuestionCards::class)->open($this->thread)->steps[0]['removedReason'])->toBe('Deep review withdrew this finding.')
        ->and($steered[0])->toContain("New on the plan: finding:{$added->id}")
        ->and($steered[0])->toContain("Off the plan, do not work on them: finding:{$withdrawn->id}");
});

it('stops the address turn when the pull request merges, drops the cards and says what is left', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    app(ReviewAddressItems::class)->syncPlan($this->thread, $run, app(ReviewAddressItems::class)->openItems($this->thread));
    app(ReviewQuestionCards::class)->ask($this->thread, $run, [['header' => 'Scope', 'question' => 'Keep it?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]);
    $this->partialMock(ThreadTurns::class, fn ($mock) => $mock->shouldReceive('steer')->once()->withArgs(fn ($thread, string $text): bool => str_contains($text, '#214 was merged') && str_contains($text, '(1 item)'))->andReturn(new PendingSteeringMessage));

    app(ReviewAddressFlow::class)->pullRequestEnded($this->review->pr_url, true);

    expect(app(ReviewQuestionCards::class)->open($this->thread))->toBeNull()
        ->and(ReviewAddressItem::query()->sole()->status)->toBe('skipped')
        ->and(ThreadReviewsData::for($this->thread, $this->jane)['address']['plan']['closedNote'])->toBe('#214 was merged before Yak finished.');
});

it('offers a thread to a pull request no thread holds, and opens the one that does', function (): void {
    expect(PullRequestThreadHoldData::for('acme/app', 214, $this->jane))->toMatchArray(['isHeld' => true, 'threadUrl' => route('threads.show', $this->thread->public_id)]);
    expect(PullRequestThreadHoldData::for('acme/app', 77, $this->jane))->toBe(['isHeld' => false, 'threadUrl' => null, 'startUrl' => route('threads.new', ['address' => 'acme/app#77'])]);

    YakTask::query()->whereKey($this->review->yak_task_id)->update(['branch_name' => 'feature/usage-export', 'description' => 'Review PR #214: Export usage as CSV']);
    $this->actingAs($this->jane);

    expect(PullRequestThreadHoldData::start('acme/app#214'))->toBe([
        'work' => ['repo' => 'acme/app', 'branch' => 'feature/usage-export', 'pullRequest' => ['number' => 214, 'title' => 'Export usage as CSV'], 'thread' => null],
        'text' => 'Address the review feedback on #214',
    ]);

    $this->withoutVite()->get('/pr-reviews/for/acme/app/214')->assertInertia(fn (Assert $page) => $page->where('threadHold.isHeld', true));
    $this->withoutVite()->get(route('threads.new', ['address' => 'acme/app#214']))->assertInertia(fn (Assert $page) => $page->where('addressStart.text', 'Address the review feedback on #214'));
});

it('offers Apply on a quick review only until Yak addresses the feedback', function (): void {
    $this->review->update(['verdict' => 'Approve with suggestions', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
    $this->finding->update(['severity' => 'consider']);
    $quickApply = fn (): array => ThreadReviewsData::for($this->thread, $this->jane)['address']['quickApply'];

    expect($quickApply())->toHaveCount(1);

    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => 'x', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #214', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    expect($quickApply())->toBe([]);
});

it('tells the agent to settle most feedback itself, only while thread reviews are on', function (): void {
    expect(ReviewAddressRules::text($this->thread))->toContain('Handle most feedback on your own')->toContain('Ask only when the answer is not in the repository');

    config()->set('yak.pr_review.thread_reviews', false);

    expect(ReviewAddressRules::text($this->thread))->toBeNull();
});
