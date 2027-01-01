<?php

use App\DataTransferObjects\PreviewManifest;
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
use App\Prompts\ApiRequestRules;
use App\Services\Automations\AutomationRunner;
use App\Services\Plans\JointTest;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(function (): void {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
});

/**
 * A main thread in acme/app, with its task, as a person starts it on the dashboard.
 *
 * @return array{0: Thread, 1: YakTask}
 */
function reviewsG5Thread(): array
{
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => [], 'truncated' => false])]);
    $thread = planParent(['title' => 'Add the export', 'sandbox_container' => 'main', 'sandbox_state' => ThreadSandboxState::Running]);
    $task = YakTask::query()->where('thread_id', $thread->id)->sole();
    $task->update(['repo' => 'acme/app', 'source' => 'dashboard', 'description' => 'Add a CSV export.']);

    return [$thread, $task->fresh()];
}

/** Everything the agent of a thread is told in its first turn: its standing instructions and the prompt of the turn. */
function reviewsG5FirstTurn(Thread $thread, YakTask $task): string
{
    return YakPromptBuilder::threadSystemPrompt($task, $thread) . "\n\n" . YakPromptBuilder::taskPrompt($task);
}

function reviewsG5Child(Thread $thread): Thread
{
    proposePlan($thread, [planPart('docs', ['repo' => 'acme/website'])]);
    $child = Thread::query()->where('parent_thread_id', $thread->id)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    return $child->fresh();
}

it('adds the rules about API requests when the manifest has an api block, also before a preview read it', function (): void {
    Repository::factory()->create(['slug' => 'acme/stored', 'preview_manifest' => ['port' => 3000, 'api' => ['test_keys' => []]]]);
    $thread = apiThread();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread))
        ->toContain('API REQUESTS:')
        ->toContain('Before your first edit of an API change, send the requests that cover it')
        ->toContain('After your last edit of a turn that changed the API, restart the app if it does not reload')
        ->toContain('the new behavior, the unchanged case and one refusal')
        ->toContain('Name each request by the behavior it shows')
        ->toContain('keep: false')
        ->toContain('Never put response bodies or headers in a pull request')
        ->and(ApiRequestRules::text($thread))->not->toContain('—')
        ->and(ApiRequestRules::text(previewSandboxThread(['repo' => 'acme/stored'])))->toStartWith('API REQUESTS:');
});

it('adds no API rules without an api block, without a manifest or under the limits of a public repo', function (): void {
    $without = previewSandboxThread();
    expect(ApiRequestRules::text($without))->toBeNull()
        ->and(YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $without->id, 'repo' => $without->repo]), $without))
        ->not->toContain('API REQUESTS:');

    app(ThreadPreviewDevServer::class)->cacheManifest($without, PreviewManifest::fromArray(['port' => 3000]));
    expect(ApiRequestRules::text($without))->toBeNull();

    $public = previewSandboxThread(['repo' => Repository::factory()->public()->create(['slug' => 'acme/open'])->slug]);
    app(ThreadPreviewDevServer::class)->cacheManifest($public, PreviewManifest::fromArray(['port' => 3000, 'api' => ['test_keys' => []]]));

    expect($public->hasPublicRepoLimits())->toBeTrue()
        ->and(ApiRequestRules::text($public))->toBeNull();
});

it('gives a run without a thread no rule about Yak tools, people, plans or pull requests', function (): void {
    $rules = ['update_steps', 'set_checklist', 'propose_plan', 'propose_automation', 'request_walkthrough', 'spawn_thread', 'raise_decision', 'question tool', 'git add', 'body of the pull request', 'SHARED FILES', 'SEVERAL PEOPLE'];
    $found = fn (string $prompt): array => array_values(array_filter($rules, fn (string $rule): bool => str_contains($prompt, $rule)));

    foreach ([TaskMode::Review, TaskMode::Setup] as $mode) {
        $prompt = YakPromptBuilder::systemPrompt(YakTask::factory()->create(['mode' => $mode]));

        expect($prompt)->toContain('REPORT ONLY')->and($found($prompt))->toBe([]);
    }

    Prompt::updateOrCreate(['slug' => 'system'], ['content' => 'Custom rules for {{ $taskId }}', 'is_customized' => true]);

    expect($found(YakPromptBuilder::systemPrompt(YakTask::factory()->create())))->toBe([]);
});

it('tells a thread with one guessed repository how to code, look, record and object to the repository', function (): void {
    expect(reviewsG5FirstTurn(...reviewsG5Thread()))
        ->toContain('```wrong_repository')
        ->toContain('- acme/website')
        ->toContain('You may look at your own change with `yak-browser`')
        ->toContain('Do not record a walkthrough unless the request itself tells you to record one')
        ->toContain('call the `request_walkthrough` tool once, after your work is committed, when the change can be seen in a browser, changes what an API or CLI returns, or changes logic or rules a reviewer should confirm (billing, limits, calculations, permissions). Not for a refactor, a dependency bump, or a change to tests or docs only.')
        ->toContain('The one exception is a server you need while you work')
        ->not->toContain('There is no harness to resume you')
        ->not->toContain('Do not call it for a change nobody can see')
        ->not->toContain('do not take screenshots')
        ->not->toContain('Not shown:')
        ->not->toContain('PHASE B');
});

it('has a thread with two repositories to change work on both itself', function (): void {
    [$thread, $task] = reviewsG5Thread();
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/website', 'sandbox_path' => '/home/yak/extras/website']);

    expect(reviewsG5FirstTurn($thread, $task))
        ->toContain('work here on every repository that this thread has with the role changes')
        ->toContain('Call propose_plan only when the work is better done side by side')
        ->not->toContain('write no code in this thread')
        ->not->toContain('wrong_repository');
});

it('tells a thread without a repository to add one, and lists only the ones it added', function (): void {
    reviewsG5Thread();
    $slug = Repository::workspace()->slug;
    $thread = Thread::factory()->create(['repo' => $slug]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $slug, 'role' => RepositoryRole::Primary]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $slug, 'source' => 'dashboard', 'description' => 'Fix the typo in acme/app.']);

    expect(reviewsG5FirstTurn($thread, $task))->toContain('call `add_repository`')->not->toContain('wrong_repository');

    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'sandbox_path' => '/home/yak/extras/app']);

    expect(reviewsG5FirstTurn($thread->fresh(), $task))
        ->toContain('- `/home/yak/extras/app`: acme/app (changes)')
        ->not->toContain('The primary repository is at `/workspace`')
        ->not->toContain('(primary)');
});

it('tells a sub-thread where its work goes, gives it the rule about sensitive data and nothing about plans', function (): void {
    [$thread] = reviewsG5Thread();
    ThreadConnectionUse::query()->create(['root_thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true])->id]);
    $child = reviewsG5Child($thread);

    expect($child->append_system_prompt)->toContain('SENSITIVE DATA')
        ->and($child->append_system_prompt . TaskRun::query()->where('thread_id', $child->id)->sole()->prompt)
        ->toContain('Yak opens a pull request for your branch when you finish')
        ->toContain('request_walkthrough')
        ->toContain('update_steps')
        ->not->toContain('propose_plan')
        ->not->toContain('spawn_thread')
        ->not->toContain('set_checklist')
        ->not->toContain('wrong_repository');
});

it('gives an automation run the text of the run and no research ban', function (): void {
    reviewsG5Thread();
    $automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => User::factory(),
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'repository' => 'acme/app',
        'prompt' => 'Update the outdated packages.',
    ]);
    $run = app(AutomationRunner::class)->start($automation, AutomationRunReason::Time);

    expect(YakPromptBuilder::taskPrompt(YakTask::query()->where('thread_id', $run->thread_id)->sole()))
        ->toStartWith('This is a run of the automation')
        ->toContain('Update the outdated packages.')
        ->toContain('Use the question tool, ask once in this thread')
        ->toContain('Commit any code you changed')
        ->not->toContain('Do NOT')
        ->not->toContain('AskUserQuestion');
});

it('tells the joint test how to get the branches, names each part by its key, records and changes no code', function (): void {
    [$thread] = reviewsG5Thread();
    proposePlan($thread, [planPart('api'), planPart('docs', ['repo' => 'acme/website'])], ['needs_joint_test' => true]);
    $prompt = (new ReflectionMethod(JointTest::class, 'prompt'))->invoke(app(JointTest::class), ThreadPlan::query()->sole());
    $branch = Thread::query()->where('parent_thread_id', $thread->id)->where('repo', 'acme/website')->sole()->branch;

    expect($prompt)
        ->toContain("- `docs` (Docs): acme/website, branch `{$branch}`")
        ->toContain('Call `add_repository` with the role `context`')
        ->toContain('outside `/workspace`')
        ->toContain('This turn records')
        ->toContain('`/workspace/.yak-artifacts/`')
        ->toContain('Do not change code, commit or push in this turn')
        ->toContain('PHASE B')
        ->toContain('report_joint_test');
});

it('asks a follow-up to record again when a shot changes, and an answer-only one to change nothing', function (): void {
    expect(YakPromptBuilder::followUpPrompt('Rename the field'))
        ->toContain('call `request_walkthrough` after you commit')
        ->toContain('(a page, what an API or CLI returns, or logic a reviewer should confirm)')
        ->and(YakPromptBuilder::followUpPrompt('- [c:7] app/Export.php:3 why a queue here?', answerOnly: true))
        ->toContain('This run answers only')
        ->toContain('## What changed in this run')
        ->toContain('## Replies')
        ->not->toContain('commit any code changes')
        ->not->toContain('request_walkthrough')
        ->not->toContain('## PR description')
        ->not->toContain('speculative PR');
});

it('has the recording turn check and fix before it films', function (): void {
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
        ->not->toContain('Implement and verify')
        ->not->toContain('SKIP THE FILMING');
});

it('has the recording turn record in plain words, with shots that the linter accepts', function (): void {
    expect(YakPromptBuilder::recordWalkthroughPrompt())
        ->toContain('The people who watch this include marketing, sales and support. Say what changed for a customer in plain words. Never read out code identifiers, underscores or header names; describe what they mean.')
        ->toContain('Show code only when nothing running can show the point, such as a value no request reached.')
        ->toContain('Start from `git diff` against the default branch: list what the change actually does. Then match each item to a goal of the request. Each shot proves one item, and its `say` states only what is on screen.')
        ->toContain('For each behaviour show the new behaviour, the unchanged case, and one refusal or edge case where there is one.')
        ->toContain('Name every goal of the request that no shot proves in the `outro`, starting `Not shown:` (at most 120 characters), and in your result summary.')
        ->toContain('It opens straight on the first shot, so the first shot shows the change itself')
        ->toContain('at most 14 words and 90 characters')
        ->toContain('Film the change as one continuous flow wherever you can.')
        ->toContain('Use as many shots as the change has behaviours to prove, no more.')
        ->toContain('If the change has nothing a reviewer needs to confirm (a refactor, a dependency bump, tests or docs only), record nothing, say so in one sentence and end with the `skipped` status line.')
        ->toContain('{ "run": "acme export --format csv orders.csv", "highlight": ["orders.csv"] }')
        ->toContain('"highlight"')
        ->toContain('{ "code": "app/Orders/Totals.php", "lines": "12-24" }')
        ->toContain('"diff": true')
        ->toContain('{ "show": "visuals/order-flow.svg" }')
        ->toContain('{ "step": n }')
        ->toContain('`lines` is always required, at most 18 lines')
        ->toContain('data-step="1"')
        ->toContain('`var(--yak-ink)`')
        ->toContain('APP_URL=http://localhost:8000 BEFORE_URL=http://localhost:8001 yak-browser shoot')
        ->toContain('1 to 5 distinct titles')
        ->toContain('1–12 shots')
        ->toContain('rejects a cut it estimates at over 90 seconds and warns above 45')
        ->toContain('{ "request": "Order total", "compare": true }')
        ->toContain('Send each request you want to film with `send_api_request` and keep it; the shot names it by its name.')
        ->toContain('To show the old response, start the default branch on another port and send the same request, with the same name, with `base_branch_port`; then set `"compare": true`.')
        ->toContain('is refused unless this branch already answered that request')
        ->toContain('curl in a terminal shot is a fallback only when the app runs in the sandbox but cannot be reached by `send_api_request`')
        ->toContain('Leave the shot out and name the goal in the `Not shown:` outro line only when the app runs on the person\'s computer or does not run at all.')
        ->toContain('at most 5 different requests can be kept per turn; sending one again under its name is not limited')
        ->toContain('after every kept answer in this turn')
        ->toContain('is never sent again in the recording: film the send kept during the coding turn')
        ->toContain('Use sandbox or test keys only')
        ->toContain('git worktree add /tmp/yak-before origin/<default-branch>')
        ->toContain('The worktree has no installed dependencies, so install them there with the repository\'s own setup commands (for example `composer install` and `npm ci`)')
        ->toContain('never symlink `vendor` or `node_modules` from the current checkout')
        ->toContain("APP_URL=http://localhost:8000 BEFORE_URL=http://localhost:8001 yak-browser shoot .yak-artifacts/script.json --base <url>\n   ```")
        ->toContain('The two addresses are needed only when the script has terminal shots that use them; use the real ports.')
        ->toContain('The re-run command keeps the same `APP_URL=… BEFORE_URL=…` prefix.')
        ->toContain('Only read-only')
        ->toContain('the old behaviour is not shown')
        ->toContain('only if the repository\'s own tests already use it')
        ->toContain('Say so in the `say` of that shot')
        ->toContain('theme variables only, type at least 22 px, about 8 boxes at most, labelled axes; no Mermaid or chart library')
        ->toContain('A visual always sits next to the request, code or terminal shot that proves it')
        ->toContain('more than a third')
        ->not->toContain('has no visible surface')
        ->not->toContain('An API response is shown with a terminal shot that runs `curl -s -i`')
        ->not->toContain('3–12 shots');
});

it('asks for screenshots instead of a film only when a person skipped the filming', function (): void {
    expect(YakPromptBuilder::recordWalkthroughPrompt(skipsFilming: true))
        ->toContain('CHECK AND FIX')
        ->toContain('SKIP THE FILMING')
        ->toContain('do not run `yak-browser script` or `yak-browser shoot`')
        ->toContain('mkdir -p .yak-artifacts/screenshots')
        ->toContain('yak-browser screenshot "$PWD/.yak-artifacts/screenshots/<id>.png"')
        ->toContain('{"screenshots": [{"id": "<id>"');
});
