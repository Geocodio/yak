<?php

use App\Ai\Agents\OpenQuestionsAgent;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\Redesign\ThreadChecklistData;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Http\Resources\ThreadCardsData;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Jobs\Threads\FindOpenQuestionsJob;
use App\Models\ClaudeAccount;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Ai;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** A sub-thread with its own pull request and a first turn that runs. */
function stackViewWalkingChild(Thread $parent, User $asker, string $name): Thread
{
    $slug = "acme/{$name}";
    Repository::factory()->create(['slug' => $slug, 'ci_system' => 'none']);
    $child = Thread::factory()->child($parent)->create(['repo' => $slug, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => "yak/{$name}", 'name' => $name, 'title' => "Build the {$name} part of the export", 'brief' => "Build the {$name}", 'claude_account_id' => $parent->claude_account_id, 'model' => 'sonnet', 'sandbox_state' => 'running', 'sandbox_container' => "yak-thread-{$name}"]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $slug, 'role' => 'primary', 'branch' => "yak/{$name}", 'last_pushed_sha' => 'abc']);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $slug, 'source' => 'stack', 'status' => TaskStatus::Running, 'branch_name' => "yak/{$name}", 'started_by_user_id' => $asker->id]);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'kind' => TaskRunKind::Initial, 'turn_state' => TurnState::Running, 'started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $asker->id]);

    return $child->refresh();
}

/** Ends the turn that runs the way the runner does, then does the work its end queued. */
function stackViewEndTurn(Thread $child, TurnState $state, string $summary = ''): void
{
    test()->travel(1)->minutes();
    $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->firstOrFail();
    Thread::query()->whereKey($child->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null, 'current_step' => 'Running the tests']);
    $run->forceFill(['turn_state' => $state, 'last_result_event' => $state === TurnState::Completed ? resultEvent($summary) : null])->save();
    event($state === TurnState::Completed ? new TurnCompleted($run) : new TurnFailed($run));
    Queue::pushed(FindOpenQuestionsJob::class, fn (FindOpenQuestionsJob $job): bool => $job->runId === $run->id)->each(fn (FindOpenQuestionsJob $job) => $job->handle(app(ThreadOpenQuestions::class)));
    collect(Queue::pushedJobs())->flatten(1)->pluck('job')->filter(fn (object $job): bool => $job instanceof FinishThreadTurnJob && $job->taskRunId === $run->id)->each(fn (FinishThreadTurnJob $job) => runFinisher($run, $job::class));
}

/** What the jobs after the first turn do: the pull request opens, its checks pass and the task ends. */
function stackViewOpenPullRequest(Thread $child, int $number): ThreadRepository
{
    $row = $child->repositories()->sole();
    $task = $child->tasks()->first();
    app(ThreadPullRequestSync::class)->recordOpened($row, $number, "https://github.com/{$child->repo}/pull/{$number}", (string) $child->title);
    app(ThreadPullRequestSync::class)->recordPrimaryCiStatus($task, 'passing');
    $task->update(['status' => TaskStatus::Success, 'completed_at' => now()]);

    return $row->refresh();
}

/** The board of the main thread and its row in the sidebar say `$state` with the words `$text`, and the page of the sub-thread agrees: its status line, and its stop card with the Retry button. */
function stackViewExpectEverywhere(Thread $parent, Thread $child, User $viewer, string $state, string $text, string $ownStatus, bool $hasStopCard = false): void
{
    $row = collect(ThreadBoardData::for($parent->fresh(), $viewer)['rows'])->firstWhere('threadId', $child->public_id);
    $listed = collect(ThreadList::rowFor($viewer, $parent->fresh())['children'])->firstWhere('id', $child->public_id);
    $child = $child->fresh();

    expect([$row['state'], $row['stateText'], $listed['state'], $listed['stateText']])->toBe([$state, $text, $state, $text])
        ->and($listed['needsYouReason'] !== null && $listed['needsYouReason'] !== 'blocked')->toBe($state === 'needs_you')
        ->and(ThreadRequestStatus::for($child)['key'])->toBe($ownStatus)
        ->and(ThreadRequestStatus::hasFailed($child))->toBe($text === 'Failed')
        ->and(ThreadCardsData::for($child, $viewer)['card'] === 'stopped')->toBe($hasStopCard);
}

/**
 * A main thread of Jane with the sub-threads website and docs, both in their first turn.
 *
 * @return array{User, User, Thread, Thread, Thread}
 */
function stackViewFamily(): array
{
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull();
    $fakes['sandbox']->shouldReceive('destroy');
    app()->bind(ThreadShell::class, fn () => new FakeSandboxManager);
    config(['yak.threads.find_open_questions' => true, 'yak.threads.failure_retries' => 0]);

    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->create()->id, 'created_by_user_id' => $jane->id, 'owner_user_id' => $jane->id]);
    YakTask::factory()->create(['thread_id' => $parent->id, 'started_by_user_id' => $jane->id]);
    ThreadPlan::factory()->create(['thread_id' => $parent->id, 'started_at' => now(), 'checklist' => [['text' => 'Look at the form', 'target' => 'files', 'repo' => null, 'doneAt' => null, 'doneByUserId' => null]]]);

    return [$jane, $priya, $parent, stackViewWalkingChild($parent, $jane, 'website'), stackViewWalkingChild($parent, $jane, 'docs')];
}

/**
 * @return array{readyCount: int, totalCount: int}
 */
function stackViewCounts(Thread $parent, User $viewer): array
{
    return array_intersect_key(ThreadBoardData::for($parent->fresh(), $viewer), ['readyCount' => 0, 'totalCount' => 0]);
}

/** A closure that fails unless an open main page would read everything again since the last call. */
function stackViewNewPageKey(Thread $parent): Closure
{
    $last = ThreadShowChanged::key($parent->id);

    return function () use ($parent, &$last): void {
        $key = ThreadShowChanged::key($parent->id);
        expect($key)->not->toBe($last);
        $last = $key;
    };
}

it('says the same in every place while a sub-thread asks a question and gets its answer', function () {
    [$jane, $priya, $parent, $website] = stackViewFamily();
    Ai::fakeAgent(OpenQuestionsAgent::class, [['questions' => [['text' => 'Show the form on every plan?', 'options' => ['Yes', 'No']]]]]);
    $expectNewKey = stackViewNewPageKey($parent);

    stackViewExpectEverywhere($parent, $website, $jane, 'working', 'Working', 'working');

    // The turn ends with a question to the person who asked for the work.
    stackViewEndTurn($website, TurnState::Completed, 'The form is there. Show it on every plan?');
    stackViewExpectEverywhere($parent, $website, $priya, 'waiting', 'Asks Jane', 'working');
    stackViewOpenPullRequest($website, 77);
    $expectNewKey();
    expect(ThreadOpenQuestionsData::for($parent->fresh(), $jane))->toHaveCount(1);
    stackViewExpectEverywhere($parent, $website, $jane, 'needs_you', 'Asks you', 'done');
    stackViewExpectEverywhere($parent, $website, $priya, 'waiting', 'Asks Jane', 'done');
    expect(stackViewCounts($parent, $jane))->toBe(['readyCount' => 0, 'totalCount' => 2])
        ->and(ThreadList::rowFor($jane, $parent->fresh())['needsYouLabel'])->toBe('Website asks you')
        ->and(ThreadList::rowFor($priya, $parent->fresh())['needsYouLabel'])->toBeNull();

    // Somebody else answers on the main page: the old result says nothing about the turn that now runs.
    $entry = $website->fresh()->open_questions[0];
    $this->actingAs($priya)->postJson(route('threads.open-questions.answer', $website), ['answers' => ['Yes'], 'id' => $entry['id']])->assertOk();
    $expectNewKey();
    expect($website->fresh()->result_summary)->not->toBeNull()
        ->and(ThreadOpenQuestionsData::for($parent->fresh(), $jane))->toBe([]);
    stackViewExpectEverywhere($parent, $website, $priya, 'working', 'Working', 'working');
    stackViewExpectEverywhere($parent, $website, $jane, 'working', 'Working', 'working');
});

it('says the same in every place when a sub-thread fails, is started again and finishes', function () {
    [$jane, , $parent, $website] = stackViewFamily();
    Ai::fakeAgent(OpenQuestionsAgent::class, [['questions' => []]]);
    $expectNewKey = stackViewNewPageKey($parent);

    stackViewEndTurn($website, TurnState::Failed);
    $expectNewKey();
    stackViewExpectEverywhere($parent, $website, $jane, 'failed', 'Failed', 'stopped', hasStopCard: true);
    expect(collect(ThreadList::rowFor($jane, $parent->fresh())['children'])->firstWhere('name', 'Website')['isFailed'])->toBeTrue();

    $this->travel(1)->minutes();
    $this->actingAs($jane)->post(route('threads.rerun', $website))->assertSessionHasNoErrors();
    $expectNewKey();
    stackViewExpectEverywhere($parent, $website, $jane, 'working', 'Working', 'working');
    expect(array_column(ThreadList::rowFor($jane, $parent->fresh())['children'], 'isFailed'))->toBe([false, false]);

    stackViewEndTurn($website, TurnState::Completed, 'The form is on every plan.');
    stackViewExpectEverywhere($parent, $website, $jane, 'working', 'Opens the pull request', 'working');
    stackViewOpenPullRequest($website, 77);
    $expectNewKey();
    stackViewExpectEverywhere($parent, $website, $jane, 'ready', 'Ready to merge', 'done');
    expect(stackViewCounts($parent, $jane))->toBe(['readyCount' => 1, 'totalCount' => 2]);

    // Its checks go red.
    app(ThreadPullRequestSync::class)->recordPrimaryCiStatus($website->tasks()->first(), 'failing');
    $expectNewKey();
    stackViewExpectEverywhere($parent, $website, $jane, 'failed', 'CI failed', 'done');
    expect(stackViewCounts($parent, $jane)['readyCount'])->toBe(0)
        ->and(PullRequestLinkData::forFamily($parent->fresh(), $jane)[0]['ciStatus'])->toBe('failing');
});

it('says the same in every place while a pull request waits for a co-owner and until both are merged', function () {
    [$jane, $priya, $parent, $website, $docs] = stackViewFamily();
    Ai::fakeAgent(OpenQuestionsAgent::class, [['questions' => []], ['questions' => []]]);
    stackViewEndTurn($website, TurnState::Completed, 'The form is on every plan.');
    $websiteRow = stackViewOpenPullRequest($website, 77);
    stackViewEndTurn($docs, TurnState::Completed, 'The page is written.');
    $expectNewKey = stackViewNewPageKey($parent);

    $held = $docs->tasks()->first();
    $held->update(['status' => TaskStatus::AwaitingCoOwner]);
    $request = CoOwnerRequest::factory()->create(['task_id' => $held->id, 'asked_user_ids' => [$priya->id]]);
    $expectNewKey();
    stackViewExpectEverywhere($parent, $docs, $jane, 'waiting', 'Waits for a co-owner: Priya', 'waiting_for_co_owner');
    stackViewExpectEverywhere($parent, $docs, $priya, 'needs_you', 'Decide as co-owner', 'waiting_for_co_owner');
    expect(ThreadList::rowFor($priya, $parent->fresh())['needsYouLabel'])->toBe('Docs: Decide as co-owner')
        ->and(stackViewCounts($parent, $jane)['readyCount'])->toBe(1);

    // The co-owner says yes, and both pull requests are merged.
    $request->update(['status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $priya->id, 'decided_at' => now()]);
    $docsRow = stackViewOpenPullRequest($docs, 19);
    $expectNewKey();
    stackViewExpectEverywhere($parent, $docs, $jane, 'ready', 'Ready to merge', 'done');
    expect(ThreadChecklistData::for($parent->fresh(), $jane))->toHaveCount(1);

    $sync = app(ThreadPullRequestSync::class);
    $sync->recordOutcome($websiteRow->refresh(), merged: true);
    $expectNewKey();
    stackViewExpectEverywhere($parent, $website, $jane, 'merged', 'Merged', 'done');
    expect(array_column(PullRequestLinkData::forFamily($parent->fresh(), $jane), 'state'))->toBe(['merged', 'open'])
        ->and(stackViewCounts($parent, $jane))->toBe(['readyCount' => 2, 'totalCount' => 2]);

    $sync->recordOutcome($docsRow, merged: true);
    $expectNewKey();
    stackViewExpectEverywhere($parent, $docs, $jane, 'merged', 'Merged', 'done');
    expect(ThreadChecklistData::for($parent->fresh(), $jane))->toBe([]);
});

it('checks that pass after the failure of a sub-thread answer it in every place', function () {
    Queue::fake();
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->create()->id, 'created_by_user_id' => $jane->id, 'owner_user_id' => $jane->id]);
    $website = stackViewWalkingChild($parent, $jane, 'website');
    Repository::query()->where('slug', 'acme/website')->firstOrFail()->update(['ci_system' => 'github_actions']);
    TaskRun::query()->where('thread_id', $website->id)->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    $row = $website->repositories()->sole();
    $task = $website->tasks()->sole();

    // The checks stayed red after every correction, so no pull request opened.
    $task->update(['status' => TaskStatus::AwaitingCi]);
    $row->recordChecks('running');
    $row->recordChecks('failing');
    $task->update(['status' => TaskStatus::Failed, 'completed_at' => now()]);
    $website->update(['failure_retries' => 2]);
    stackViewExpectEverywhere($parent, $website, $jane, 'failed', 'Failed', 'stopped');

    // A person pushed the fix.
    $this->travel(1)->minutes();
    $row->recordPush($website, 'def');
    $this->travel(1)->minutes();
    $row->recordChecks('passing');
    app(ThreadPullRequestSync::class)->recordOpened($row, 77, 'https://github.com/acme/website/pull/77', 'Build the website part');

    stackViewExpectEverywhere($parent, $website, $jane, 'ready', 'Ready to merge', 'done');
    expect(collect(ThreadList::rowFor($jane, $parent->fresh())['children'])->sole())->toMatchArray(['isFailed' => false, 'needsYouReason' => null]);
});
