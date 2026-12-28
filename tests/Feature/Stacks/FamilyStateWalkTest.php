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

/** A sub-thread with its own pull request and a first turn that runs. */
function walkingChild(Thread $parent, User $asker, string $name): Thread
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
function endWalkingTurn(Thread $child, TurnState $state, string $summary = ''): void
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
function openWalkingPullRequest(Thread $child, int $number): ThreadRepository
{
    $row = $child->repositories()->sole();
    $task = $child->tasks()->first();
    app(ThreadPullRequestSync::class)->recordOpened($row, $number, "https://github.com/{$child->repo}/pull/{$number}", (string) $child->title);
    app(ThreadPullRequestSync::class)->recordPrimaryCiStatus($task, 'passing');
    $task->update(['status' => TaskStatus::Success, 'completed_at' => now()]);

    return $row->refresh();
}

/**
 * The state of the sub-thread in every place that shows one, each read the way its page reads it.
 *
 * @return array<string, string|null>
 */
function statesOfChild(Thread $parent, Thread $child, User $viewer): array
{
    $tabs = test()->actingAs($viewer)->getJson(route('threads.stack.show', $child))->assertOk()->json('boardStates');

    return [
        'board and Work list' => collect(ThreadBoardData::for($parent->fresh(), $viewer)['rows'])->firstWhere('threadId', $child->public_id)['state'],
        'sidebar' => collect(ThreadList::rowFor($viewer, $parent->fresh())['children'])->firstWhere('id', $child->public_id)['state'],
        'tabs' => $tabs[$child->public_id]['state'],
    ];
}

/** Every place says `$state` with the words `$text`, and the page of the sub-thread itself agrees: its status line, and its stop card with the Retry button. */
function expectEverywhere(Thread $parent, Thread $child, User $viewer, string $state, string $text, string $ownStatus, bool $hasStopCard = false): void
{
    expect(statesOfChild($parent, $child, $viewer))->toBe(['board and Work list' => $state, 'sidebar' => $state, 'tabs' => $state]);

    $row = collect(ThreadBoardData::for($parent->fresh(), $viewer)['rows'])->firstWhere('threadId', $child->public_id);
    $listed = collect(ThreadList::rowFor($viewer, $parent->fresh())['children'])->firstWhere('id', $child->public_id);

    expect($row['stateText'])->toBe($text)
        ->and($listed['stateText'])->toBe($text)
        ->and($listed['needsYouReason'] !== null && $listed['needsYouReason'] !== 'blocked')->toBe($state === 'needs_you')
        ->and(ThreadRequestStatus::for($child->fresh())['key'])->toBe($ownStatus)
        ->and(ThreadRequestStatus::hasFailed($child->fresh()))->toBe($text === 'Failed')
        ->and(ThreadCardsData::for($child->fresh(), $viewer)['card'] === 'stopped')->toBe($hasStopCard);
}

it('a family says the same in every place after each step', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull();
    $fakes['sandbox']->shouldReceive('destroy');
    app()->bind(ThreadShell::class, fn () => new FakeSandboxManager);
    config(['yak.threads.find_open_questions' => true, 'yak.threads.failure_retries' => 0]);
    Ai::fakeAgent(OpenQuestionsAgent::class, [['questions' => [['text' => 'Show the form on every plan?', 'options' => ['Yes', 'No']]]], ['questions' => []], ['questions' => []]]);

    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->create()->id, 'created_by_user_id' => $jane->id, 'owner_user_id' => $jane->id]);
    YakTask::factory()->create(['thread_id' => $parent->id, 'started_by_user_id' => $jane->id]);
    ThreadPlan::factory()->create(['thread_id' => $parent->id, 'started_at' => now(), 'checklist' => [['text' => 'Look at the form', 'target' => 'files', 'repo' => null, 'doneAt' => null, 'doneByUserId' => null]]]);
    [$website, $docs] = [walkingChild($parent, $jane, 'website'), walkingChild($parent, $jane, 'docs')];
    $counts = fn (): array => array_intersect_key(ThreadBoardData::for($parent->fresh(), $jane), ['readyCount' => 0, 'totalCount' => 0]);
    $mainKey = fn (): string => ThreadShowChanged::key($parent->id);
    $lastKey = $mainKey();
    // An open main page reads everything again when its key changes.
    $expectNewKey = function () use (&$lastKey, $mainKey): void {
        expect($mainKey())->not->toBe($lastKey);
        $lastKey = $mainKey();
    };

    // Working.
    expectEverywhere($parent, $website, $jane, 'working', 'Working', 'working');

    // The turn ends with a question to the person who asked for the work.
    endWalkingTurn($website, TurnState::Completed, 'The form is there. Show it on every plan?');
    expectEverywhere($parent, $website, $priya, 'waiting', 'Asks Jane', 'working');
    $websiteRow = openWalkingPullRequest($website, 77);
    $expectNewKey();
    expect(ThreadOpenQuestionsData::for($parent->fresh(), $jane))->toHaveCount(1);
    expectEverywhere($parent, $website, $jane, 'needs_you', 'Asks you', 'done');
    expectEverywhere($parent, $website, $priya, 'waiting', 'Asks Jane', 'done');
    expect($counts())->toBe(['readyCount' => 0, 'totalCount' => 2])
        ->and(ThreadList::rowFor($jane, $parent->fresh())['needsYouLabel'])->toBe('Website asks you')
        ->and(ThreadList::rowFor($priya, $parent->fresh())['needsYouLabel'])->toBeNull();

    // Somebody else answers on the main page: the old result says nothing about the turn that now runs.
    $entry = $website->fresh()->open_questions[0];
    $this->actingAs($priya)->postJson(route('threads.open-questions.answer', $website), ['answers' => ['Yes'], 'id' => $entry['id']])->assertOk();
    $expectNewKey();
    expect($website->fresh()->result_summary)->not->toBeNull()
        ->and(ThreadOpenQuestionsData::for($parent->fresh(), $jane))->toBe([]);
    expectEverywhere($parent, $website, $jane, 'working', 'Working', 'working');
    expectEverywhere($parent, $website, $priya, 'working', 'Working', 'working');

    // The turn fails, and a person starts it again. The other sub-thread fails in its first turn. Both pages have the stop card.
    endWalkingTurn($website, TurnState::Failed);
    $expectNewKey();
    expectEverywhere($parent, $website, $jane, 'failed', 'Failed', 'stopped', hasStopCard: true);
    expect(collect(ThreadList::rowFor($jane, $parent->fresh())['children'])->firstWhere('name', 'Website')['isFailed'])->toBeTrue();
    endWalkingTurn($docs, TurnState::Failed);
    $expectNewKey();
    expectEverywhere($parent, $docs, $jane, 'failed', 'Failed', 'stopped', hasStopCard: true);

    foreach ([$website, $docs] as $failed) {
        $this->travel(1)->minutes();
        $this->actingAs($jane)->post(route('threads.rerun', $failed))->assertSessionHasNoErrors();
        $expectNewKey();
        expectEverywhere($parent, $failed, $jane, 'working', 'Working', 'working');
    }

    expect(array_column(ThreadList::rowFor($jane, $parent->fresh())['children'], 'isFailed'))->toBe([false, false]);

    // The work is done.
    endWalkingTurn($website, TurnState::Completed, 'The form is on every plan.');
    $expectNewKey();
    expectEverywhere($parent, $website, $jane, 'ready', 'Ready to merge', 'done');
    expect($counts())->toBe(['readyCount' => 1, 'totalCount' => 2]);

    // Its checks go red.
    $sync = app(ThreadPullRequestSync::class);
    $sync->recordPrimaryCiStatus($website->tasks()->first(), 'failing');
    $expectNewKey();
    expectEverywhere($parent, $website, $jane, 'failed', 'Checks failed', 'done');
    expect($counts()['readyCount'])->toBe(0)
        ->and(PullRequestLinkData::forFamily($parent->fresh(), $jane)[0]['ciStatus'])->toBe('failing');

    // The other sub-thread is done, and its pull request waits for a co-owner.
    endWalkingTurn($docs, TurnState::Completed, 'The page is written.');
    expectEverywhere($parent, $docs, $jane, 'working', 'Opens the pull request', 'working');
    $held = $docs->tasks()->first();
    $held->update(['status' => TaskStatus::AwaitingCoOwner]);
    $request = CoOwnerRequest::factory()->create(['task_id' => $held->id, 'asked_user_ids' => [$priya->id]]);
    $expectNewKey();
    expectEverywhere($parent, $docs, $jane, 'waiting', 'Waits for a co-owner: Priya', 'waiting_for_co_owner');
    expectEverywhere($parent, $docs, $priya, 'needs_you', 'Decide as co-owner', 'waiting_for_co_owner');
    expect(ThreadList::rowFor($priya, $parent->fresh())['needsYouLabel'])->toBe('Docs: Decide as co-owner');
    expect($counts()['readyCount'])->toBe(0);

    // The co-owner says yes, and both pull requests are merged.
    $request->update(['status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $priya->id, 'decided_at' => now()]);
    $docsRow = openWalkingPullRequest($docs, 19);
    $expectNewKey();
    expectEverywhere($parent, $docs, $jane, 'ready', 'Ready to merge', 'done');
    expect(ThreadChecklistData::for($parent->fresh(), $jane))->toHaveCount(1);

    $sync->recordOutcome($websiteRow->refresh(), merged: true);
    $expectNewKey();
    expectEverywhere($parent, $website, $jane, 'merged', 'Merged', 'done');
    expect(array_column(PullRequestLinkData::forFamily($parent->fresh(), $jane), 'state'))->toBe(['merged', 'open'])
        ->and($counts())->toBe(['readyCount' => 2, 'totalCount' => 2]);

    $sync->recordOutcome($docsRow, merged: true);
    $expectNewKey();
    expectEverywhere($parent, $docs, $jane, 'merged', 'Merged', 'done');
    expect(ThreadChecklistData::for($parent->fresh(), $jane))->toBe([]);
});

it('checks that pass after the failure of a sub-thread answer it in every place', function () {
    Queue::fake();
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->create()->id, 'created_by_user_id' => $jane->id, 'owner_user_id' => $jane->id]);
    $website = walkingChild($parent, $jane, 'website');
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
    expectEverywhere($parent, $website, $jane, 'failed', 'Failed', 'stopped');

    // A person pushed the fix.
    $this->travel(1)->minutes();
    $row->recordPush($website, 'def');
    $this->travel(1)->minutes();
    $row->recordChecks('passing');
    app(ThreadPullRequestSync::class)->recordOpened($row, 77, 'https://github.com/acme/website/pull/77', 'Build the website part');

    expectEverywhere($parent, $website, $jane, 'ready', 'Ready to merge', 'done');
    expect(collect(ThreadList::rowFor($jane, $parent->fresh())['children'])->sole())->toMatchArray(['isFailed' => false, 'needsYouReason' => null]);
});
