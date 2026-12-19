<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadReviewsData;
use App\Jobs\RunYakReviewJob;
use App\Jobs\Threads\ResumeDeepReviewJob;
use App\Models\ActionRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);
    YakTask::query()->whereKey($this->review->yak_task_id)->update(['status' => TaskStatus::Pending]);
    $this->task = YakTask::query()->findOrFail($this->review->yak_task_id);
});

it('queues the resume on the request, once, and calls nobody', function (): void {
    Queue::fake();
    Http::preventStrayRequests();

    $this->actingAs($this->jane)->post(route('threads.reviews.resume-deep', [$this->thread, 214]), ['repo' => 'acme/app'])->assertRedirect();
    $this->actingAs($this->jane)->post(route('threads.reviews.resume-deep', [$this->thread, 214]), ['repo' => 'acme/app']);

    Queue::assertPushed(ResumeDeepReviewJob::class, 1);
    Queue::assertNotPushed(RunYakReviewJob::class);
    expect(ActionRun::query()->where('kind', 'resume-deep:acme/app#214')->value('status'))->toBe('pending');
    $this->actingAs($this->jane)->post(route('threads.reviews.resume-deep', [$this->thread, 999]), ['repo' => 'acme/app'])->assertNotFound();
});

it('refuses a review that is not held, and a person who cannot drive the thread', function (): void {
    Queue::fake();
    $this->thread->update(['visibility' => ThreadVisibility::Private]);

    $response = $this->actingAs(User::factory()->create())->post(route('threads.reviews.resume-deep', [$this->thread, 214]), ['repo' => 'acme/app']);
    expect($response->status())->toBeIn([403, 404]);

    $this->review->update(['deep_review' => ['status' => 'running']]);
    $this->actingAs($this->jane)->post(route('threads.reviews.resume-deep', [$this->thread, 214]), ['repo' => 'acme/app'])->assertNotFound();
    Queue::assertNothingPushed();
});

it('clears the hold and queues the review again with a one-shot override of the usage cap only', function (): void {
    Bus::fake()->except(ResumeDeepReviewJob::class);

    $this->actingAs($this->jane)->post(route('threads.reviews.resume-deep', [$this->thread, 214]), ['repo' => 'acme/app']);

    Bus::assertDispatched(RunYakReviewJob::class, fn (RunYakReviewJob $job): bool => $job->task->is($this->task));
    expect($this->review->refresh()->deep_review)->toMatchArray(['status' => 'pending', 'held' => null, 'usage_override' => true])
        ->and(ActionRun::query()->where('kind', 'resume-deep:acme/app#214')->value('status'))->toBe('done');
});

it('fails the run when the hold is gone before the job runs', function (): void {
    Bus::fake()->except(ResumeDeepReviewJob::class);
    $run = ActionRuns::start($this->thread, 'resume-deep:acme/app#214', $this->jane);
    $this->review->update(['deep_review' => ['status' => 'running']]);

    (new ResumeDeepReviewJob($run->id, 'acme/app', 214))->handle();

    Bus::assertNotDispatched(RunYakReviewJob::class);
    expect($run->refresh()->status)->toBe('failed')->and($run->message)->toBe('The deep review is no longer held.');
});

it('shows Resume only to someone who can drive the thread, and not on a merged pull request', function (): void {
    $props = fn (User $viewer): array => ThreadReviewsData::for($this->thread, $viewer)['pullRequests'][0];

    expect($props($this->jane))->toMatchArray(['state' => 'deep_held', 'canResumeDeep' => true, 'resumeDeep' => null]);

    $this->thread->update(['visibility' => ThreadVisibility::Private]);
    expect($props(User::factory()->create())['canResumeDeep'])->toBeFalse();
    $this->thread->update(['visibility' => ThreadVisibility::Team]);

    ThreadRepository::query()->where('thread_id', $this->thread->id)->update(['pull_request_state' => 'merged']);
    expect($props($this->jane)['canResumeDeep'])->toBeFalse();
});
