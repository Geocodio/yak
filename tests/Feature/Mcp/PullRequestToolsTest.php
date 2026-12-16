<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\ToolSource;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Repositories\RerunPullRequestReviewJob;
use App\Jobs\Threads\RefreshThreadSandboxJob;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\FixCi;
use App\Mcp\Tools\RequestPreview;
use App\Mcp\Tools\RequestRefresh;
use App\Mcp\Tools\RequestReview;
use App\Mcp\Tools\RequestWalkthrough;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function prTool(string $tool, array $arguments, ?User $person, ?Thread $from = null, ToolSource $source = ToolSource::Thread): array
{
    $response = app($tool)->handle(new Request($arguments), new ToolCaller($person, $from, $source));

    return [$response->isError(), (string) $response->content()];
}

function lastActionKind(Thread $target): ?string
{
    return ThreadEvent::query()->where('thread_id', $target->id)->where('type', 'action')->latest('sequence')->first()?->payload['kind'] ?? null;
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->ana = User::factory()->create(['name' => 'Ana Example']);
    $this->target = Thread::factory()->create(['title' => 'Fix login bug', 'repo' => 'acme/widgets']);
    $this->caller = Thread::factory()->create(['title' => 'fix-login-bug']);
    app(ThreadParticipants::class)->record($this->target, User::factory()->create());
});

it('refuses every pull request tool when no person is behind the turn', function (string $tool) {
    [$isError, $text] = prTool($tool, ['thread' => $this->target->public_id, 'repo' => 'acme/widgets', 'pr' => 42], null, $this->caller);

    expect($isError)->toBeTrue()->and($text)->toContain('No person is behind this turn');
    Queue::assertNothingPushed();
})->with([RequestReview::class, RequestWalkthrough::class, RequestRefresh::class, FixCi::class, RequestPreview::class]);

it('refuses a thread the person may not see, like an unknown one', function (string $tool) {
    $private = Thread::factory()->private(User::factory()->create())->create();

    [$isError, $text] = prTool($tool, ['thread' => $private->public_id], $this->ana, $this->caller);

    expect($isError)->toBeTrue()->and($text)->toContain('There is no thread with that id that you may read');
    Queue::assertNothingPushed();
})->with([RequestReview::class, RequestWalkthrough::class, RequestRefresh::class, FixCi::class, RequestPreview::class]);

it('queues the review of a thread with a pull request once, without calling GitHub', function () {
    YakTask::factory()->create(['thread_id' => $this->target->id, 'repo' => 'acme/widgets', 'pr_url' => 'https://github.com/acme/widgets/pull/42']);

    [$isError, $text] = prTool(RequestReview::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    [$secondError, $second] = prTool(RequestReview::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($isError)->toBeFalse()->and($text)->toStartWith('Queued.')
        ->and($secondError)->toBeFalse()->and($second)->toBe('A review of that pull request is already queued.')
        ->and(lastActionKind($this->target))->toBe('review.requested');
    Queue::assertPushed(RunThreadTaskActionJob::class, 1);
});

it('says when the thread has no pull request to review', function () {
    [$isError, $text] = prTool(RequestReview::class, ['thread' => $this->target->public_id], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toBe('This thread has nothing to review.');
    Queue::assertNothingPushed();
});

it('queues the review of a pull request by repository and number once', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);

    [$isError, $text] = prTool(RequestReview::class, ['repo' => 'acme/widgets', 'pr' => 42], $this->ana, null, ToolSource::Device);
    [, $second] = prTool(RequestReview::class, ['repo' => 'acme/widgets', 'pr' => 42], $this->ana, null, ToolSource::Device);

    expect($isError)->toBeFalse()->and($text)->toBe('Queued. Yak reads pull request #42 and starts the review.')
        ->and($second)->toBe('A review of that pull request is already queued.');
    Queue::assertPushed(RerunPullRequestReviewJob::class, fn ($job) => $job->number === 42);
    Queue::assertPushed(RerunPullRequestReviewJob::class, 1);
});

it('finds a pull request repository by alias and refuses an inactive one', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => false]);

    [$inactiveError, $inactive] = prTool(RequestReview::class, ['repo' => 'acme/widgets', 'pr' => 42], $this->ana);
    $repository->update(['is_active' => true]);
    [$activeError] = prTool(RequestReview::class, ['repo' => 'acme/widgets', 'pr' => 42], $this->ana);

    expect($inactiveError)->toBeTrue()->and($inactive)->toContain('Yak does not know acme/widgets')->and($activeError)->toBeFalse();
    Queue::assertPushed(RerunPullRequestReviewJob::class, 1);
});

it('refuses a pr number that is not a positive whole number', function (mixed $number) {
    Repository::factory()->create(['slug' => 'acme/widgets']);

    [$isError, $text] = prTool(RequestReview::class, ['repo' => 'acme/widgets', 'pr' => $number], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toBe('pr must be a whole number of 1 or more.');
    Queue::assertNothingPushed();
})->with([0, -3, 4.5, 'abc', '4.5']);

it('refuses cross-thread walkthrough and refresh from a thread with public repository limits', function (string $tool) {
    Thread::query()->whereKey($this->caller->id)->update(['has_public_repo_limits' => true]);
    $this->target->forceFill(['sandbox_state' => 'running'])->save();

    [$isError, $text] = prTool($tool, ['thread' => $this->target->public_id], $this->ana, $this->caller->refresh());

    expect($isError)->toBeTrue()->and($text)->toBe('This thread may not ask for work in another thread.');
    Queue::assertNothingPushed();
})->with([RequestWalkthrough::class, RequestRefresh::class]);

it('skips a queued refresh when the sandbox stopped before the job ran', function () {
    $this->target->forceFill(['sandbox_state' => 'running'])->save();
    prTool(RequestRefresh::class, ['thread' => $this->target->public_id], $this->ana);
    $this->target->forceFill(['sandbox_state' => 'stopped'])->save();
    $run = ActionRun::query()->where('kind', RefreshThreadSandboxJob::KIND)->firstOrFail();

    (new RefreshThreadSandboxJob($run->id, $this->target->id))->handle();

    expect($run->refresh()->status)->toBe('done')->and($run->result['sentence'])->toStartWith('Skipped');
});

it('queues one wake job when a preview is asked twice', function () {
    $this->target->forceFill(['sandbox_state' => 'stopped'])->save();
    prTool(RequestPreview::class, ['thread' => $this->target->public_id], $this->ana);
    prTool(RequestPreview::class, ['thread' => $this->target->public_id], $this->ana);

    Queue::assertPushed(WakeThreadPreviewJob::class, 1);
});

it('brings up the preview of the calling thread when no thread is named', function () {
    $this->caller->forceFill(['sandbox_state' => 'stopped'])->save();

    [$isError] = prTool(RequestPreview::class, [], $this->ana, $this->caller);

    expect($isError)->toBeFalse();
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job): bool => $job->threadId === $this->caller->id);
});

it('still refuses a preview with no thread named outside a thread', function () {
    [$isError, $text] = prTool(RequestPreview::class, [], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toContain('works from inside a Yak thread');
    Queue::assertNothingPushed();
});

it('records the preview request only for the call that starts the wake', function () {
    $this->target->forceFill(['sandbox_state' => 'stopped'])->save();
    $count = fn (): int => ThreadEvent::query()->where('thread_id', $this->target->id)->where('type', 'action')->count();

    prTool(RequestPreview::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    expect($count())->toBe(1);

    prTool(RequestPreview::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    expect($count())->toBe(1);
});

it('queues one job when a CI fix is asked twice', function () {
    ThreadRepository::factory()->for($this->target)->changes()->withPullRequest(188)->create(['repo' => 'acme/web', 'ci_status' => 'failing']);

    prTool(FixCi::class, ['thread' => $this->target->public_id], $this->ana);
    prTool(FixCi::class, ['thread' => $this->target->public_id], $this->ana);

    Queue::assertPushed(RetryRepositoryCiJob::class, 1);
});

it('refuses a review request that names neither or both forms, or an unknown repository', function () {
    [$neither, $neitherText] = prTool(RequestReview::class, [], $this->ana);
    [$both, $bothText] = prTool(RequestReview::class, ['thread' => $this->target->public_id, 'repo' => 'acme/widgets', 'pr' => 42], $this->ana);
    [$unknown, $unknownText] = prTool(RequestReview::class, ['repo' => 'acme/nothing', 'pr' => 42], $this->ana);

    expect($neither)->toBeTrue()->and($neitherText)->toContain('either a thread, or a repo and a pr number')
        ->and($both)->toBeTrue()->and($bothText)->toBe($neitherText)
        ->and($unknown)->toBeTrue()->and($unknownText)->toContain('Yak does not know acme/nothing');
    Queue::assertNothingPushed();
});

it('starts the walkthrough turn of another thread through the message sender, and keeps the refusal while a turn runs', function () {
    $sender = $this->mock(ThreadMessageSender::class);
    $sender->shouldReceive('send')->once()->withArgs(fn (Thread $thread, User $user, $input) => $thread->is($this->target) && $user->is($this->ana) && $input->intent === 'record_walkthrough')->andReturn(new ThreadMessageResult('sent', null, null));

    [$isError, $text] = prTool(RequestWalkthrough::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($isError)->toBeFalse()->and($text)->toStartWith('Started.')->and(lastActionKind($this->target))->toBe('walkthrough.requested');

    $busy = $this->mock(ThreadMessageSender::class);
    $busy->shouldReceive('send')->andThrow(ThreadActionRefused::because(ThreadActionRefused::TURN_RUNNING, 'Yak is already working on this thread.'));

    [$busyError, $busyText] = prTool(RequestWalkthrough::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($busyError)->toBeTrue()->and($busyText)->toBe('Yak is already working on this thread.');
});

it('keeps the walkthrough request of the calling thread as it was', function () {
    [$isError, $text] = prTool(RequestWalkthrough::class, ['thread' => $this->caller->public_id], $this->ana, $this->caller);

    expect($isError)->toBeFalse()->and($text)->toContain('Noted.')->and($this->caller->refresh()->walkthrough_requested_at)->not->toBeNull();
});

it('queues a refresh of another thread once, only while its sandbox runs and no turn is active', function () {
    [$stoppedError, $stopped] = prTool(RequestRefresh::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    $this->target->forceFill(['sandbox_state' => 'running'])->save();

    [$isError, $text] = prTool(RequestRefresh::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    [, $second] = prTool(RequestRefresh::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($stoppedError)->toBeTrue()->and($stopped)->toContain('no running sandbox')
        ->and($isError)->toBeFalse()->and($text)->toStartWith('Queued.')
        ->and($second)->toBe('A refresh of that sandbox is already queued.')
        ->and(lastActionKind($this->target))->toBe('refresh.requested');
    Queue::assertPushed(RefreshThreadSandboxJob::class, 1);
});

it('refuses a refresh while a turn runs in the other thread', function () {
    [$running] = runningTurnFor();
    $running->forceFill(['sandbox_state' => 'running'])->save();

    [$isError, $text] = prTool(RequestRefresh::class, ['thread' => $running->public_id], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toContain('A turn is running');
    Queue::assertNothingPushed();
});

it('queues the CI fix of the one changes repository, and names the choices when there are several', function () {
    $web = ThreadRepository::factory()->for($this->target)->changes()->withPullRequest(188)->create(['repo' => 'acme/web', 'ci_status' => 'failing', 'ci_checks' => [['name' => 'tests', 'state' => 'failing', 'excerpt' => 'boom']]]);

    [$isError, $text] = prTool(FixCi::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($isError)->toBeFalse()->and($text)->toBe('Queued. Yak starts a turn that fixes the CI of acme/web.')->and(lastActionKind($this->target))->toBe('ci.fix_requested');
    Queue::assertPushed(RetryRepositoryCiJob::class, fn ($job) => $job->threadRepositoryId === $web->id && str_contains((string) $job->output, 'boom'));

    ThreadRepository::factory()->for($this->target)->changes()->withPullRequest(412)->create(['repo' => 'acme/api', 'ci_status' => 'failing']);

    [$manyError, $many] = prTool(FixCi::class, ['thread' => $this->target->public_id], $this->ana);
    [$oneError] = prTool(FixCi::class, ['thread' => $this->target->public_id, 'repo' => 'acme/api'], $this->ana);

    expect($manyError)->toBeTrue()->and($many)->toContain('Pass repo with one of: ')->and($oneError)->toBeFalse();
});

it('refuses a CI fix when CI is not failing', function () {
    ThreadRepository::factory()->for($this->target)->changes()->withPullRequest(188)->create(['repo' => 'acme/web', 'ci_status' => 'passing']);

    [$isError, $text] = prTool(FixCi::class, ['thread' => $this->target->public_id], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toBe('CI is not failing on this pull request.');
    Queue::assertNothingPushed();
});

it('restores the preview of a thread whose sandbox is gone, in the background', function () {
    $this->target->forceFill(['sandbox_state' => 'destroyed'])->save();

    [$isError, $text] = prTool(RequestPreview::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($isError)->toBeFalse()->and($text)->toContain('restoring it in the background')->and(lastActionKind($this->target))->toBe('preview.requested');
    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});

it('wakes a stopped sandbox in the background and answers that it is waking', function () {
    $this->target->forceFill(['sandbox_state' => 'stopped'])->save();

    [$isError, $text] = prTool(RequestPreview::class, ['thread' => $this->target->public_id], $this->ana);

    expect($isError)->toBeFalse()->and($text)->toContain('waking the sandbox');
    Queue::assertPushed(WakeThreadPreviewJob::class);
});

it('does not start a second walkthrough while the first turn is waiting for a slot', function () {
    fakeTurnCollaborators(slotFree: false)['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$idle] = threadWithTask();
    app(ThreadParticipants::class)->record($idle, User::factory()->create());

    [$firstError] = prTool(RequestWalkthrough::class, ['thread' => $idle->public_id], $this->ana, $this->caller);
    [$secondError, $second] = prTool(RequestWalkthrough::class, ['thread' => $idle->public_id], $this->ana, $this->caller);

    expect($firstError)->toBeFalse()->and($secondError)->toBeTrue()->and($second)->toBe('Yak is already working on this thread.')
        ->and(ThreadTurnMessage::query()->where('intent', 'record_walkthrough')->count())->toBe(1);
});

it('returns the dev server output only to a caller that may read the thread', function () {
    $private = Thread::factory()->private($this->ana)->create(['sandbox_state' => 'stopped']);
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::failing('SECRET_TOKEN=abc in the log'));

    [, $fromThread] = prTool(RequestPreview::class, ['thread' => $private->public_id], $this->ana, $this->caller);
    [, $fromDevice] = prTool(RequestPreview::class, ['thread' => $private->public_id], $this->ana, null, ToolSource::Device);

    expect($fromThread)->toBe('The dev server did not start.')->and($fromDevice)->toContain('SECRET_TOKEN=abc');
});

it('records a repeated refresh and a repeated review request once', function () {
    $this->target->forceFill(['sandbox_state' => 'running'])->save();
    $count = fn (): int => ThreadEvent::query()->where('thread_id', $this->target->id)->where('type', 'action')->count();

    prTool(RequestRefresh::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    prTool(RequestRefresh::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    expect($count())->toBe(1);
});
