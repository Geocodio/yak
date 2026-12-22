<?php

use App\Ai\Agents\PullRequestTitleWriter;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\YakPullRequests;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskRunKind;
use App\Enums\TurnState;
use App\Exceptions\PullRequestHasNoChanges;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\Artifact;
use App\Models\CoOwnerRequest;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\WalkthroughPrSection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, SyncPullRequestDescriptionJob::class]);
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 99999);
});

/**
 * Fakes the GitHub calls of opening a PR for `org/my-repo`. `$compare` is the
 * compare answer: a `files` list, or a `status` for a failing call.
 *
 * @param  array<string, mixed>  $compare
 */
function fakePrOpening(array $compare = ['files' => [['filename' => 'app/Widget.php']]]): void
{
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 1, 'html_url' => 'https://github.com/org/my-repo/pull/1']),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => isset($compare['status']) ? Http::response([], $compare['status']) : Http::response($compare),
    ]);

    Process::fake(['git diff --name-only *' => Process::result('')]);

    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);
}

/*
|--------------------------------------------------------------------------
| PR Creation via GitHub App API
|--------------------------------------------------------------------------
*/

test('creates PR via GitHub API with installation token', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test_installation_token',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 42,
            'html_url' => 'https://github.com/org/my-repo/pull/42',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result("src/Auth.php\nsrc/Login.php"),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
        'default_branch' => 'main',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-123',
        'source' => 'slack',
        'description' => 'Fix login timeout bug',
        'result_summary' => 'Fixed the login timeout issue',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    $task->refresh();
    expect($task->pr_url)->toBe('https://github.com/org/my-repo/pull/42');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'api.github.com/repos/org/my-repo/pulls')
            && $request['head'] === 'yak/FIX-123'
            && $request['base'] === 'main';
    });
});

test('syncs the description of a PR it just opened', function () {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, SyncPullRequestDescriptionJob::class]);
    fakePrOpening();
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 1, 'html_url' => 'https://github.com/org/my-repo/pull/1']),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/SYNC-1', 'source' => 'manual']);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'org/my-repo' && $job->prNumber === 1);
});

test('uses cached installation token when not expired', function () {
    GitHubInstallationToken::factory()->create([
        'installation_id' => 99999,
        'token' => 'ghs_cached_token',
        'expires_at' => now()->addMinutes(30),
    ]);

    Http::fake([
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-CACHED',
        'source' => 'manual',
        'description' => 'Test cached token',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/pulls')
            && $request->hasHeader('Authorization', 'Bearer ghs_cached_token');
    });

    Http::assertNotSent(function ($request) {
        return str_contains($request->url(), '/access_tokens');
    });
});

test('requests new installation token when cached token is expired', function () {
    GitHubInstallationToken::factory()->expired()->create([
        'installation_id' => 99999,
        'token' => 'ghs_old_expired_token',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_fresh_token',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-EXPIRED',
        'source' => 'manual',
        'description' => 'Test expired token',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/access_tokens');
    });
});

test('caches installation token in database after request', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_new_cached',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-CACHE',
        'source' => 'manual',
        'description' => 'Test caching',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    $cached = GitHubInstallationToken::where('installation_id', 99999)->first();
    expect($cached)->not->toBeNull()
        ->and($cached->expires_at)->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| PR Title Format
|--------------------------------------------------------------------------
*/

test('PR title has no prefix for fix mode tasks', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-TITLE',
        'source' => 'manual',
        'description' => 'Fix broken auth',
        'mode' => 'fix',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return $request->method() === 'POST'
            && str_contains($request->url(), '/pulls')
            && $request['title'] === 'Fix broken auth';
    });
});

test('PR title uses the AI-written title when the writer is enabled', function () {
    config(['yak.pr_title_writer.enabled' => true]);
    PullRequestTitleWriter::fake(['Reject duplicate spam blocklist entries in Nova']);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-AI-TITLE',
        'source' => 'slack',
        'description' => 'Looks like this is the error: <https://acme.sentry.io/issues/123>',
        'result_summary' => 'Guarded the spam blocklist unique index with a validation rule.',
        'mode' => 'fix',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return $request->method() === 'POST'
            && str_contains($request->url(), '/pulls')
            && $request['title'] === 'Reject duplicate spam blocklist entries in Nova';
    });
});

test('PR title falls back to the truncated description when the writer fails', function () {
    config(['yak.pr_title_writer.enabled' => true]);
    PullRequestTitleWriter::fake(function () {
        throw new RuntimeException('provider down');
    });

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-FALLBACK',
        'source' => 'slack',
        'description' => 'Fix broken auth',
        'mode' => 'fix',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return $request->method() === 'POST'
            && str_contains($request->url(), '/pulls')
            && $request['title'] === 'Fix broken auth';
    });
});

test('PR title has no prefix for research mode tasks', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/RES-1',
        'source' => 'manual',
        'description' => 'Investigate memory leak',
        'mode' => 'research',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return $request->method() === 'POST'
            && str_contains($request->url(), '/pulls')
            && $request['title'] === 'Investigate memory leak';
    });
});

test('PR title keeps the Yak Setup prefix for setup tasks', function () {
    fakePrOpening();

    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/SETUP-1', 'source' => 'manual', 'description' => 'Set up the repo', 'mode' => 'setup', 'attempts' => 1]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && $request['title'] === 'Yak Setup: Set up the repo');
});

test('PR title takes the Yak Setup prefix when every changed file is under .yak', function () {
    fakePrOpening(['files' => [['filename' => '.yak/config.yml'], ['filename' => '.yak/setup.sh']]]);

    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/CFG-1', 'source' => 'manual', 'description' => 'Tune the config', 'mode' => 'fix', 'attempts' => 1]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && $request['title'] === 'Yak Setup: Tune the config');
});

test('PR title has no prefix when a changed file is outside .yak or the files cannot be read', function (array $compare) {
    fakePrOpening($compare);

    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/CFG-2', 'source' => 'manual', 'description' => 'Tune the config', 'mode' => 'fix', 'attempts' => 1]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && $request['title'] === 'Tune the config');
})->with([
    'mixed files' => [['files' => [['filename' => '.yak/config.yml'], ['filename' => 'app/A.php']]]],
    'compare fails' => [['status' => 500]],
]);

test('no pull request opens for a branch that changes nothing', function () {
    fakePrOpening(['files' => []]);

    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/EMPTY-1', 'source' => 'manual', 'description' => 'Tune the config', 'mode' => 'fix', 'attempts' => 1]);

    expect(fn () => app()->call([new CreatePullRequestJob($task), 'handle']))->toThrow(PullRequestHasNoChanges::class);

    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
    expect($task->fresh()->pr_url)->toBeNull();
});

test('PR title truncation preserves multi-byte characters at the boundary', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    // 56 ASCII chars + 3-byte • (bullet) would land byte 57 — the old
    // substr(0, 57) boundary — inside the multi-byte sequence, leaving
    // an orphan 0xE2 that Guzzle's json_encode rejects.
    $description = str_repeat('a', 56) . '• followed by more text to push past 60';

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-MB',
        'source' => 'manual',
        'description' => $description,
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $title = $request['title'];

        return mb_check_encoding($title, 'UTF-8')
            && ! str_starts_with($title, 'Yak')
            && str_ends_with($title, '...')
            && str_contains($title, '•');
    });
});

test('PR title truncates long descriptions', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $longDescription = str_repeat('A very long description that exceeds the limit ', 5);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-LONG',
        'source' => 'manual',
        'description' => $longDescription,
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return $request->method() === 'POST'
            && str_contains($request->url(), '/pulls')
            && ! str_starts_with($request['title'], 'Yak')
            && str_ends_with($request['title'], '...');
    });
});

/*
|--------------------------------------------------------------------------
| PR Body Template
|--------------------------------------------------------------------------
*/

test('PR body opens with the header sentence and holds the result summary as its description', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/test-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/test-repo',
        'path' => '/home/yak/repos/test-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/test-repo',
        'branch_name' => 'yak/FIX-BODY',
        'source' => 'linear',
        'external_id' => 'LIN-500',
        'external_url' => 'https://linear.app/team/LIN-500',
        'result_summary' => 'Refactored authentication flow',
        'attempts' => 2,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) use ($task) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        $threadUrl = route('threads.show', $task->thread()->first());

        return str_starts_with($body, "<!-- yak:header -->\n**[Yak thread]({$threadUrl})**")
            && str_contains($body, 'from [LIN-500](https://linear.app/team/LIN-500).')
            && str_contains($body, "<!-- yak:description -->\nRefactored authentication flow\n<!-- /yak:description -->")
            && ! str_contains($body, '**Source:**')
            && ! str_contains($body, '**Repository:**')
            && ! str_contains($body, '**Attempts:**')
            && ! str_contains($body, '**Task:**')
            && ! str_contains($body, '**Yak thread:**');
    });
});

test('PR body names the automated trigger in the header sentence', function (array $attributes, string $expectedLine) {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/test-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/test-repo',
        'path' => '/home/yak/repos/test-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/test-repo',
        'branch_name' => 'yak/FIX-TRIGGER',
        ...$attributes,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), '/pulls')
        && str_contains($request['body'], $expectedLine)
        && ! str_contains($request['body'], '**Task:**'));
})->with([
    'sentry' => [
        [
            'source' => 'sentry',
            'external_id' => '7547344735',
            'external_url' => 'https://sentry.io/organizations/acme/issues/7547344735/',
            'context' => json_encode(['sentry_issue_id' => '7547344735', 'error' => 'TypeError: Cannot assign string']),
        ],
        'started by a Sentry alert: [`TypeError: Cannot assign string`](https://sentry.io/organizations/acme/issues/7547344735/)',
    ],
    'sentry error with markdown and mentions' => [
        [
            'source' => 'sentry',
            'external_id' => '1',
            'external_url' => 'https://sentry.io/organizations/acme/issues/1/',
            'context' => json_encode(['sentry_issue_id' => '1', 'error' => "Bad `input`](https://evil.example) @acme/team\n# heading"]),
        ],
        "started by a Sentry alert: [`Bad 'input'](https://evil.example) @acme/team # heading`](https://sentry.io/organizations/acme/issues/1/)",
    ],
    'flaky test' => [
        [
            'source' => 'flaky-test',
            'external_id' => 'flaky-test:commit:abc',
            'external_url' => 'https://github.com/org/test-repo/actions/runs/1',
            'context' => json_encode(['tests' => [['test_name' => 'FooTest > it works', 'build_urls' => ['https://github.com/org/test-repo/actions/runs/1/job/7']], ['test_name' => 'BarTest > it works']]]),
        ],
        'started by a flaky test: [`FooTest > it works`](https://github.com/org/test-repo/actions/runs/1)',
    ],
    'ci failure' => [
        [
            'source' => 'ci-failure',
            'external_id' => 'ci-failure:abc',
            'external_url' => 'https://github.com/org/test-repo/actions/runs/1/job/7',
            'result_summary' => "Pinned the lockfile.\n\nCI-FAILURE-OUTCOME: fixed",
            'context' => json_encode(['job_name' => 'Security Audit', 'failures' => [['branch' => 'feature/a', 'job_url' => 'https://github.com/org/test-repo/actions/runs/1/job/7']]]),
        ],
        'started by a failing CI job: [`Security Audit`](https://github.com/org/test-repo/actions/runs/1/job/7)',
    ],
]);

test('PR body for a ci-failure task leaves out the outcome line', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/test-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create(['slug' => 'org/test-repo', 'path' => '/home/yak/repos/test-repo']);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/test-repo',
        'branch_name' => 'yak/FIX-OUTCOME',
        'source' => 'ci-failure',
        'result_summary' => "Pinned the lockfile.\n\nCI-FAILURE-OUTCOME: fixed",
        'context' => json_encode(['job_name' => 'Security Audit', 'failures' => []]),
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), '/pulls')
        && str_contains($request['body'], 'Pinned the lockfile.')
        && ! str_contains($request['body'], 'CI-FAILURE-OUTCOME'));
});

test('PR body splits the agent summary into its description and a collapsed change list', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $agentSummary = "## Summary\n\nAdded a foo.\n\n## Changes\n\n- **foo** — did the thing";

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-FORMAT',
        'source' => 'manual',
        'description' => 'Test format',
        'result_summary' => $agentSummary,
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return str_contains($body, "<!-- yak:description -->\nAdded a foo.\n<!-- /yak:description -->")
            && str_contains($body, "<!-- yak:changes -->\n<details><summary>Changes in detail</summary>\n\n- **foo** — did the thing\n\n</details>")
            && ! str_contains($body, '## Summary')
            && ! str_contains($body, '## Yak Automated PR');
    });
});

/** A task whose turns ended with these texts, oldest first; the pull request opens for the last one. */
function taskAfterTurns(string ...$answers): YakTask
{
    $thread = Thread::factory()->create(['repo' => 'org/my-repo']);

    foreach ($answers as $position => $answer) {
        $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'thread_id' => $thread->id, 'branch_name' => 'yak/tooltip', 'result_summary' => $answer]);
        TaskRun::factory()->create([
            'yak_task_id' => $task->id,
            'thread_id' => $thread->id,
            'turn_state' => TurnState::Completed,
            'finished_at' => now()->subMinutes(count($answers) - $position),
            'last_result_event' => ['type' => 'result', 'result' => $answer],
        ]);
    }

    return $task;
}

test('PR text comes from the turn that reported the work, not from a later answer', function (string $report) {
    config()->set('yak.pr_title_writer.enabled', true);
    PullRequestTitleWriter::fake(['Add a tooltip to the thread list']);
    fakePrOpening();

    app()->call([new CreatePullRequestJob(taskAfterTurns("## Summary\n\nAn older report.", $report, 'Yes, Jane, I built it. It is not live yet.')), 'handle']);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/repos/org/my-repo/pulls')
        && str_contains($request['body'], 'Added a tooltip to the thread list.')
        && str_contains($request['body'], 'One tooltip per row')
        && ! str_contains($request['body'], 'An older report.')
        && ! str_contains($request['body'], 'clarification')
        && ! str_contains($request['body'], 'Yes, Jane'));
    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => $prompt->contains('Added a tooltip to the thread list.') && ! $prompt->contains('Yes, Jane'));
})->with([
    'the report of a first turn' => ["## Summary\n\nAdded a tooltip to the thread list.\n\n## What to check\n\n- One tooltip per row"],
    'a report that ended with a question' => ["## Summary\n\nAdded a tooltip to the thread list.\n\n## What to check\n\n- One tooltip per row\n\n```clarification\n{\"questions\": [{\"question\": \"Which colour?\"}]}\n```"],
    'the description a follow-up wrote' => ["## What changed in this run\n\n- Renamed it\n\n## PR description\n\n## Summary\n\nAdded a tooltip to the thread list.\n\n## What to check\n\n- One tooltip per row"],
]);

test('PR text keeps the answer when no turn reported the work since the last pull request', function () {
    fakePrOpening();
    $task = taskAfterTurns("## Summary\n\nThe work of the merged pull request.", 'Renamed the button.');
    YakTask::query()->where('thread_id', $task->thread_id)->oldest('id')->first()->update(['pr_opened_at' => now()->subSeconds(90)]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/repos/org/my-repo/pulls')
        && str_contains($request['body'], 'Renamed the button.')
        && ! str_contains($request['body'], 'merged pull request'));
});

test('PR text leaves out what a follow-up wrote for the pull request that was merged', function (?string $newReport, string $expected) {
    fakePrOpening();
    $followUp = "## What changed in this run\n\n- Renamed it\n\n## PR description\n\n## Summary\n\nThe work of the merged pull request.";
    $task = taskAfterTurns("## Summary\n\nThe first report.", $followUp, ...array_filter([$newReport]), ...['Renamed the button.']);
    $runs = TaskRun::query()->where('thread_id', $task->thread_id)->orderBy('id')->get();
    $url = 'https://github.com/org/my-repo/pull/7';
    $row = ThreadRepository::factory()->create(['thread_id' => $task->thread_id, 'repo' => 'org/my-repo', 'role' => 'primary', 'branch' => 'yak/tooltip', 'pull_request_url' => $url, 'pull_request_number' => 7, 'pull_request_state' => 'open', 'pull_request_head_sha' => 'aaa', 'last_pushed_sha' => 'aaa']);
    YakTask::query()->whereKey($runs[0]->yak_task_id)->update(['pr_opened_at' => $runs[0]->finished_at->addSeconds(10), 'pr_url' => $url]);

    // The pull request is merged after the follow-up, and the next push leaves it.
    app(ThreadPullRequestSync::class)->recordOutcome($row, merged: true, at: $runs[1]->finished_at->addSeconds(10));
    $row->refresh()->recordPush($row->thread, 'bbb');

    app()->call([new CreatePullRequestJob($task->refresh()), 'handle']);

    expect($row->refresh()->previous_pull_request_ended_at?->equalTo($runs[1]->finished_at->addSeconds(10)))->toBeTrue();
    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/repos/org/my-repo/pulls')
        && str_contains($request['body'], $expected)
        && ! str_contains($request['body'], 'merged pull request'));
})->with([
    'no report since' => [null, 'Renamed the button.'],
    'a report since' => ["## Summary\n\nThe work after the merge.", 'The work after the merge.'],
]);

test('PR text leaves out a turn that worked on the pull request of another repository', function () {
    fakePrOpening();
    $task = taskAfterTurns("## Summary\n\nAdded a tooltip.", "## Summary\n\nFixed the checks of the other repository.", 'Yes, I built it.');
    TaskRun::query()->where('thread_id', $task->thread_id)->orderBy('id')->skip(1)->first()->update(['kind' => TaskRunKind::RepositoryEvent]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/repos/org/my-repo/pulls')
        && str_contains($request['body'], 'Added a tooltip.')
        && ! str_contains($request['body'], 'other repository'));
});

test('PR body omits the Files changed section and Yak warning footer', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-TRIM',
        'source' => 'manual',
        'description' => 'Test trim',
        'result_summary' => '## Summary\n\nDid a thing.',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return ! str_contains($body, '### Files changed')
            && ! str_contains($body, 'generated by Yak')
            && ! str_contains($body, 'Review before merging');
    });
});

/*
|--------------------------------------------------------------------------
| PR Body — Signed URLs for Screenshots and Videos
|--------------------------------------------------------------------------
*/

test('the pull request address is saved before the labels are added', function () {
    $task = null;
    $addressWhenLabelled = null;

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 1, 'html_url' => 'https://github.com/org/my-repo/pull/1']),
        'api.github.com/repos/*/issues/*/labels' => function () use (&$task, &$addressWhenLabelled) {
            $addressWhenLabelled = $task->fresh()->pr_url;

            return Http::response(['ok' => true]);
        },
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['git diff --name-only *' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/ORDER', 'source' => 'manual', 'attempts' => 1]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    expect($addressWhenLabelled)->toBe('https://github.com/org/my-repo/pull/1')
        ->and($task->fresh()->pr_opened_at)->not->toBeNull();
});

test('PR body includes permanent screenshot URLs', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-SCREENSHOT',
        'source' => 'manual',
        'description' => 'Test screenshots',
        'attempts' => 1,
    ]);

    Artifact::factory()->screenshot()->create([
        'yak_task_id' => $task->id,
        'filename' => 'before.png',
    ]);

    Artifact::factory()->screenshot()->create([
        'yak_task_id' => $task->id,
        'filename' => 'after.png',
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return str_contains($body, '<!-- yak:screenshots -->')
            && ! str_contains($body, '### Screenshots')
            && ! str_contains($body, '<details><summary>1 more screenshot</summary>')
            && substr_count($body, '&emsp;<img src=') === 1
            && substr_count($body, '/artifacts/public/') === 2
            && ! str_contains($body, 'signature=');
    });
});

test('PR body prefers the rendered walkthrough over raw webm when both exist', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-CUT',
        'source' => 'manual',
        'description' => 'Prefer the cut',
        'attempts' => 1,
    ]);

    Artifact::factory()->video()->create([
        'yak_task_id' => $task->id,
        'filename' => 'walkthrough.webm',
    ]);

    Artifact::factory()->videoCut()->create([
        'yak_task_id' => $task->id,
        'filename' => 'reviewer-cut.mp4',
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return str_contains($body, '<!-- yak:walkthrough -->')
            && str_contains($body, '[Watch the walkthrough (0:00)](')
            && ! str_contains($body, '### Video walkthrough')
            && ! str_contains($body, 'reviewer-cut.mp4')
            && ! str_contains($body, 'walkthrough.webm');
    });
});

test('PR body shows the rendering placeholder when no rendered walkthrough exists', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-NOCUT',
        'source' => 'manual',
        'description' => 'Fall back to raw webm',
        'attempts' => 1,
    ]);

    // Only a raw video, no reviewer cut: the raw webm was never useful to
    // a reviewer, so the section opens as a placeholder the render replaces.
    Artifact::factory()->video()->create([
        'yak_task_id' => $task->id,
        'filename' => 'walkthrough.webm',
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return str_contains($body, WalkthroughPrSection::MARKER_START)
            && str_contains($body, '_The walkthrough is rendering and will appear here._')
            && ! str_contains($body, 'walkthrough.webm');
    });
});

test('PR body leaves the walkthrough block empty when nothing was captured', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    // A backend-only change: the run skipped visual capture, so no render
    // is dispatched and a placeholder would never be replaced.
    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-BACKEND',
        'source' => 'manual',
        'description' => 'Fix a multiplier',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return str_contains($body, WalkthroughPrSection::unavailable())
            && ! str_contains($body, '### Video walkthrough')
            && ! str_contains($body, 'is rendering');
    });
});

test('PR body keeps the rendering placeholder when a v3 capture is waiting on its render', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-V3',
        'source' => 'manual',
        'description' => 'Restyle the dashboard',
        'attempts' => 1,
    ]);

    Artifact::factory()->create([
        'yak_task_id' => $task->id,
        'type' => 'script',
        'role' => 'script',
        'filename' => 'script.json',
        'disk_path' => 'script.json',
    ]);

    Artifact::factory()->create([
        'yak_task_id' => $task->id,
        'type' => 'manifest',
        'role' => 'manifest',
        'filename' => 'manifest.json',
        'disk_path' => 'manifest.json',
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        return str_contains($request['body'], '_The walkthrough is rendering and will appear here._');
    });
});

test('PR body links the walkthrough to the walkthrough player page, not a signed file', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/my-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-VIDEO',
        'source' => 'manual',
        'description' => 'Test video',
        'attempts' => 1,
    ]);

    Artifact::factory()->videoCut()->create([
        'yak_task_id' => $task->id,
        'filename' => 'walkthrough.mp4',
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/pulls')) {
            return false;
        }

        $body = $request['body'];

        return str_contains($body, WalkthroughPrSection::MARKER_START)
            && str_contains($body, '[Watch the walkthrough (0:00)](')
            && ! str_contains($body, '### Video walkthrough')
            && ! str_contains($body, 'signature=');
    });
});

/*
|--------------------------------------------------------------------------
| Labels
|--------------------------------------------------------------------------
*/

test('applies yak label to every PR', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 5,
            'html_url' => 'https://github.com/org/my-repo/pull/5',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-LABEL',
        'source' => 'manual',
        'description' => 'Test labels',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/issues/5/labels')
            && in_array('yak', $request['labels']);
    });
});

test('applies yak-large-change label when LOC exceeds threshold', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 7,
            'html_url' => 'https://github.com/org/my-repo/pull/7',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-LARGE',
        'source' => 'manual',
        'description' => 'Large change',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task, isLargeChange: true);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/issues/7/labels')
            && in_array('yak', $request['labels'])
            && in_array('yak-large-change', $request['labels']);
    });
});

test('does not apply yak-large-change label for small changes', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 8,
            'html_url' => 'https://github.com/org/my-repo/pull/8',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    Process::fake([
        'git diff --name-only *' => Process::result(''),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'path' => '/home/yak/repos/my-repo',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/FIX-SMALL',
        'source' => 'manual',
        'description' => 'Small change',
        'attempts' => 1,
    ]);

    $job = new CreatePullRequestJob($task, isLargeChange: false);
    app()->call([$job, 'handle']);

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/issues/8/labels')
            && in_array('yak', $request['labels'])
            && ! in_array('yak-large-change', $request['labels']);
    });
});

/*
|--------------------------------------------------------------------------
| Job Queue Configuration
|--------------------------------------------------------------------------
*/

test('assigns the responsible user with a GitHub login to the new PR', function () {
    fakePrOpening();
    Http::fake([
        'api.github.com/repos/*/assignees/*' => Http::response('', 204),
        'api.github.com/repos/*/issues/*/assignees' => Http::response([], 201),
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/ASSIGN',
        'source' => 'manual',
        'attempts' => 1,
        'responsible_user_id' => User::factory()->create(['github_login' => 'alice'])->id,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/issues/1/assignees') && $request['assignees'] === ['alice']);
});

test('sends no assignee request when the responsible user has no GitHub login', function () {
    fakePrOpening();

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/NOASSIGN',
        'source' => 'manual',
        'attempts' => 1,
        'responsible_user_id' => User::factory()->create(['github_login' => null])->id,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/assignees'));
    expect($task->fresh()->pr_number)->toBe(1);
});

test('assigns the author when the task has no responsible user', function () {
    fakePrOpening();
    Http::fake([
        'api.github.com/repos/*/assignees/*' => Http::response('', 204),
        'api.github.com/repos/*/issues/*/assignees' => Http::response([], 201),
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/AUTHOR',
        'source' => 'manual',
        'attempts' => 1,
        'responsible_user_id' => null,
        'author_user_id' => User::factory()->create(['github_login' => 'bob'])->id,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/issues/1/assignees') && $request['assignees'] === ['bob']);
});

test('assigns the responsible user on the co-owner-approved path', function () {
    fakePrOpening();
    Http::fake([
        'api.github.com/repos/*/assignees/*' => Http::response('', 204),
        'api.github.com/repos/*/issues/*/assignees' => Http::response([], 201),
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/APPROVED',
        'source' => 'manual',
        'attempts' => 1,
        'responsible_user_id' => User::factory()->create(['github_login' => 'alice'])->id,
    ]);
    $approved = CoOwnerRequest::factory()->create([
        'task_id' => $task->id,
        'root_task_id' => $task->id,
        'status' => CoOwnerRequestStatus::Approved,
    ]);

    app()->call([new CreatePullRequestJob($task, approvedRequest: $approved), 'handle']);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/issues/1/assignees') && $request['assignees'] === ['alice']);
});

test('a refused assignee is logged and the job still saves the PR', function () {
    fakePrOpening();
    Http::fake(['api.github.com/repos/*/assignees/*' => Http::response(['message' => 'Not Found'], 404)]);
    $logger = Mockery::spy();
    Log::shouldReceive('channel')->with('yak')->andReturn($logger);
    Log::shouldReceive('error');

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/REFUSED',
        'source' => 'manual',
        'attempts' => 1,
        'responsible_user_id' => User::factory()->create(['github_login' => 'alice'])->id,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    $logger->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context['task_id'] === $task->id && $context['login'] === 'alice')->once();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/issues/1/assignees'));
    expect($task->fresh())->pr_number->toBe(1)->pr_url->toBe('https://github.com/org/my-repo/pull/1');
});

test('an exception from the assignee call does not fail the job', function () {
    fakePrOpening();
    Http::fake(['api.github.com/repos/*/assignees/*' => fn () => throw new ConnectionException('boom')]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/BOOM',
        'source' => 'manual',
        'attempts' => 1,
        'responsible_user_id' => User::factory()->create(['github_login' => 'alice'])->id,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    expect($task->fresh())->pr_number->toBe(1)->pr_url->toBe('https://github.com/org/my-repo/pull/1');
});

test('CreatePullRequestJob dispatches to default queue', function () {
    $task = YakTask::factory()->awaitingCi()->make();
    $job = new CreatePullRequestJob($task);

    expect($job->queue)->toBe('default');
});

/*
|--------------------------------------------------------------------------
| GitHub App JWT Auth
|--------------------------------------------------------------------------
*/

test('GitHubAppService generates valid JWT structure', function () {
    $service = new GitHubAppService;
    $jwt = $service->generateJwt();

    $parts = explode('.', $jwt);
    expect($parts)->toHaveCount(3);

    $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
    expect($header['alg'])->toBe('RS256')
        ->and($header['typ'])->toBe('JWT');

    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    expect($payload['iss'])->toBe('12345')
        ->and($payload)->toHaveKeys(['iat', 'exp', 'iss']);
});

/*
|--------------------------------------------------------------------------
| CI System Detection
|--------------------------------------------------------------------------
*/

test('detectCiSystem returns drone when .drone.yml is present', function () {
    GitHubInstallationToken::factory()->create([
        'installation_id' => 99999,
        'token' => 'ghs_test',
        'expires_at' => now()->addHour(),
    ]);

    Http::fake([
        'api.github.com/repos/org/my-repo/contents/.drone.yml' => Http::response(['name' => '.drone.yml']),
    ]);

    $service = new GitHubAppService;
    expect($service->detectCiSystem(99999, 'org/my-repo'))->toBe('drone');
});

test('detectCiSystem returns github_actions when .github/workflows has files', function () {
    GitHubInstallationToken::factory()->create([
        'installation_id' => 99999,
        'token' => 'ghs_test',
        'expires_at' => now()->addHour(),
    ]);

    Http::fake([
        'api.github.com/repos/org/my-repo/contents/.drone.yml' => Http::response('', 404),
        'api.github.com/repos/org/my-repo/contents/.github/workflows' => Http::response([
            ['name' => 'ci.yml', 'type' => 'file'],
        ]),
    ]);

    $service = new GitHubAppService;
    expect($service->detectCiSystem(99999, 'org/my-repo'))->toBe('github_actions');
});

test('detectCiSystem returns none when no CI config is committed', function () {
    GitHubInstallationToken::factory()->create([
        'installation_id' => 99999,
        'token' => 'ghs_test',
        'expires_at' => now()->addHour(),
    ]);

    Http::fake([
        'api.github.com/repos/org/my-repo/contents/.drone.yml' => Http::response('', 404),
        'api.github.com/repos/org/my-repo/contents/.github/workflows' => Http::response('', 404),
    ]);

    $service = new GitHubAppService;
    expect($service->detectCiSystem(99999, 'org/my-repo'))->toBe('none');
});

test('PR body names who started the task and who is responsible', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/test-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['git diff --name-only *' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/test-repo', 'path' => '/home/yak/repos/test-repo']);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/test-repo',
        'branch_name' => 'yak/FIX-OWNERS',
        'source' => 'manual',
        'author_name' => 'Jane Doe',
        'responsible_name' => 'John Smith',
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/pulls')
        && str_contains($request['body'], 'started by **Jane Doe**')
        && str_contains($request['body'], ' **John Smith** is responsible.'));
});

test('PR body leaves out ownership lines that are unknown', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'ghs_test',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response([
            'number' => 1,
            'html_url' => 'https://github.com/org/test-repo/pull/1',
        ]),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['git diff --name-only *' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/test-repo', 'path' => '/home/yak/repos/test-repo']);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/test-repo',
        'branch_name' => 'yak/FIX-NOOWNER',
        'source' => 'sentry',
        'author_name' => null,
        'responsible_name' => '  ',
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/pulls')
        && ! str_contains($request['body'], 'is responsible')
        && ! str_contains($request['body'], 'started by **'));
});

function pullRequestBodyForThread(Thread $thread): string
{
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 1, 'html_url' => 'https://github.com/org/test-repo/pull/1']),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['git diff --name-only *' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/test-repo', 'path' => '/home/yak/repos/test-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/test-repo', 'branch_name' => 'yak/FIX-BODY', 'thread_id' => $thread->id]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    $body = null;
    Http::assertSent(function ($request) use (&$body): bool {
        if ($request->method() === 'POST' && str_contains($request->url(), '/pulls')) {
            $body = $request['body'];
        }

        return true;
    });

    return (string) $body;
}

test('PR body keeps the title of a team thread out too', function () {
    $thread = Thread::factory()->create(['title' => 'Fix the login page']);

    expect(pullRequestBodyForThread($thread))->toContain('**[Yak thread](' . route('threads.show', $thread) . ')**')
        ->not->toContain('Fix the login page');
});

test('PR body keeps the title of a private thread out', function () {
    $thread = Thread::factory()->private()->create(['title' => 'Quarterly layoff plan', 'publish_acknowledged_at' => now()]);
    $body = pullRequestBodyForThread($thread);

    expect($body)->toContain('**[Yak thread](' . route('threads.show', $thread) . ')**')
        ->not->toContain('Quarterly layoff plan');
});

test('PR body keeps the title of a sub-thread of a private thread out', function () {
    $root = Thread::factory()->private()->create(['title' => 'Quarterly layoff plan', 'publish_acknowledged_at' => now()]);
    $child = Thread::factory()->create(['title' => 'Secret child', 'parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);

    expect(pullRequestBodyForThread($child))->not->toContain('Secret child');
});

test('PR body never repeats mentions and issue references from a thread title', function () {
    $thread = Thread::factory()->create(['title' => 'Ask @octocat about #12']);
    $body = pullRequestBodyForThread($thread);

    expect($body)->not->toContain('octocat')->not->toContain('#12');
});

/*
|--------------------------------------------------------------------------
| Comment on an existing PR after a follow-up
|--------------------------------------------------------------------------
*/

function runFollowUpOnExistingPr(array $attributes): string
{
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'head' => ['ref' => 'yak/ASK']]]),
        'api.github.com/repos/*/issues/7/comments' => Http::response(['id' => 1], 201),
        'api.github.com/repos/*/pulls/7' => Http::response(['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'body' => '', 'head' => ['ref' => 'yak/ASK']]),
        'api.github.com/repos/*' => Http::response([]),
    ]);
    Process::fake();
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);

    $task = YakTask::factory()->awaitingCi()->create($attributes + [
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/ASK',
        'source' => 'github',
        'attempts' => 1,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    $comments = Http::recorded(fn ($request) => str_ends_with($request->url(), '/issues/7/comments'));
    expect($comments)->toHaveCount(1);

    return $comments->first()[0]['body'];
}

test('a follow-up that only answered posts the answer without a pushed-changes heading', function () {
    $body = runFollowUpOnExistingPr(['pushed_nothing' => true, 'result_summary' => 'The timeout is set in config/api.php.']);

    expect($body)->toBe('The timeout is set in config/api.php.');
});

test('a follow-up that only answered with no text says it made no changes', function () {
    $body = runFollowUpOnExistingPr(['pushed_nothing' => true, 'result_summary' => null]);

    expect($body)->toBe('Done. I made no changes.');
});

test('a follow-up that pushed keeps the pushed-changes heading', function () {
    $body = runFollowUpOnExistingPr(['pushed_nothing' => false, 'result_summary' => 'Raised the timeout.']);

    expect($body)->toBe("Yak pushed changes addressing your feedback:\n\nRaised the timeout.");
});

test('a follow-up that pushed without a summary posts no comment', function (?string $summary) {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'head' => ['ref' => 'yak/ASK']]]),
        'api.github.com/repos/*/issues/7/comments' => Http::response(['id' => 1], 201),
        'api.github.com/repos/*/pulls/7' => Http::response(['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'body' => '', 'head' => ['ref' => 'yak/ASK']]),
        'api.github.com/repos/*' => Http::response([]),
    ]);
    Process::fake();
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);

    $task = YakTask::factory()->awaitingCi()->create([
        'pushed_nothing' => false,
        'result_summary' => $summary,
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/ASK',
        'source' => 'github',
        'attempts' => 1,
    ]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/issues/7/comments')))->toHaveCount(0);
})->with([
    'no summary' => [null],
    'blank summary' => ["  \n"],
]);

/** Runs the job for a task started by `$starter`, with the given answer for the pulls POST. */
function openTaskPullRequestAs(User $starter, mixed $pullsAnswer): YakTask
{
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    Http::fake([
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => $pullsAnswer,
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/issues/*/assignees' => Http::response(['ok' => true], 201),
        'api.github.com/repos/*/assignees/*' => Http::response('', 204),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['git diff --name-only *' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/FIX-1', 'started_by_user_id' => $starter->id, 'thread_id' => null]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    return $task->refresh();
}

function taskPullsPostTokens(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/pulls'))
        ->map(fn (array $pair): string => $pair[0]->header('Authorization')[0])
        ->values()->all();
}

test("opens the task's pull request with its starter's token", function () {
    $starter = User::factory()->withGitHub(1, 'alice')->create(['github_access_token' => 'ghu_alice', 'github_access_token_expires_at' => now()->addHour()]);

    $task = openTaskPullRequestAs($starter, Http::response(['number' => 5, 'html_url' => 'https://github.com/org/my-repo/pull/5'], 201));

    expect($task->pr_number)->toBe(5)->and(taskPullsPostTokens())->toBe(['Bearer ghu_alice']);
});

test("falls back to the bot when GitHub refuses the starter's token", function () {
    $starter = User::factory()->withGitHub(1, 'alice')->create(['github_access_token' => 'ghu_alice', 'github_access_token_expires_at' => now()->addHour()]);
    $answers = Http::sequence()->push(['message' => 'Resource not accessible'], 403)->push(['number' => 5, 'html_url' => 'https://github.com/org/my-repo/pull/5'], 201);

    $task = openTaskPullRequestAs($starter, $answers);

    expect($task->pr_number)->toBe(5)->and(taskPullsPostTokens())->toBe(['Bearer ghu_alice', 'Bearer ghs_test']);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/issues/5/assignees') && $request['assignees'] === ['alice']);
});

test("opens a co-owner-approved pull request with its starter's token", function () {
    $starter = User::factory()->withGitHub(1, 'alice')->create(['github_access_token' => 'ghu_alice', 'github_access_token_expires_at' => now()->addHour()]);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    Http::fake([
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 5, 'html_url' => 'https://github.com/org/my-repo/pull/5'], 201),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['git diff --name-only *' => Process::result('')]);
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/APPROVED', 'started_by_user_id' => $starter->id, 'thread_id' => null]);
    $approved = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved]);

    app()->call([new CreatePullRequestJob($task, approvedRequest: $approved), 'handle']);

    expect($task->refresh()->pr_number)->toBe(5)->and(taskPullsPostTokens())->toBe(['Bearer ghu_alice']);
});

test("keeps a person's linked pull request theirs when the job finds it by its branch", function () {
    Bus::fake();
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'org/my-repo', 'role' => 'primary']);
    app(ThreadPullRequestSync::class)->recordLinked($row, ['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'By hand']);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    Http::fake(['api.github.com/repos/*/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'By hand']])]);
    Repository::factory()->create(['slug' => 'org/my-repo', 'path' => '/home/yak/repos/my-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/linked', 'thread_id' => $thread->id]);

    try {
        app()->call([new CreatePullRequestJob($task), 'handle']);
    } catch (Throwable) {
        // Only the thread row matters here; the follow-up comment calls are not faked.
    }

    expect($row->refresh()->pull_request_opened_by_yak)->toBeFalse()
        ->and(YakPullRequests::isYaks('org/my-repo', 7, 'alice'))->toBeFalse();
});
