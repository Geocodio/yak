<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RunFollowUpJob;
use App\Models\GitHubInstallationToken;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\YakTask;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../Support/FinishTurnHelpers.php';

beforeEach(function () {
    linkGitHubPerson();
    Queue::fake();
    Process::fake(['*' => Process::result('')]);
    Http::fake([
        ...installationFakes(['contents' => 'write', 'metadata' => 'read', 'issues' => 'write'], ['acme/web'], 99, withTokens: true),
        'api.github.com/repos/acme/web/pulls/9' => Http::response([
            'html_url' => 'https://github.com/acme/web/pull/9', 'number' => 9, 'state' => 'open', 'draft' => false, 'title' => 'Split warnings',
            'head' => ['ref' => 'feature/warnings', 'sha' => str_repeat('0', 40), 'repo' => ['full_name' => 'acme/web']],
            'base' => ['ref' => 'main', 'sha' => str_repeat('b', 40)],
            'user' => ['login' => 'michael', 'id' => TEST_GITHUB_PERSON_ID],
        ]),
        'api.github.com/*' => Http::response(['id' => 1], 201),
    ]);
    useGitHubAppKey();
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'web', 'github_full_name' => 'acme/web', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
});

function externalTask(): YakTask
{
    return YakTask::factory()->create([
        'repo' => 'web', 'mode' => TaskMode::Fix, 'status' => TaskStatus::Pending,
        'branch_name' => 'feature/warnings', 'session_id' => null,
        'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9,
        'targets_external_pr' => true, 'summon_review_comment_id' => 4107,
        'description' => 'fix it',
    ]);
}

/**
 * @param  string|array<string, mixed>  $result
 */
function runExternal(YakTask $task, FakeSandboxManager $sandbox, string|array $result): void
{
    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $sandbox, $result);
}

it('pushes without force or rebase when the branch has not moved, and links the commit', function () {
    $sandbox = (new FakeSandboxManager)->setHeadSha(str_repeat('a1', 20));
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nScoped `_warnings` to the status schema.\n\n## PR description\n\nRewritten description.");

    expect($sandbox->commandsMatching('git reset --hard HEAD'))->toHaveCount(1)
        ->and($sandbox->commandsMatching('git clean'))->toBe([])
        ->and($sandbox->commandsMatching("git fetch origin 'feature/warnings'"))->not->toBe([])
        ->and($sandbox->commandsMatching('git rebase'))->toBe([])
        ->and($sandbox->commandsMatching("git push origin 'HEAD:feature/warnings'"))->toHaveCount(1)
        ->and($sandbox->commandsMatching('--force'))->toBe([]);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->pr_body_update)->toBeNull();

    Queue::assertNotPushed(ProcessCIResultJob::class);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/9/comments/4107/replies')
        && str_contains($request['body'], 'Scoped `_warnings`')
        && str_contains($request['body'], 'Pushed a1a1a1a: https://github.com/acme/web/commit/' . str_repeat('a1', 20)));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/repos/acme/web/pulls/9')
        && $request['body'] === 'Rewritten description.');
});

it('leaves the description alone when the agent reports it unchanged', function () {
    $task = externalTask();

    runExternal($task, new FakeSandboxManager, "## What changed in this run\n\nDid it.\n\n## PR description\n\nUnchanged.");

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
});

it('leaves the description alone when the agent made no commits', function () {
    $task = externalTask();

    runExternal($task, (new FakeSandboxManager)->setCommitCount(0), "## What changed in this run\n\nAnswered.\n\n## PR description\n\nRewritten description.");

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
});

it('rebases onto the moved branch and pushes', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('merge-base --is-ancestor');
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($sandbox->commandsMatching("git rebase 'origin/feature/warnings'"))->toHaveCount(1)
        ->and($sandbox->commandsMatching("git push origin 'HEAD:feature/warnings'"))->toHaveCount(1)
        ->and($task->fresh()->status)->toBe(TaskStatus::Success);
});

it('aborts the rebase, replies, and fails when the branch moved and the rebase conflicts', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('merge-base --is-ancestor')->failCommand("git rebase 'origin", 'CONFLICT');
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($sandbox->commandsMatching('git rebase --abort'))->toHaveCount(1)
        ->and($sandbox->commandsMatching('git push'))->toBe([])
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed);
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), 'changed while I was working')
        && ! str_contains((string) ($request->data()['body'] ?? ''), 'CONFLICT'));
});

it('logs the git error but keeps it off the PR when the branch cannot be fetched', function () {
    Log::spy()->shouldReceive('channel')->andReturnSelf();
    $sandbox = (new FakeSandboxManager)->failCommand("git fetch origin 'feature/warnings'", 'fatal: raw fetch stderr', 128);
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($sandbox->commandsMatching('git push'))->toBe([])
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ($context['error'] ?? null) === 'fatal: raw fetch stderr');
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), "couldn't update the branch")
        && ! str_contains((string) ($request->data()['body'] ?? ''), 'raw fetch stderr'));
});

it('fails with a crafted reply when the push is rejected', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('git push', '! [rejected] raw stderr');
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), 'GitHub rejected the push')
        && ! str_contains((string) ($request->data()['body'] ?? ''), 'raw stderr'));
});

it('does not push a key that Claude could see onto the branch of a person', function () {
    Thread::created(fn (Thread $thread) => ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->id]));
    $sandbox = (new FakeSandboxManager)->failCommand('yak-check-commits', 'raw stderr', 3);
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($sandbox->commandsMatching('git push'))->toBe([])->and($task->fresh()->status)->toBe(TaskStatus::Failed);
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), 'may hold a key')
        && ! str_contains((string) ($request->data()['body'] ?? ''), 'raw stderr'));
});

it('keeps raw exception text off the PR', function () {
    $sandbox = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            if (str_contains($command, 'rev-parse --abbrev-ref')) {
                throw new RuntimeException('git config credential.helper password=secret');
            }

            return parent::run($containerName, $command, $timeout, $asRoot, $input, $output);
        }
    };
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toContain('password=secret');
    Http::assertSent(fn (Request $request): bool => str_starts_with((string) ($request->data()['body'] ?? ''), "I couldn't finish this. The details are on the thread."));
    Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), 'secret'));
});

it('replies with the answer when the agent made no commits', function () {
    $sandbox = (new FakeSandboxManager)->setCommitCount(0);
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nNo change needed: the schema is already split.");

    expect($sandbox->commandsMatching('git push'))->toBe([])
        ->and($task->fresh()->status)->toBe(TaskStatus::Success);
    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), 'No change needed'));
});

it('quotes the conversation comment it answers, since it has no thread', function () {
    $sandbox = (new FakeSandboxManager)->setCommitCount(0);
    $task = externalTask();
    $task->update(['summon_review_comment_id' => null, 'summon_quote' => "/yak How slow is this?\nIt already takes hours."]);

    runExternal($task, $sandbox, "## What changed in this run\n\nIt adds a few minutes.");

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/9/comments')
        && str_starts_with((string) ($request->data()['body'] ?? ''), "> /yak How slow is this?\n> It already takes hours.\n\nIt adds a few minutes."));
});

it('posts thread replies instead of a summary when the agent wrote them', function () {
    $sandbox = new FakeSandboxManager;
    $task = externalTask();
    $task->update(['description' => '- [c:4135] fix this please!']);

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.\n\n## Replies\n\n- [c:4135] Fixed in the latest commit.");

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/9/comments/4135/replies'));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/9/comments/4107/replies'));
});

it('posts the summary reply when none of the agent replies match the description', function () {
    $sandbox = new FakeSandboxManager;
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.\n\n## Replies\n\n- [c:9999] Unrelated.");

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/comments/9999/replies'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/9/comments/4107/replies')
        && str_contains((string) ($request->data()['body'] ?? ''), 'Did it.'));
});

it('still succeeds without a second reply when the summary reply cannot be posted', function () {
    Http::fake(['api.github.com/*' => Http::response([], 500)]);
    $sandbox = new FakeSandboxManager;
    $task = externalTask();

    runExternal($task, $sandbox, "## What changed in this run\n\nDid it.");

    expect($task->fresh()->status)->toBe(TaskStatus::Success);
    Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request->data()['body'] ?? ''), "couldn't finish"));
});

it('parks instead of replying when the agent asks a question', function () {
    $sandbox = new FakeSandboxManager;
    $task = externalTask();
    $block = "```clarification\n" . json_encode(['questions' => [sampleQuestion('scope')->toArray()]]) . "\n```";

    runExternal($task, $sandbox, "Need a call\n\n{$block}");

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($sandbox->commandsMatching('git push'))->toBe([]);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/replies'));
});

it('requests an incremental review of the pushed changes when Yak reviewed the PR before', function () {
    Repository::where('slug', 'web')->update(['pr_review_enabled' => true]);
    PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 9, 'commit_sha_reviewed' => str_repeat('c', 40)]);
    $sandbox = (new FakeSandboxManager)->setHeadSha(str_repeat('a1', 20));

    runExternal(externalTask(), $sandbox, "## What changed in this run\n\nDid it.");

    $review = YakTask::where('mode', TaskMode::Review)->sole();
    $context = json_decode((string) $review->context, true);
    expect($context['head_sha'])->toBe(str_repeat('a1', 20))
        ->and($context['review_scope'])->toBe('incremental')
        ->and($context['incremental_base_sha'])->toBe(str_repeat('c', 40));
});

it('requests no review when the agent made no commits', function () {
    Repository::where('slug', 'web')->update(['pr_review_enabled' => true]);

    runExternal(externalTask(), (new FakeSandboxManager)->setCommitCount(0), "## What changed in this run\n\nAnswered.");

    expect(YakTask::where('mode', TaskMode::Review)->exists())->toBeFalse();
});

it('requests no review when review is off for the repository', function () {
    runExternal(externalTask(), (new FakeSandboxManager)->setHeadSha(str_repeat('a1', 20)), "## What changed in this run\n\nDid it.");

    expect(YakTask::where('mode', TaskMode::Review)->exists())->toBeFalse();
});

it('leaves a task that already failed alone when a stale follow-up job runs', function () {
    $task = externalTask();
    $task->update(['status' => TaskStatus::Failed, 'error_log' => 'Retry made no changes to the branch.']);

    (new RunFollowUpJob($task))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('Retry made no changes to the branch.');
});
