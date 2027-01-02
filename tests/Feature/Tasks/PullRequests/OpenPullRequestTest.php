<?php

use App\Ai\Agents\PullRequestTitleWriter;
use App\Channels\GitHub\YakPullRequests;
use App\Enums\CoOwnerRequestStatus;
use App\Exceptions\PullRequestHasNoChanges;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\CoOwnerRequest;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\PullRequestTitle;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(fn () => Queue::fake([RefreshPullRequestMergeabilityJob::class, SyncPullRequestDescriptionJob::class]));

test('opens the pull request on the default branch, saves it before labelling and queues the description sync', function () {
    $task = null;
    $addressWhenLabelled = null;
    tasksG1GitHub(['api.github.com/repos/*/issues/5/labels' => function () use (&$task, &$addressWhenLabelled) {
        $addressWhenLabelled = $task->fresh()->pr_url;

        return Http::response(['ok' => true]);
    }], ['default_branch' => 'develop']);
    $task = tasksG1Task();
    $row = ThreadRepository::query()->where('thread_id', $task->thread_id)->sole();

    $job = new CreatePullRequestJob($task);
    app()->call([$job, 'handle']);

    expect($job->queue)->toBe('default')
        ->and(tasksG1SentPull())->toMatchArray(['head' => 'yak/FIX-1', 'base' => 'develop', 'title' => 'Fix broken auth'])
        ->and($addressWhenLabelled)->toBe('https://github.com/org/my-repo/pull/5')
        ->and($task->fresh())->pr_url->toBe('https://github.com/org/my-repo/pull/5')->pr_number->toBe(5)
        ->and($task->fresh()->pr_opened_at->equalTo(now()))->toBeTrue()
        ->and($row->fresh())->pull_request_url->toBe('https://github.com/org/my-repo/pull/5')->pull_request_number->toBe(5)->pull_request_title->toBe('Fix broken auth')->pull_request_opened_by_yak->toBeTrue();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/issues/5/labels') && $request['labels'] === ['yak']);
    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'org/my-repo' && $job->prNumber === 5);
});

test('a large change also gets the large change label', function () {
    tasksG1GitHub();

    app()->call([new CreatePullRequestJob(tasksG1Task(), isLargeChange: true), 'handle']);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/issues/5/labels') && $request['labels'] === ['yak', 'yak-large-change']);
});

test('an approved pull request opens with the starter token, is labelled, assigned and sent to the approver for review', function () {
    tasksG1GitHub(['api.github.com/repos/*/pulls/5/requested_reviewers' => Http::response([], 201), 'api.github.com/repos/*/pulls/5' => Http::response([])]);
    $starter = User::factory()->withGitHub(1, 'alice')->create(['github_access_token' => 'ghu_alice', 'github_access_token_expires_at' => now()->addHour()]);
    $approver = User::factory()->create(['github_login' => 'carol']);
    $task = tasksG1Task(['started_by_user_id' => $starter->id, 'thread_id' => null, 'responsible_user_id' => $starter->id]);
    $approved = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $approver->id]);

    app()->call([new CreatePullRequestJob($task, approvedRequest: $approved), 'handle']);

    expect($task->fresh()->pr_number)->toBe(5);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/repos/org/my-repo/pulls') && $request->hasHeader('Authorization', 'Bearer ghu_alice'));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/issues/5/labels') && $request['labels'] === ['yak', 'yak-co-owned']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/issues/5/assignees') && $request['assignees'] === ['alice']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/pulls/5/requested_reviewers') && $request['reviewers'] === ['carol']);
    Queue::assertPushed(SyncPullRequestDescriptionJob::class);
});

test('an approval for a branch that has a pull request only labels it and asks the approver', function () {
    tasksG1GitHub([
        'api.github.com/repos/*/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'Fix', 'head' => ['ref' => 'yak/FIX-1']]]),
        'api.github.com/repos/*/pulls/7/requested_reviewers' => Http::response(['message' => 'nope'], 422),
    ]);
    $task = tasksG1Task();
    $approved = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => User::factory()->create(['github_login' => 'carol'])->id]);

    app()->call([new CreatePullRequestJob($task, approvedRequest: $approved), 'handle']);

    expect($task->fresh())->pr_number->toBe(7)->pr_url->toBe('https://github.com/org/my-repo/pull/7')
        ->and($task->fresh()->pr_opened_at)->not->toBeNull();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/issues/7/labels') && $request['labels'] === ['yak-co-owned']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/pulls/7/requested_reviewers'));
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && (str_ends_with($request->url(), '/pulls') || str_ends_with($request->url(), '/comments')));
});

test('the title says what was asked, with the setup prefix only for setup work', function (array $attributes, array $compare, string $title) {
    tasksG1GitHub(['api.github.com/repos/*/compare/*' => Http::response($compare, isset($compare['files']) ? 200 : 500)]);

    app()->call([new CreatePullRequestJob(tasksG1Task($attributes)), 'handle']);

    expect(tasksG1SentPull()['title'])->toBe($title);
})->with(function (): array {
    $code = ['files' => [['filename' => 'app/Widget.php']]];

    return [
        'research' => [['mode' => 'research'], $code, 'Fix broken auth'],
        'setup' => [['mode' => 'setup'], $code, 'Yak Setup: Fix broken auth'],
        'only .yak files' => [[], ['files' => [['filename' => '.yak/config.yml'], ['filename' => '.yak/setup.sh']]], 'Yak Setup: Fix broken auth'],
        'mixed files' => [[], ['files' => [['filename' => '.yak/config.yml'], ['filename' => 'app/A.php']]], 'Fix broken auth'],
        'files cannot be read' => [[], [], 'Fix broken auth'],
        '60 characters stay whole' => [['description' => str_repeat('a', 60)], $code, str_repeat('a', 60)],
        'a longer one is cut' => [['description' => str_repeat('a', 61)], $code, str_repeat('a', 57) . '...'],
        'the cut keeps whole characters' => [['description' => str_repeat('a', 56) . '• followed by more text'], $code, str_repeat('a', 56) . '•...'],
    ];
});

test('a public repository never gets the request as its title', function () {
    tasksG1GitHub(['api.github.com/repos/*/pulls/5' => Http::response([])], ['github_visibility' => 'public']);

    app()->call([new CreatePullRequestJob(tasksG1Task(['description' => 'Customer Acme cannot log in'])), 'handle']);

    expect(tasksG1SentPull()['title'])->toBe('Changes by Yak');
});

test('the title writer gives the title, and no usable answer falls back to the description', function (string $answer, string $title) {
    config()->set('yak.pr_title_writer.enabled', true);
    PullRequestTitleWriter::fake($answer === 'down' ? fn () => throw new RuntimeException('provider down') : [$answer]);
    tasksG1GitHub();

    app()->call([new CreatePullRequestJob(tasksG1Task(['result_summary' => 'Guarded the index.'])), 'handle']);

    expect(tasksG1SentPull()['title'])->toBe($title);
    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => $prompt->contains("Task request:\nFix broken auth\n\nWhat was done:\nGuarded the index."));
})->with([
    'quoted' => ['"Reject duplicate entries"', 'Reject duplicate entries'],
    'too long' => [str_repeat('b', 71), str_repeat('b', 67) . '...'],
    'at the limit' => [str_repeat('b', 70), str_repeat('b', 70)],
    'none' => ['none', 'Fix broken auth'],
    'two lines' => ["One\nTwo", 'Fix broken auth'],
    'blank' => ['  ', 'Fix broken auth'],
    'the provider is down' => ['down', 'Fix broken auth'],
]);

test('the title writer of a public repository sees only the report, and writes nothing without one', function () {
    config()->set('yak.pr_title_writer.enabled', true);
    PullRequestTitleWriter::fake(['Guard the index']);
    tasksG1GitHub(repository: ['github_visibility' => 'public']);

    expect((new PullRequestTitle)->generate(tasksG1Task(['description' => 'Customer Acme cannot log in', 'result_summary' => null])))->toBeNull();
    PullRequestTitleWriter::assertNeverPrompted();

    expect((new PullRequestTitle)->generate(tasksG1Task(['description' => 'Customer Acme cannot log in', 'result_summary' => 'Guarded the index.'])))->toBe('Guard the index');
    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => $prompt->contains("What was done:\nGuarded the index.") && ! $prompt->contains('Acme'));
});

test('no pull request opens for a branch that changes nothing', function () {
    tasksG1GitHub(['api.github.com/repos/*/compare/*' => Http::response(['files' => []])]);
    $task = tasksG1Task();

    expect(fn () => app()->call([new CreatePullRequestJob($task), 'handle']))->toThrow(PullRequestHasNoChanges::class);

    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    expect($task->fresh()->pr_url)->toBeNull();
});

test('a refused pull request fails the job and the thread says so', function () {
    tasksG1GitHub(['api.github.com/repos/*/pulls' => Http::response(['message' => 'Validation Failed', 'errors' => [['field' => 'head']]])]);
    $task = tasksG1Task();
    app(PullRequestOpening::class)->claim($task->thread);
    $job = new CreatePullRequestJob($task);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, "GitHub PR creation failed: the branch yak/FIX-1 is not on GitHub, so Yak's commits were never pushed");

    $job->failed(new RuntimeException('GitHub PR creation failed: boom'));

    expect($task->thread->fresh())->pull_request_opening_state->toBe('failed')->pull_request_opening_error->toContain('boom')
        ->and($task->fresh()->pr_url)->toBeNull();
});

test('a refused pull request names the reason GitHub gave', function (array $errors, string $message) {
    tasksG1GitHub(['api.github.com/repos/*/pulls' => Http::response(['message' => 'Validation Failed', 'errors' => $errors], 422)]);

    expect(fn () => app()->call([new CreatePullRequestJob(tasksG1Task()), 'handle']))->toThrow(new RuntimeException("GitHub PR creation failed: {$message}"));
})->with([
    'a message' => [[['resource' => 'PullRequest', 'code' => 'custom', 'message' => 'A pull request already exists for org:yak/FIX-1.']], 'Validation Failed: A pull request already exists for org:yak/FIX-1.'],
    'a field and a code' => [[['resource' => 'PullRequest', 'field' => 'base', 'code' => 'invalid']], 'Validation Failed: base invalid'],
    'plain text, twice' => [['One', 'Two'], 'Validation Failed: One; Two'],
    'no errors' => [[], 'Validation Failed'],
]);

test('the person who started the work gets the bot pull request when GitHub refuses their token', function () {
    $answers = Http::sequence()->push(['message' => 'Resource not accessible'], 403)->push(['number' => 5, 'html_url' => 'https://github.com/org/my-repo/pull/5'], 201);
    tasksG1GitHub(['api.github.com/repos/*/pulls' => $answers]);
    $starter = User::factory()->withGitHub(1, 'alice')->create(['github_access_token' => 'ghu_alice', 'github_access_token_expires_at' => now()->addHour()]);
    $task = tasksG1Task(['started_by_user_id' => $starter->id, 'thread_id' => null]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    $tokens = Http::recorded(fn ($request) => str_ends_with($request->url(), '/repos/org/my-repo/pulls'))->map(fn (array $pair) => $pair[0]->header('Authorization')[0])->all();

    expect($task->fresh()->pr_number)->toBe(5)->and(array_values($tokens))->toBe(['Bearer ghu_alice', 'Bearer ghs_test']);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/issues/5/assignees') && $request['assignees'] === ['alice']);
});

test('the responsible person, else the author, is assigned when they have a GitHub login', function (?string $responsible, ?string $author, ?string $assigned) {
    tasksG1GitHub();
    $person = fn (?string $login) => $login === null ? null : User::factory()->create(['github_login' => $login === 'unlinked' ? null : $login])->id;

    app()->call([new CreatePullRequestJob(tasksG1Task(['responsible_user_id' => $person($responsible), 'author_user_id' => $person($author)])), 'handle']);

    $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/issues/5/assignees'))->map(fn (array $pair) => $pair[0]['assignees'])->values()->all();
    expect($sent)->toBe($assigned === null ? [] : [[$assigned]]);
})->with([
    'responsible before author' => ['alice', 'bob', 'alice'],
    'author alone' => [null, 'bob', 'bob'],
    'no GitHub login' => ['unlinked', null, null],
]);

test('a refused or failing assignee leaves the pull request saved', function (Closure $answer, bool $isLogged) {
    tasksG1GitHub(['api.github.com/repos/*/assignees/*' => $answer()]);
    $logger = Mockery::spy();
    Log::shouldReceive('channel')->with('yak')->andReturn($logger);
    Log::shouldReceive('error');
    $task = tasksG1Task(['responsible_user_id' => User::factory()->create(['github_login' => 'alice'])->id]);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    expect($task->fresh())->pr_number->toBe(5);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/issues/5/assignees'));
    if ($isLogged) {
        $logger->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context['task_id'] === $task->id && $context['login'] === 'alice')->once();
    }
})->with([
    'refused' => [fn () => Http::response(['message' => 'Not Found'], 404), true],
    'the call throws' => [fn () => fn () => throw new ConnectionException('boom'), false],
]);

test("a person's linked pull request stays theirs when the job finds it by its branch", function () {
    Bus::fake();
    tasksG1GitHub([
        'api.github.com/repos/*/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'By hand']]),
        'api.github.com/repos/*/issues/7/comments' => Http::response(['id' => 1], 201),
        'api.github.com/repos/*' => Http::response([]),
    ]);
    $task = tasksG1Task();
    $row = ThreadRepository::query()->where('thread_id', $task->thread_id)->sole();
    app(ThreadPullRequestSync::class)->recordLinked($row, ['number' => 7, 'html_url' => 'https://github.com/org/my-repo/pull/7', 'title' => 'By hand']);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    expect($row->refresh()->pull_request_opened_by_yak)->toBeFalse()
        ->and(YakPullRequests::isYaks('org/my-repo', 7, 'alice'))->toBeFalse();
});

test('an approval without a known approver asks nobody for a review', function () {
    tasksG1GitHub(['api.github.com/repos/*/pulls/5' => Http::response([])]);
    $task = tasksG1Task();
    $approved = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => null]);

    app()->call([new CreatePullRequestJob($task, approvedRequest: $approved), 'handle']);

    expect($task->fresh()->pr_number)->toBe(5);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/requested_reviewers'));
});
