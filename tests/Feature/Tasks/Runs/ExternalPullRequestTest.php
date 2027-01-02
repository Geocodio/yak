<?php

use App\Channels\GitHub\PullRequestSummonReplier;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\ProcessCIResultJob;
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

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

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
    Repository::factory()->create(['slug' => 'web', 'github_full_name' => 'acme/web']);
});

/** @param array<string, mixed> $attributes */
function tasksG4ExternalTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'repo' => 'web', 'mode' => TaskMode::Fix, 'branch_name' => 'feature/warnings',
        'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9,
        'targets_external_pr' => true, 'summon_review_comment_id' => 4107, 'description' => 'fix it', ...$attributes,
    ]);
}

function tasksG4FinishExternal(YakTask $task, FakeSandboxManager $sandbox, string $summary): YakTask
{
    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $sandbox, $summary);

    return $task->fresh();
}

/** Whether a reply or edit sent to GitHub has the text in its body. */
function tasksG4BodyHas(Request $request, string $text): bool
{
    return str_contains((string) ($request->data()['body'] ?? ''), $text);
}

test('a change is pushed without force, linked in the reply, described and checked again', function () {
    Repository::where('slug', 'web')->update(['pr_review_enabled' => true]);
    PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 9, 'commit_sha_reviewed' => str_repeat('c', 40)]);
    $head = str_repeat('a1', 20);
    $sandbox = (new FakeSandboxManager)->setHeadSha($head);

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), $sandbox, "## What changed in this run\n\nScoped `_warnings`.\n\n## PR description\n\nRewritten description.");

    expect($sandbox->commandsMatching('git reset --hard HEAD'))->toHaveCount(1)
        ->and($sandbox->commandsMatching('git clean'))->toBe([])
        ->and($sandbox->commandsMatching("git fetch origin 'feature/warnings'"))->not->toBe([])
        ->and($sandbox->commandsMatching('git rebase'))->toBe([])
        ->and($sandbox->commandsMatching("git push origin 'HEAD:feature/warnings'"))->toHaveCount(1)
        ->and($sandbox->commandsMatching('--force'))->toBe([])
        ->and($task->status)->toBe(TaskStatus::Success)
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->pr_body_update)->toBeNull();
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/9/comments/4107/replies')
        && tasksG4BodyHas($request, 'Scoped `_warnings`')
        && tasksG4BodyHas($request, "Pushed a1a1a1a: https://github.com/acme/web/commit/{$head}"));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/repos/acme/web/pulls/9')
        && $request['body'] === 'Rewritten description.');

    $context = json_decode((string) YakTask::where('mode', TaskMode::Review)->sole()->context, true);
    expect($context['head_sha'])->toBe($head)
        ->and($context['review_scope'])->toBe('incremental')
        ->and($context['incremental_base_sha'])->toBe(str_repeat('c', 40));
});

test('an answer without commits quotes the comment and changes nothing', function () {
    Repository::where('slug', 'web')->update(['pr_review_enabled' => true]);
    $sandbox = (new FakeSandboxManager)->setCommitCount(0);
    $task = tasksG4ExternalTask(['summon_review_comment_id' => null, 'summon_quote' => "/yak How slow is this?\nIt already takes hours."]);

    $task = tasksG4FinishExternal($task, $sandbox, "## What changed in this run\n\nIt adds a few minutes.\n\n## PR description\n\nRewritten description.");

    expect($sandbox->commandsMatching('git push'))->toBe([])
        ->and($task->status)->toBe(TaskStatus::Success)
        ->and(YakTask::where('mode', TaskMode::Review)->exists())->toBeFalse();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/9/comments')
        && str_starts_with((string) ($request->data()['body'] ?? ''), "> /yak How slow is this?\n> It already takes hours.\n\nIt adds a few minutes."));
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
});

test('a moved branch is rebased onto, and an unchanged description and no review setting stay quiet', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('merge-base --is-ancestor')->setHeadSha(str_repeat('a1', 20));

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), $sandbox, "## What changed in this run\n\nDid it.\n\n## PR description\n\nUnchanged.");

    expect($sandbox->commandsMatching("git rebase 'origin/feature/warnings'"))->toHaveCount(1)
        ->and($sandbox->commandsMatching("git push origin 'HEAD:feature/warnings'"))->toHaveCount(1)
        ->and($task->status)->toBe(TaskStatus::Success)
        ->and(YakTask::where('mode', TaskMode::Review)->exists())->toBeFalse();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
});

test('a git failure fails the task with a written reply that keeps git output off the pull request', function (array $failures, string $reply, string $hidden, int $pushes) {
    Log::spy()->shouldReceive('channel')->andReturnSelf();
    $sandbox = new FakeSandboxManager;
    foreach ($failures as $command => $error) {
        $sandbox->failCommand($command, $error);
    }

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), $sandbox, "## What changed in this run\n\nDid it.");

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($sandbox->commandsMatching('git push'))->toHaveCount($pushes);
    Http::assertSent(fn (Request $request): bool => tasksG4BodyHas($request, $reply));
    Http::assertNotSent(fn (Request $request): bool => tasksG4BodyHas($request, $hidden));
})->with([
    'the rebase conflicts' => [['merge-base --is-ancestor' => '', "git rebase 'origin" => 'CONFLICT'], 'changed while I was working', 'CONFLICT', 0],
    'the fetch fails' => [["git fetch origin 'feature/warnings'" => 'fatal: raw fetch stderr'], "couldn't update the branch", 'raw fetch stderr', 0],
    'the push is rejected' => [['git push' => '! [rejected] raw stderr'], 'GitHub rejected the push', 'raw stderr', 1],
]);

test('a key that Claude could see is not pushed onto the branch of a person', function () {
    Thread::created(fn (Thread $thread) => ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->id]));
    $sandbox = (new FakeSandboxManager)->failCommand('yak-check-commits', 'raw stderr', 3);

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), $sandbox, "## What changed in this run\n\nDid it.");

    expect($sandbox->commandsMatching('git push'))->toBe([])->and($task->status)->toBe(TaskStatus::Failed);
    Http::assertSent(fn (Request $request): bool => tasksG4BodyHas($request, 'may hold a key') && ! tasksG4BodyHas($request, 'raw stderr'));
});

test('a rebase conflict aborts the rebase, and a failed fetch is logged with its error', function () {
    Log::spy()->shouldReceive('channel')->andReturnSelf();
    $conflict = (new FakeSandboxManager)->failCommand('merge-base --is-ancestor')->failCommand("git rebase 'origin", 'CONFLICT');
    tasksG4FinishExternal(tasksG4ExternalTask(), $conflict, "## What changed in this run\n\nDid it.");
    $noFetch = (new FakeSandboxManager)->failCommand("git fetch origin 'feature/warnings'", 'fatal: raw fetch stderr', 128);
    tasksG4FinishExternal(tasksG4ExternalTask(), $noFetch, "## What changed in this run\n\nDid it.");

    expect($conflict->commandsMatching('git rebase --abort'))->toHaveCount(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ($context['error'] ?? null) === 'fatal: raw fetch stderr');
});

test('raw exception text stays on the task and off the pull request', function () {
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

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), $sandbox, "## What changed in this run\n\nDid it.");

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('password=secret');
    Http::assertSent(fn (Request $request): bool => str_starts_with((string) ($request->data()['body'] ?? ''), "I couldn't finish this. The details are on the thread."));
    Http::assertNotSent(fn (Request $request): bool => tasksG4BodyHas($request, 'secret'));
});

test('replies to review comments replace the summary reply only when they match the request', function (string $description, string $comment, string $answered, string $silent) {
    tasksG4FinishExternal(tasksG4ExternalTask(['description' => $description]), new FakeSandboxManager, "## What changed in this run\n\nDid it.\n\n## Replies\n\n- [c:{$comment}] Fixed in the latest commit.");

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), "/pulls/9/comments/{$answered}/replies"));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), "/comments/{$silent}/replies"));
})->with([
    'a matching reply' => ['- [c:4135] fix this please!', '4135', '4135', '4107'],
    'an unrelated reply' => ['fix it', '9999', '4107', '9999'],
]);

test('a reply that cannot be posted does not fail the task or add a failure reply', function () {
    $this->mock(PullRequestSummonReplier::class)->shouldReceive('replyForTask')->once()->andThrow(new RuntimeException('GitHub is down'));

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), new FakeSandboxManager, "## What changed in this run\n\nDid it.");

    expect($task->status)->toBe(TaskStatus::Success);
    Http::assertNotSent(fn (Request $request): bool => tasksG4BodyHas($request, "couldn't finish"));
});

test('a question parks the task before anything is pushed or posted', function () {
    $sandbox = new FakeSandboxManager;
    $block = "```clarification\n" . json_encode(['questions' => [sampleQuestion('scope')->toArray()]]) . "\n```";

    $task = tasksG4FinishExternal(tasksG4ExternalTask(), $sandbox, "Need a call\n\n{$block}");

    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($sandbox->commandsMatching('git push'))->toBe([]);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/replies'));
});
