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
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->current = Thread::factory()->create();
    $this->target = Thread::factory()->create(['title' => 'Fix login bug', 'current_step' => 'Writing the test', 'steps' => [['title' => 'Write the test', 'state' => 'active']], 'repo' => 'acme/widgets', 'branch' => 'fix-login-bug']);
    actAs($this->priya);
});

it('reports the status of a thread', function () {
    ThreadParticipant::factory()->create(['thread_id' => $this->target->id, 'user_id' => $this->priya->id]);
    $secret = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);
    $plan = ThreadPlan::factory()->create(['thread_id' => $this->target->id]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'name' => 'api', 'repo' => 'acme/widgets']);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'name' => 'web', 'repo' => 'acme/web', 'child_thread_id' => $secret->id]);
    TaskRun::factory()->create(['thread_id' => $this->target->id, 'cost_usd' => 1.25, 'recorded_cost_usd' => 0]);
    TaskRun::factory()->create(['thread_id' => $this->target->id, 'cost_usd' => 0, 'recorded_cost_usd' => 0.5]);
    $this->target->forceFill(['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which database?', 'options' => ['mysql', 'sqlite']]]]]])->save();

    $answer = readTool($this->current, 'thread_status', $this->target->public_id);

    expect($answer)->toContain('Title: Fix login bug')->toContain('Now: Writing the test')->toContain('Step (active): Write the test')
        ->toContain('Plan part api (acme/widgets): not started')->toContain('Which database?')->toContain('mysql | sqlite')
        ->toContain('Plan part web (acme/web)')->not->toContain('Plan part web (acme/web):')
        ->toContain('Cost so far: $1.75 in runs')->toContain('People: Priya Shah')->not->toContain('—');
});

it('says what a waiting thread waits on from its head task', function () {
    $this->target->forceFill(['current_step' => null])->save();
    YakTask::factory()->create(['thread_id' => $this->target->id, 'status' => TaskStatus::AwaitingCi]);

    expect(readTool($this->current, 'thread_status', $this->target->public_id))->toContain('Task: awaiting ci');
});

it('keeps the name of a computer out of the log of the calling thread', function () {
    $device = Device::factory()->forUser($this->priya)->create(['name' => 'priyas-secret-mac']);
    $this->target->forceFill(['created_by_user_id' => $this->priya->id, 'owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $device->id])->save();

    $answer = (string) app(ThreadStatus::class)->handle(new Request(['thread' => $this->target->public_id]), new ToolCaller($this->priya, $this->current, ToolSource::Thread))->content();

    expect($answer)->toContain('For you: Teleported')->not->toContain('priyas-secret-mac');
});

it('shows the question ids that answer_question accepts', function () {
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    expect(readTool($this->current, 'thread_status', $this->target->public_id))->toContain('id scope', 'Which scope?', 'Small | Large');

    $response = app(AnswerQuestion::class)->handle(new Request(['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]]), new ToolCaller($this->priya, null, ToolSource::Device));

    expect($response->isError())->toBeFalse()->and($task->refresh()->clarification_rounds[0]['answers'])->toHaveKey('scope');
});

it('reports the pull request from stored data without calling GitHub, and the open decisions', function () {
    $url = 'https://github.com/acme/widgets/pull/7';
    ThreadRepository::factory()->create(['thread_id' => $this->target->id, 'repo' => 'acme/widgets', 'pull_request_url' => $url, 'pull_request_state' => 'open', 'ci_status' => 'failing', 'ci_checks' => [['name' => 'unit-tests', 'state' => 'failing'], ['name' => 'lint', 'state' => 'passing']]]);
    $review = PrReview::factory()->create(['pr_url' => $url, 'verdict' => 'Needs changes']);
    $dismissed = PrReview::factory()->create(['pr_url' => $url, 'verdict' => 'Dismissed verdict', 'dismissed_at' => now()]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'body' => 'Check the null case.', 'file_path' => 'src/login.php', 'line_number' => 12, 'resolution_status' => 'still_outstanding']);

    foreach (['Never re-checked.' => [$review, null], 'Rename this.' => [$review, 'fixed'], 'Declined in the thread.' => [$review, 'wont_fix'], 'From a dismissed review.' => [$dismissed, null]] as $body => [$of, $status]) {
        PrReviewComment::factory()->create(['pr_review_id' => $of->id, 'body' => $body, 'resolution_status' => $status]);
    }

    $answer = readTool($this->current, 'thread_pull_request', $this->target->public_id);

    expect($answer)->toContain("{$url} (open)")->toContain('CI: failing')->toContain('Failing checks: unit-tests')->not->toContain('lint')
        ->toContain('Yak check: Needs changes')->toContain('src/login.php:12 Check the null case.')->toContain('Never re-checked.')
        ->not->toContain('Rename this.')->not->toContain('Declined in the thread.')->not->toContain('From a dismissed review.')
        ->toContain('Preview:')->toContain('Walkthrough: none');
    Http::assertNothingSent();

    ThreadDecision::factory()->create(['thread_id' => $this->target->id, 'reason' => 'Both change the board grouping.']);
    ThreadDecision::factory()->settled()->create(['thread_id' => $this->target->id, 'reason' => 'Already settled.']);

    expect(readTool($this->current, 'list_decisions', $this->target->public_id))->toContain('Both change the board grouping.', 'Group the board by stage.')->not->toContain('Already settled.');

    $this->target->decisions()->delete();

    expect(readTool($this->current, 'list_decisions', $this->target->public_id))->toBe('No open decisions.');
});

it('refuses the read tools for a thread the caller may not read and from a public repository thread', function () {
    $secret = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);
    $limited = Thread::factory()->create();
    Thread::query()->whereKey($limited->id)->update(['has_public_repo_limits' => true]);
    $limited->refresh();

    foreach (['thread_status', 'thread_pull_request', 'list_decisions'] as $tool) {
        expect(readTool($this->current, $tool, 'nope'))->toBe('There is no thread with that id that you may read.', $tool)
            ->and(readTool($this->current, $tool, $secret->public_id))->toBe('There is no thread with that id that you may read.', $tool)
            ->and(readTool($limited, $tool, $this->target->public_id))->toContain('public repo')->not->toContain('Fix login bug');
    }
});
