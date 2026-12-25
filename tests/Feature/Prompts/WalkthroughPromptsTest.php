<?php

use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SessionFileSync;
use App\YakPromptBuilder;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

beforeEach(function () {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
});

function walkthroughCodingTurn(): string
{
    $thread = planParent(['title' => 'Add the export']);
    $task = YakTask::query()->where('thread_id', $thread->id)->sole();
    $task->update(['repo' => 'acme/app', 'source' => 'dashboard', 'description' => 'Add a CSV export.']);

    return YakPromptBuilder::threadSystemPrompt($task->fresh(), Thread::query()->findOrFail($thread->id)) . "\n\n" . YakPromptBuilder::taskPrompt($task->fresh());
}

it('the coding turn asks for a walkthrough of browser, API, CLI and logic changes only', function () {
    $prompt = walkthroughCodingTurn();

    expect($prompt)
        ->toContain('call the `request_walkthrough` tool once, after your work is committed, when the change can be seen in a browser, changes what an API or CLI returns, or changes logic or rules a reviewer should confirm (billing, limits, calculations, permissions). Not for a refactor, a dependency bump, or a change to tests or docs only.')
        ->not->toContain('Do not call it for a change nobody can see')
        ->not->toContain('PHASE B')
        ->not->toContain('Not shown:');
});

it('the follow-up turn asks for a new walkthrough when a shot would change', function () {
    expect(YakPromptBuilder::followUpPrompt('Rename the field'))
        ->toContain('call `request_walkthrough` after you commit')
        ->toContain('(a page, what an API or CLI returns, or logic a reviewer should confirm)');
});

it('the recording turn tells Claude to record in plain words and to prove what the change does', function () {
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
        ->not->toContain('has no visible surface');
});

it('the recording turn teaches page, terminal, code and diagram shots as the linter accepts them', function () {
    $prompt = YakPromptBuilder::recordWalkthroughPrompt();

    expect($prompt)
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
        ->not->toContain('An API response is shown with a terminal shot that runs `curl -s -i`')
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
        ->not->toContain('3–12 shots');
});

it('asks for screenshots instead of a film only when a person skipped the filming', function () {
    expect(YakPromptBuilder::recordWalkthroughPrompt())->not->toContain('SKIP THE FILMING')
        ->and(YakPromptBuilder::recordWalkthroughPrompt(skipsFilming: true))
        ->toContain('CHECK AND FIX')
        ->toContain('SKIP THE FILMING')
        ->toContain('do not run `yak-browser script` or `yak-browser shoot`')
        ->toContain('mkdir -p .yak-artifacts/screenshots')
        ->toContain('yak-browser screenshot "$PWD/.yak-artifacts/screenshots/<id>.png"')
        ->toContain('{"screenshots": [{"id": "<id>"');
});
