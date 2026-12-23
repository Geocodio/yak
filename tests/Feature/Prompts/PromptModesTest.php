<?php

use App\Enums\AutomationRunReason;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadSandboxState;
use App\Jobs\StartChildThreadJob;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Prompt;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationRunner;
use App\Services\Plans\JointTest;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SessionFileSync;
use App\YakPromptBuilder;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

beforeEach(function () {
    fakeSettingsBaselineGitHub();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
});

/**
 * A main thread in acme/app, with its task, as a person starts it on the dashboard.
 *
 * @return array{0: Thread, 1: YakTask}
 */
function modeThread(): array
{
    $thread = planParent(['title' => 'Add the export', 'sandbox_container' => 'main', 'sandbox_state' => ThreadSandboxState::Running]);
    $task = YakTask::query()->where('thread_id', $thread->id)->sole();
    $task->update(['repo' => 'acme/app', 'source' => 'dashboard', 'description' => 'Add a CSV export.']);

    return [$thread, $task->fresh()];
}

/**
 * @return array{0: Thread, 1: YakTask}
 */
function modeWorkspaceThread(): array
{
    modeThread();
    $slug = Repository::workspace()->slug;
    $thread = Thread::factory()->create(['repo' => $slug]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $slug, 'role' => RepositoryRole::Primary]);

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $slug, 'source' => 'dashboard', 'description' => 'Fix the typo in acme/app.'])];
}

/** Everything the agent of a thread is told in its first turn: its standing instructions and the prompt of the turn. */
function modeFirstTurn(Thread $thread, YakTask $task): string
{
    return YakPromptBuilder::threadSystemPrompt($task, $thread) . "\n\n" . YakPromptBuilder::taskPrompt($task);
}

it('a run without a thread gets no rule about Yak tools, people, plans or pull requests', function (TaskMode $mode) {
    modeThread();
    $task = YakTask::factory()->create(['repo' => 'acme/app', 'mode' => $mode]);

    expect(YakPromptBuilder::systemPrompt($task))
        ->toContain('REPORT ONLY')
        ->not->toContain('update_steps')
        ->not->toContain('set_checklist')
        ->not->toContain('propose_plan')
        ->not->toContain('propose_automation')
        ->not->toContain('request_walkthrough')
        ->not->toContain('spawn_thread')
        ->not->toContain('raise_decision')
        ->not->toContain('question tool')
        ->not->toContain('git add')
        ->not->toContain('body of the pull request')
        ->not->toContain('SHARED FILES');
})->with([TaskMode::Review, TaskMode::Setup]);

it('a customised system prompt adds no rules about Yak tools to a run without a thread', function () {
    Prompt::updateOrCreate(['slug' => 'system'], ['content' => 'Custom rules for {{ $taskId }}', 'is_customized' => true]);

    expect(YakPromptBuilder::systemPrompt(YakTask::factory()->create()))->not->toContain('update_steps')->not->toContain('SEVERAL PEOPLE');
});

it('a thread without a repository is told to add one and never that it is in the wrong one', function () {
    expect(modeFirstTurn(...modeWorkspaceThread()))
        ->toContain('call `add_repository`')
        ->not->toContain('wrong_repository');
});

it('lists only the added repositories of a thread that started without one', function () {
    [$thread, $task] = modeWorkspaceThread();
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'sandbox_path' => '/home/yak/extras/app']);

    expect(modeFirstTurn($thread, $task))
        ->toContain('- `/home/yak/extras/app`: acme/app (changes)')
        ->not->toContain('The primary repository is at `/workspace`')
        ->not->toContain('(primary)');
});

it('a thread with one guessed repository may still say that it is the wrong one', function () {
    expect(modeFirstTurn(...modeThread()))->toContain('```wrong_repository')->toContain('- acme/website');
});

it('a thread with two repositories to change works on both itself', function () {
    [$thread, $task] = modeThread();
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/website', 'sandbox_path' => '/home/yak/extras/website']);

    expect(modeFirstTurn($thread, $task))
        ->toContain('work here on every repository that this thread has with the role changes')
        ->toContain('Call propose_plan only when the work is better done side by side')
        ->not->toContain('write no code in this thread')
        ->not->toContain('wrong_repository');
});

it('a coding turn may look at its change and records nothing', function () {
    expect(modeFirstTurn(...modeThread()))
        ->toContain('You may look at your own change with `yak-browser`')
        ->toContain('Do not record a walkthrough unless the request itself tells you to record one')
        ->not->toContain('do not take screenshots')
        ->not->toContain('PHASE B');
});

it('the recording turn checks and fixes before it films, keeps a steps list and ends on a failed line when it cannot pass', function () {
    expect(YakPromptBuilder::recordWalkthroughPrompt())
        ->toContain('This is the recording turn')
        ->toContain('never film a feature that is broken')
        ->toContain('KEEP A STEPS LIST')
        ->toContain('The last step is "Film the walkthrough".')
        ->toContain('gets " (fixed)" at the end of its title')
        ->toContain('At most 3 fix rounds in this turn.')
        ->toContain('`AskUserQuestion`')
        ->toContain('Stage only the files of the fix, by path.')
        ->toContain('never `git add -A`')
        ->toContain('replace any whole-suite run that TEST LOCALLY asks for')
        ->toContain('Film nothing until every check passes.')
        ->toContain('Visual capture: failed')
        ->toContain('Visual capture: skipped')
        ->not->toContain('Do not change code in this turn')
        ->not->toContain('same rules')
        ->not->toContain('write nothing')
        ->not->toContain('Implement and verify');
});

it('the joint test still changes no code and has no failed capture rounds', function () {
    expect(file_get_contents(resource_path('views/prompts/tasks/joint-test.blade.php')))
        ->toContain('Do not change code, commit or push in this turn');
});

it('a sub-thread of a plan hears where its work goes and nothing about plans', function () {
    [$thread] = modeThread();
    proposePlan($thread, [planPart('docs', ['repo' => 'acme/website'])]);
    $child = Thread::query()->where('parent_thread_id', $thread->id)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));
    $prompt = $child->fresh()->append_system_prompt . TaskRun::query()->where('thread_id', $child->id)->sole()->prompt;

    expect($prompt)
        ->toContain('Yak opens a pull request for your branch when you finish')
        ->toContain('request_walkthrough')
        ->toContain('update_steps')
        ->not->toContain('propose_plan')
        ->not->toContain('spawn_thread')
        ->not->toContain('set_checklist')
        ->not->toContain('wrong_repository');
});

it('a sub-thread starts with the rule about sensitive data that its main thread has', function () {
    [$thread] = modeThread();
    ThreadConnectionUse::query()->create(['root_thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true])->id]);
    proposePlan($thread, [planPart('docs', ['repo' => 'acme/website'])]);
    $child = Thread::query()->where('parent_thread_id', $thread->id)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    expect($child->fresh()->append_system_prompt)->toContain('SENSITIVE DATA');
});

it('an automation run gets the text of the run and no research ban', function () {
    modeThread();
    $automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => User::factory()->create()->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'repository' => 'acme/app',
        'prompt' => 'Update the outdated packages.',
    ]);
    $run = app(AutomationRunner::class)->start($automation, AutomationRunReason::Time);
    $task = YakTask::query()->where('thread_id', $run->thread_id)->sole();

    expect(YakPromptBuilder::taskPrompt($task))
        ->toStartWith('This is a run of the automation')
        ->toContain('Update the outdated packages.')
        ->toContain('Use the question tool, ask once in this thread')
        ->toContain('Commit any code you changed')
        ->not->toContain('Do NOT')
        ->not->toContain('AskUserQuestion');
});

it('the joint test says how to get the branches, names each part by its key and carries the recording rules', function () {
    [$thread] = modeThread();
    proposePlan($thread, [planPart('api'), planPart('docs', ['repo' => 'acme/website'])], ['needs_joint_test' => true]);
    $prompt = (new ReflectionMethod(JointTest::class, 'prompt'))->invoke(app(JointTest::class), ThreadPlan::query()->sole());
    $branch = Thread::query()->where('parent_thread_id', $thread->id)->where('repo', 'acme/website')->sole()->branch;

    expect($prompt)
        ->toContain("- `docs` (Docs): acme/website, branch `{$branch}`")
        ->toContain('Call `add_repository` with the role `context`')
        ->toContain('outside `/workspace`')
        ->toContain('This turn records')
        ->toContain('`/workspace/.yak-artifacts/`')
        ->toContain('PHASE B')
        ->toContain('report_joint_test');
});

it('an answer-only follow-up gets no instruction to change, commit, record or rewrite', function () {
    $prompt = YakPromptBuilder::followUpPrompt('- [c:7] app/Export.php:3 why a queue here?', answerOnly: true);

    expect($prompt)->toContain('This run answers only')
        ->toContain('## What changed in this run')
        ->toContain('## Replies')
        ->not->toContain('commit any code changes')
        ->not->toContain('request_walkthrough')
        ->not->toContain('## PR description')
        ->not->toContain('speculative PR');
});

it('a server for looking at the change is the one exception to running in the foreground', function () {
    expect(modeFirstTurn(...modeThread()))
        ->toContain('The one exception is a server you need while you work')
        ->not->toContain('There is no harness to resume you');
});
