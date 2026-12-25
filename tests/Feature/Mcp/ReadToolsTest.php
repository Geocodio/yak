<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\AnswerQuestion;
use App\Mcp\Tools\ThreadStatus;
use App\Models\Device;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadParticipant;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

function readTool(Thread $from, string $tool, string $target): string
{
    return app(YakToolRouter::class)->handle($from, new YakToolCall('c', $tool, ['thread' => $target]))->content;
}

beforeEach(function () {
    Http::preventStrayRequests();
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->current = Thread::factory()->create();
    $this->target = Thread::factory()->create(['title' => 'Fix login bug', 'current_step' => 'Writing the test', 'steps' => [['title' => 'Write the test', 'state' => 'active']], 'repo' => 'acme/widgets', 'branch' => 'fix-login-bug']);
    actAs($this->priya);
});

it('reports the status of a thread', function () {
    ThreadParticipant::factory()->create(['thread_id' => $this->target->id, 'user_id' => $this->priya->id]);
    $plan = ThreadPlan::factory()->create(['thread_id' => $this->target->id]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'name' => 'api', 'repo' => 'acme/widgets']);
    $this->target->forceFill(['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which database?', 'options' => ['mysql', 'sqlite']]]]]])->save();

    $answer = readTool($this->current, 'thread_status', $this->target->public_id);

    expect($answer)->toContain('Title: Fix login bug')->toContain('Now: Writing the test')->toContain('Step (active): Write the test')
        ->toContain('Plan part api (acme/widgets): not started')->toContain('Which database?')->toContain('mysql | sqlite')
        ->toContain('Cost so far:')->toContain('People: Priya Shah')->not->toContain('—');
});

it('keeps the name of a computer out of the log of the calling thread', function () {
    $device = Device::factory()->forUser($this->priya)->create(['name' => 'priyas-secret-mac']);
    $this->target->forceFill(['created_by_user_id' => $this->priya->id, 'owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $device->id])->save();

    $answer = (string) app(ThreadStatus::class)->handle(new Request(['thread' => $this->target->public_id]), new ToolCaller($this->priya, $this->current, ToolSource::Thread))->content();

    expect($answer)->toContain('For you: Teleported')->not->toContain('priyas-secret-mac');
});

it('says what a waiting thread waits on from its head task', function () {
    $this->target->forceFill(['current_step' => null])->save();
    YakTask::factory()->create(['thread_id' => $this->target->id, 'status' => TaskStatus::AwaitingCi]);

    $answer = readTool($this->current, 'thread_status', $this->target->public_id);

    expect($answer)->toContain('Task: awaiting ci');
});

it('counts run cost from both cost columns', function () {
    TaskRun::factory()->create(['thread_id' => $this->target->id, 'cost_usd' => 1.25, 'recorded_cost_usd' => 0]);
    TaskRun::factory()->create(['thread_id' => $this->target->id, 'cost_usd' => 0, 'recorded_cost_usd' => 0.5]);

    $answer = readTool($this->current, 'thread_status', $this->target->public_id);

    expect($answer)->toContain('Cost so far: $1.75 in runs');
});

it('reports the pull request from stored data without calling GitHub', function () {
    ThreadRepository::factory()->create(['thread_id' => $this->target->id, 'repo' => 'acme/widgets', 'pull_request_url' => 'https://github.com/acme/widgets/pull/7', 'pull_request_state' => 'open', 'ci_status' => 'failing', 'ci_checks' => [['name' => 'unit-tests', 'state' => 'failing'], ['name' => 'lint', 'state' => 'passing']]]);
    $review = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/widgets/pull/7', 'verdict' => 'Needs changes']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'body' => 'Check the null case.', 'file_path' => 'src/login.php', 'line_number' => 12, 'resolution_status' => 'still_outstanding']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'body' => 'Rename this.', 'resolution_status' => 'fixed']);

    $answer = readTool($this->current, 'thread_pull_request', $this->target->public_id);

    expect($answer)->toContain('https://github.com/acme/widgets/pull/7 (open)')->toContain('CI: failing')->toContain('Failing checks: unit-tests')
        ->toContain('Review: Needs changes')->toContain('src/login.php:12 Check the null case.')->not->toContain('Rename this.')
        ->toContain('Preview:')->toContain('Walkthrough: none');
});

it('lists open decisions only', function () {
    ThreadDecision::factory()->create(['thread_id' => $this->target->id, 'reason' => 'Both change the board grouping.']);
    ThreadDecision::factory()->settled()->create(['thread_id' => $this->target->id, 'reason' => 'Already settled.']);

    $answer = readTool($this->current, 'list_decisions', $this->target->public_id);

    expect($answer)->toContain('Both change the board grouping.')->toContain('Group the board by stage.')->not->toContain('Already settled.');
    $this->target->decisions()->delete();
    expect(readTool($this->current, 'list_decisions', $this->target->public_id))->toBe('No open decisions.');
});

it('refuses an unknown thread and a private one the caller may not read', function (string $tool) {
    $secret = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);

    expect(readTool($this->current, $tool, 'nope'))->toBe('There is no thread with that id that you may read.')
        ->and(readTool($this->current, $tool, $secret->public_id))->toBe('There is no thread with that id that you may read.');
})->with(['thread_status', 'thread_pull_request', 'list_decisions']);

it('refuses the tools from a public repository thread', function (string $tool) {
    Thread::query()->whereKey($this->current->id)->update(['has_public_repo_limits' => true]);

    $result = app(YakToolRouter::class)->handle($this->current->refresh(), new YakToolCall('c', $tool, ['thread' => $this->target->public_id]));

    expect($result->content)->toContain('public repo')->not->toContain('Fix login bug');
})->with(['thread_status', 'thread_pull_request', 'list_decisions']);

it('lists open findings with a null status and none from a dismissed review', function () {
    ThreadRepository::factory()->create(['thread_id' => $this->target->id, 'repo' => 'acme/widgets', 'pull_request_url' => 'https://github.com/acme/widgets/pull/7', 'pull_request_state' => 'open']);
    $live = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/widgets/pull/7']);
    $dismissed = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/widgets/pull/7', 'dismissed_at' => now()]);
    PrReviewComment::factory()->create(['pr_review_id' => $live->id, 'body' => 'Never re-checked.', 'resolution_status' => null]);
    PrReviewComment::factory()->create(['pr_review_id' => $dismissed->id, 'body' => 'From a dismissed review.', 'resolution_status' => null]);
    PrReviewComment::factory()->create(['pr_review_id' => $live->id, 'body' => 'Declined in the thread.', 'resolution_status' => 'wont_fix']);

    $answer = readTool($this->current, 'thread_pull_request', $this->target->public_id);

    expect($answer)->toContain('Never re-checked.')->not->toContain('From a dismissed review.')->not->toContain('Declined in the thread.');
});

it('shows a plan part without its state when the caller may not read the child thread', function () {
    $secret = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);
    $plan = ThreadPlan::factory()->create(['thread_id' => $this->target->id]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'name' => 'api', 'repo' => 'acme/widgets', 'child_thread_id' => $secret->id]);

    $answer = readTool($this->current, 'thread_status', $this->target->public_id);

    expect($answer)->toContain('Plan part api (acme/widgets)')->not->toContain('Plan part api (acme/widgets):');
});

it('shows the question ids that answer_question accepts', function () {
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    $answer = readTool($this->current, 'thread_status', $this->target->public_id);

    expect($answer)->toContain('id scope', 'Which scope?', 'Small | Large');

    $response = app(AnswerQuestion::class)->handle(new Request(['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]]), new ToolCaller($this->priya, null, ToolSource::Device));
    expect($response->isError())->toBeFalse()->and($task->refresh()->clarification_rounds[0]['answers'])->toHaveKey('scope');
});
