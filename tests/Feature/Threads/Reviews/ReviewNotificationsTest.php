<?php

use App\Enums\TurnState;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewLoopNotices;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_url', $this->url)->firstOrFail();
    $this->sent = [];
    $this->mock(ThreadPush::class)->shouldReceive('send')->andReturnUsing(function (PushEvent $event, $thread, $recipients, string $body) {
        $this->sent[] = [$event, $body];

        return 1;
    });
    $this->notify = fn () => app(ReviewLoopNotices::class)->send(($this->row)());
});

it('tells the people of the thread about a question once', function (): void {
    $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [['id' => 's1', 'itemKey' => "finding:{$asked->id}", 'findingId' => null, 'question' => 'Which name?', 'options' => [], 'removedReason' => null, 'sentAt' => null, 'answer' => null]]]);

    ($this->notify)();
    ($this->notify)();

    expect($this->sent)->toHaveCount(1)->and($this->sent[0][0])->toBe(PushEvent::NeedsYou);
});

it('tells them once when the loop is stuck, and not when a person stopped it', function (): void {
    addressFinding($this->review, 'must_fix');
    ($this->row)()->update(['review_rounds' => 3, 'review_stopped_for' => 'rounds']);

    ($this->notify)();
    ($this->notify)();

    expect($this->sent)->toHaveCount(1);

    $this->sent = [];
    ($this->row)()->update(['review_stopped_for' => 'person', 'review_notified_for' => null]);
    ($this->notify)();

    expect($this->sent)->toBe([]);
});

it('says reviewed once per loop, never once per round, and again after a person acts', function (): void {
    ($this->row)()->update(['review_rounds' => 2, 'ci_status' => 'passing']);

    ($this->notify)();
    ($this->row)()->update(['review_rounds' => 3]);
    ($this->notify)();

    expect($this->sent)->toHaveCount(1)->and($this->sent[0][0])->toBe(PushEvent::PullRequest);

    app(ReviewLoop::class)->personActed($this->url);
    ($this->row)()->update(['review_rounds' => 1]);
    ($this->notify)();

    expect($this->sent)->toHaveCount(2);
});

it('sends nothing for a review that needed no loop', function (): void {
    ($this->notify)();

    expect($this->sent)->toBe([]);
});
