<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\Slack\UserLookup;
use App\Console\Commands\CheckArmedMergesCommand;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\DataTransferObjects\YakToolCall;
use App\Enums\ToolSource;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Http\Controllers\Threads\PullRequests\ArmedMergeController;
use App\Http\Resources\ReviewStatusData;
use App\Jobs\ProcessWebhookJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\MergePullRequest;
use App\Models\ArmedMerge;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../Support/RecapHelpers.php';

/** @return array{user: User, thread: Thread, row: ThreadRepository} */
function armedMergeWorld(array $row = []): array
{
    $person = User::factory()->withGitHub()->create(['name' => 'Mathias', 'github_access_token' => 'gho_person', 'github_access_token_expires_at' => null]);
    $thread = Thread::factory()->create(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id]);
    $pullRequest = ThreadRepository::factory()->for($thread)->withPullRequest(598)->create([
        'repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def', 'pull_request_mergeable_state' => 'blocked', 'ci_status' => 'running', 'merge_position' => 1, ...$row,
    ]);
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);

    return ['user' => $person, 'thread' => $thread, 'row' => $pullRequest];
}

/** GitHub's GraphQL answer for #598, with checks and the latest comments and reviews. */
function armedMergePullRequest(array $overrides = [], array $checks = [], array $comments = [], array $reviews = []): array
{
    return ['data' => ['repository' => ['viewerPermission' => 'WRITE', 'pullRequest' => [
        'id' => 'PR_node598', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => 'abc123def', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => null, 'viewerCanMergeAsAdmin' => false,
        'baseRef' => ['branchProtectionRule' => null],
        'latestOpinionatedReviews' => ['nodes' => []],
        'comments' => ['nodes' => $comments],
        'reviews' => ['nodes' => $reviews],
        'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => $checks]]]]]],
        ...$overrides,
    ]]]];
}

function armedMergeCheck(string $name, string $status = 'COMPLETED', ?string $conclusion = 'SUCCESS', bool $isRequired = true): array
{
    return ['__typename' => 'CheckRun', 'name' => $name, 'status' => $status, 'conclusion' => $conclusion, 'detailsUrl' => 'https://ci.example/1', 'isRequired' => $isRequired];
}

function armIt(array $world, ?string $headSha = 'abc123def', string $source = 'menu'): ArmedMerge
{
    return app(ArmedMerges::class)->arm($world['thread'], $world['row'], $world['user'], $headSha, null, $source);
}

function runArmedCheck(ArmedMerge $armed): ArmedMerge
{
    app()->call([new CheckArmedMergeJob($armed->id), 'handle']);

    return $armed->refresh();
}

function isMergeCall(HttpRequest $request): bool
{
    return $request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/598/merge');
}

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([ThreadEventBroadcast::class]);
    Mail::fake();
    Queue::fake([CheckArmedMergeJob::class, RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class]);
});

it('arms from the menu without calling GitHub, posts the card and queues the first check', function () {
    $world = armedMergeWorld();

    $this->actingAs($world['user'])
        ->postJson(route('threads.pull-requests.armed-merge.store', ['thread' => $world['thread'], 'row' => $world['row']->id]), ['head_sha' => 'abc123def'])
        ->assertCreated()
        ->assertJsonPath('state', 'armed')
        ->assertJsonPath('methodLabel', 'Squash and merge')
        ->assertJsonPath('headSha', 'abc123def')
        ->assertJsonPath('armedBy.name', 'Mathias');

    $armed = ArmedMerge::query()->sole();
    expect($armed->method)->toBe('squash')->and($armed->source)->toBe('menu');
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $armed->id);
    expect(ThreadEvent::query()->where('thread_id', $world['thread']->id)->where('type', 'armed_merge')->sole()->payload['state'])->toBe('armed');
});

it('keeps the thread open after an armed merge when the person chose so, also after Yak addressed what stopped it', function () {
    [$thread, $priya] = recapWorld();
    $priya->forceFill(['github_id' => 7, 'github_login' => 'priya', 'github_access_token' => 'gho_priya'])->save();
    $row = ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->andReturn(new ThreadMessageResult('sent', 'uuid-1', null));
    $url = fn (string $name): string => route("threads.pull-requests.armed-merge.{$name}", ['thread' => $thread, 'row' => $row->id]);

    $this->actingAs($priya)->postJson($url('store'), ['head_sha' => 'abc123def', 'keep_open' => true])->assertCreated()->assertJsonPath('keepsOpen', true);
    app(ArmedMerges::class)->move(ArmedMerge::query()->sole(), 'paused', 'comment', ['author' => 'sam'], notify: false);
    $this->actingAs($priya)->postJson($url('address'))->assertCreated()->assertJsonPath('keepsOpen', true);

    $armed = ArmedMerge::query()->open()->sole();
    app(ArmedMerges::class)->pin($armed, 'abc123def');
    Http::fake([
        'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')])),
        'api.github.com/repos/acme/api/pulls/598/merge' => Http::response(['merged' => true]),
    ]);

    expect(runArmedCheck($armed)->state)->toBe('merged')
        ->and($row->refresh()->merge_keeps_open)->toBeTrue()
        ->and($thread->refresh()->isOpen())->toBeTrue();
});

it('refuses to arm for a person without a GitHub token, or one who cannot drive the thread', function () {
    $world = armedMergeWorld();
    $url = route('threads.pull-requests.armed-merge.store', ['thread' => $world['thread'], 'row' => $world['row']->id]);
    $world['user']->forceFill(['github_access_token' => null])->save();

    $this->actingAs($world['user'])->postJson($url, ['head_sha' => 'abc123def'])->assertStatus(422);
    $world['thread']->forceFill(['visibility' => 'private'])->save();
    $this->actingAs(User::factory()->create(['github_access_token' => 'gho_other']))->postJson($url, ['head_sha' => 'abc123def'])->assertNotFound();

    expect(ArmedMerge::query()->count())->toBe(0);
});

it('merges the pinned commit as the person once the required checks pass', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake([
        'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')])),
        'api.github.com/repos/acme/api/pulls/598/merge' => Http::response(['merged' => true]),
    ]);

    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('merged')->and($armed->detail)->toMatchArray(['sha' => 'abc123def', 'branchDeleted' => true]);
    Http::assertSent(fn (HttpRequest $request): bool => isMergeCall($request) && $request['sha'] === 'abc123def' && $request['merge_method'] === 'squash' && $request->hasHeader('Authorization', 'Bearer gho_person'));
});

it('waits while a required check runs, and while any check runs on a base that requires none', function (array $checks) {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['mergeStateStatus' => 'UNSTABLE'], $checks))]);

    expect(runArmedCheck($armed)->state)->toBe('armed');
    Http::assertNotSent(isMergeCall(...));
})->with([
    'a required check runs' => [[armedMergeCheck('tests'), armedMergeCheck('build', 'IN_PROGRESS', null)]],
    'nothing is required and a check runs' => [[armedMergeCheck('tests', isRequired: false), armedMergeCheck('build', 'QUEUED', null, false)]],
]);

it('pauses, does not merge, and tells the person when a comment or review comes in after the merge was armed', function (array $comments, array $reviews, string $reason, string $author) {
    $world = armedMergeWorld();
    $this->travelTo(now()->subMinutes(5));
    $armed = armIt($world);
    $this->travelBack();
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')], $comments, $reviews))]);

    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('paused')
        ->and($armed->reason)->toBe($reason)
        ->and($armed->detail)->toMatchArray(['author' => $author]);
    Http::assertNotSent(isMergeCall(...));
    Mail::assertSentCount(0); // A raw mail is not a mailable; the Slack test below covers delivery.
})->with([
    'a comment from someone' => [[['createdAt' => now()->toIso8601String(), 'url' => 'https://github.com/acme/api/pull/598#c1', 'bodyText' => 'Does this keep the bot refusal?', 'author' => ['login' => 'sam']]], [], 'comment', 'sam'],
    'a comment from Yak itself' => [[['createdAt' => now()->toIso8601String(), 'url' => null, 'bodyText' => 'Preview is ready', 'author' => ['login' => 'yak-bot']]], [], 'comment', 'yak-bot'],
    'an approving review' => [[], [['submittedAt' => now()->toIso8601String(), 'state' => 'APPROVED', 'url' => null, 'bodyText' => '', 'author' => ['login' => 'ana']]], 'review', 'ana'],
]);

it('ignores comments and reviews from before the merge was armed', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake([
        'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')], [['createdAt' => now()->subHour()->toIso8601String(), 'url' => null, 'bodyText' => 'old', 'author' => ['login' => 'sam']]], [['submittedAt' => null, 'state' => 'PENDING', 'url' => null, 'bodyText' => '', 'author' => ['login' => 'ana']]])),
        'api.github.com/repos/*' => Http::response(['merged' => true]),
    ]);

    expect(runArmedCheck($armed)->state)->toBe('merged');
});

it('pauses when new commits came in after the merge was armed', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests')]))]);

    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('paused')->and($armed->reason)->toBe('commit')->and($armed->detail)->toBe(['fromSha' => 'abc123def', 'toSha' => 'fff999000']);
    Http::assertNotSent(isMergeCall(...));
});

it('holds and asks first when a check fails, changes are requested or the branch conflicts', function (array $overrides, array $checks, string $reason) {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest($overrides, $checks))]);

    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('held')->and($armed->reason)->toBe($reason);
    Http::assertNotSent(isMergeCall(...));
})->with([
    'a failing check' => [['mergeStateStatus' => 'UNSTABLE'], [armedMergeCheck('tests', 'COMPLETED', 'FAILURE')], 'check_failed'],
    'changes requested' => [['mergeStateStatus' => 'BLOCKED', 'latestOpinionatedReviews' => ['nodes' => [['state' => 'CHANGES_REQUESTED', 'author' => ['login' => 'sam']]]]], [armedMergeCheck('tests')], 'changes_requested'],
    'conflicts' => [['mergeStateStatus' => 'DIRTY'], [armedMergeCheck('tests')], 'conflicts'],
]);

it('sends a stop to the person who armed it by Slack direct message', function (string $visibility) {
    $world = armedMergeWorld();
    $world['thread']->forceFill(['visibility' => $visibility])->save();
    $world['user']->forceFill(['direct_messages_enabled' => true])->save();
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    $lookup = Mockery::mock(UserLookup::class);
    $lookup->shouldReceive('slackUserIdFor')->andReturn('U123');
    app()->instance(UserLookup::class, $lookup);
    $armed = armIt($world);
    Http::fake([
        'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests', 'COMPLETED', 'FAILURE')])),
        'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);

    runArmedCheck($armed);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'chat.postMessage') && $request['channel'] === 'U123' && str_contains($request['text'], 'Holding the merge of #598: tests failed. Address it first?'));
})->with(['team', 'private']);

it('says in the email what stopped the merge of a private thread, unless it read a sensitive connection', function (bool $isSensitive) {
    $world = armedMergeWorld();
    $isSensitive && readsSensitiveConnection($world['thread']);
    $world['thread']->forceFill(['visibility' => 'private'])->save();
    $world['user']->forceFill(['direct_messages_enabled' => false])->save();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests', 'COMPLETED', 'FAILURE')]))]);
    Mail::shouldReceive('raw')->once()->withArgs(fn (string $text): bool => $isSensitive
        ? $text === 'A merge you asked Yak for needs you. ' . route('threads.show', $world['thread'])
        : str_contains($text, 'tests failed'));

    runArmedCheck($armed);
})->with(['private' => false, 'sensitive' => true]);

it('waits for the next push, pins to it, and ignores what was said before it', function () {
    $world = armedMergeWorld();
    $armed = armIt($world, null);
    expect($armed->waits_for_push_from)->toBe('abc123def');

    Http::fake(['api.github.com/graphql' => Http::sequence()
        ->push(armedMergePullRequest([], [armedMergeCheck('tests')]))
        ->push(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests', 'IN_PROGRESS', null)], [['createdAt' => now()->toIso8601String(), 'url' => null, 'bodyText' => 'Fixed it', 'author' => ['login' => 'sam']]]))]);

    expect(runArmedCheck($armed)->head_sha)->toBeNull();

    $this->travel(1)->minutes();
    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('armed')->and($armed->head_sha)->toBe('fff999000')->and($armed->waits_for_push_from)->toBeNull();
});

it('cancels when the pull request is closed or merged elsewhere, and gives up after a day', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['state' => 'MERGED']))]);

    expect(runArmedCheck($armed)->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'merged_elsewhere']);

    $expired = armIt($world);
    $expired->forceFill(['armed_at' => now()->subHours(CheckArmedMergeJob::EXPIRES_AFTER_HOURS + 1)])->save();

    expect(runArmedCheck($expired)->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'expired']);
});

it('keeps the thread open when somebody merges on GitHub before the armed merge that chose so', function (bool $isCheckedFirst, ?bool $keepsOpen, bool $isOpen) {
    $world = armedMergeWorld();
    $armed = app(ArmedMerges::class)->arm($world['thread'], $world['row'], $world['user'], 'abc123def', null, 'menu', keepsOpen: $keepsOpen);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['state' => 'MERGED']))]);

    if ($isCheckedFirst) {
        expect(runArmedCheck($armed)->reason)->toBe('merged_elsewhere')
            ->and($world['row']->refresh()->merged_by_user_id)->toBe($world['user']->id);
    }

    app(RecordPullRequestOutcome::class)->record($world['row']->pull_request_url, merged: true);

    expect($world['thread']->refresh()->isOpen())->toBe($isOpen);
})->with([
    'the webhook comes first' => [false, true, true],
    'the check comes first' => [true, true, true],
    'no choice' => [false, null, false],
]);

it('leaves the row to a person who merges in Yak while GitHub answers the check', function () {
    $world = armedMergeWorld();
    $other = User::factory()->create();
    $armed = app(ArmedMerges::class)->arm($world['thread'], $world['row'], $world['user'], 'abc123def', null, 'menu', keepsOpen: true);
    Http::fake(['api.github.com/graphql' => function () use ($world, $other) {
        ThreadRepository::query()->whereKey($world['row']->id)->update(['merged_by_user_id' => $other->id]);

        return Http::response(armedMergePullRequest(['state' => 'MERGED']));
    }]);

    expect(runArmedCheck($armed)->reason)->toBe('merged_elsewhere')
        ->and($world['row']->refresh()->merged_by_user_id)->toBe($other->id)
        ->and($world['row']->merge_keeps_open)->toBeNull();
});

it('ends a merge that waits for the person when its pull request ends, so its choice does not reach the next one', function (string $state) {
    $world = armedMergeWorld(['last_pushed_sha' => 'abc123def']);
    $row = $world['row'];
    $armed = app(ArmedMerges::class)->arm($world['thread'], $row, $world['user'], 'abc123def', null, 'menu', keepsOpen: false);
    app(ArmedMerges::class)->move($armed, $state, 'comment', notify: false);

    app(ThreadPullRequestSync::class)->recordOutcome($row, merged: true);
    expect($armed->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'merged_elsewhere'])
        ->and($row->refresh()->merge_keeps_open)->toBeFalse();

    // The next work goes to a pull request of its own on the same row.
    $row->recordPush($world['thread'], 'fff999000');
    $world['thread']->forceFill(['remaining_work' => 'the docs'])->save();
    $row->forceFill(['pull_request_url' => 'https://github.com/acme/api/pull/599', 'pull_request_number' => 599, 'pull_request_state' => 'open'])->save();
    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/api/pull/599', merged: true);

    expect($world['thread']->refresh()->isOpen())->toBeTrue();
})->with(['paused', 'held']);

it('looks at an armed merge at once when its pull request ends, and leaves the end of it to that check', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Queue::fake([CheckArmedMergeJob::class, RefreshSiblingBlocksJob::class]);

    app(ThreadPullRequestSync::class)->recordOutcome($world['row'], merged: true);

    expect($armed->refresh()->state)->toBe('armed');
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $armed->id);
});

it('cancels from the menu and re-arms with Merge anyway on the commit the person saw', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    $armed->forceFill(['state' => 'paused', 'reason' => 'commit', 'detail' => ['fromSha' => 'abc123def', 'toSha' => 'fff999000']])->save();
    $routes = ['thread' => $world['thread'], 'row' => $world['row']->id];

    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.armed-merge.store', $routes), ['head_sha' => 'fff999000'])->assertCreated()->assertJsonPath('headSha', 'fff999000');
    expect($armed->refresh()->only('state', 'reason'))->toBe(['state' => 'cancelled', 'reason' => 'replaced']);

    $this->actingAs($world['user'])->deleteJson(route('threads.pull-requests.armed-merge.destroy', $routes))->assertOk()->assertJsonPath('state', 'cancelled')->assertJsonPath('resolvedBy', 'Mathias');
    expect(ArmedMerge::query()->open()->count())->toBe(0);
});

it('asks Yak to address what stopped the merge and re-arms for the commit Yak pushes next', function () {
    [$thread, $priya] = recapWorld();
    $priya->forceFill(['github_id' => 7, 'github_login' => 'priya', 'github_access_token' => 'gho_priya'])->save();
    $row = ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    $armed = app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'thread');
    app(ArmedMerges::class)->move($armed, 'paused', 'comment', ['author' => 'sam', 'excerpt' => 'Keep the bot refusal', 'url' => 'https://github.com/acme/api/pull/598#c1'], notify: false);

    $sent = null;
    $sender = Mockery::mock(ThreadMessageSender::class);
    $sender->shouldReceive('send')->once()->andReturnUsing(function (Thread $to, User $as, ThreadMessageInput $input) use (&$sent): ThreadMessageResult {
        $sent = [$to->id, $as->id, $input->text];

        return new ThreadMessageResult('sent', 'uuid-1', null);
    });
    app()->instance(ThreadMessageSender::class, $sender);

    $this->actingAs($priya)
        ->postJson(route('threads.pull-requests.armed-merge.address', ['thread' => $thread, 'row' => $row->id]))
        ->assertCreated()
        ->assertJsonPath('waitsForPush', true)
        ->assertJsonPath('method', 'squash');

    expect($sent[0])->toBe($thread->id)
        ->and($sent[1])->toBe($priya->id)
        ->and($sent[2])->toStartWith('Address the comment sam left on #598 after I asked to merge it: "Keep the bot refusal" (https://github.com/acme/api/pull/598#c1).')
        ->and(ArmedMerge::query()->open()->sole()->waits_for_push_from)->toBe('abc123def');
});

it('queues a check of a waiting merge when GitHub reports a comment, review or check on its pull request', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Queue::fake([CheckArmedMergeJob::class]);
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    (new ChannelServiceProvider(app()))->boot();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    Queue::fake([CheckArmedMergeJob::class, ProcessWebhookJob::class]);
    $payload = ['action' => 'created', 'issue' => ['number' => 598, 'pull_request' => ['url' => 'x']], 'comment' => ['id' => 1, 'body' => 'hm', 'user' => ['login' => 'sam']], 'repository' => ['full_name' => 'acme/api']];

    $this->postJson('/webhooks/github', $payload, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'), 'X-GitHub-Event' => 'issue_comment'])->assertOk();

    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $armed->id);
});

it('re-checks every waiting merge not checked in the last two minutes', function () {
    $world = armedMergeWorld();
    $stale = armIt($world);
    $stale->forceFill(['checked_at' => now()->subSeconds(CheckArmedMergesCommand::RECHECK_AFTER_SECONDS + 1)])->save();
    Queue::fake([CheckArmedMergeJob::class]);

    $this->artisan('yak:armed-merges:check')->assertSuccessful();

    Queue::assertPushed(CheckArmedMergeJob::class, 1);
});

it('shows the open armed merge on its pull request in the menu', function () {
    $world = armedMergeWorld();
    armIt($world);

    $panel = app(ThreadPullRequestsPanel::class)->build($world['thread'], $world['user']);

    expect($panel['pullRequests'][0]['armedMerge'])->toMatchArray(['state' => 'armed', 'number' => 598, 'methodLabel' => 'Squash and merge', 'waitsForPush' => false]);
});

it('the tool arms a merge as the person of the turn, pinned to the head or to the next push', function () {
    [$thread, $priya] = recapWorld();
    $priya->forceFill(['github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token', 'github_linked_at' => now()])->save();
    $row = ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    startRecapTurn($thread, recapAsk($thread, $priya, 'Merge it once CI passes'));
    $tool = app(MergePullRequest::class);
    $caller = new ToolCaller($priya, $thread, ToolSource::Thread);

    $response = $tool->handle(new Request([]), $caller);

    expect($response->isError())->toBeFalse()
        ->and((string) $response->content())->toContain('for #598 as Priya Nair, on commit abc123d, once its checks pass');
    expect(ArmedMerge::query()->open()->sole()->only('user_id', 'head_sha', 'source', 'thread_repository_id'))->toBe(['user_id' => $priya->id, 'head_sha' => 'abc123def', 'source' => 'thread', 'thread_repository_id' => $row->id]);

    $tool->handle(new Request(['after_push' => true]), $caller);
    expect(ArmedMerge::query()->open()->sole()->head_sha)->toBeNull();

    expect((string) $tool->handle(new Request(['cancel' => true]), $caller)->content())->toBe('Cancelled the merge of #598.')
        ->and(ArmedMerge::query()->open()->count())->toBe(0);
});

it('arms a merge when the runner of a thread calls the tool, also in a public repository', function (bool $isPublic) {
    [$thread, $priya] = recapWorld();
    $thread->forceFill(['has_public_repo_limits' => $isPublic])->save();
    $priya->forceFill(['github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token', 'github_linked_at' => now()])->save();
    ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    startRecapTurn($thread, recapAsk($thread, $priya, 'Merge it'));

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'merge_pull_request', []));

    expect($result->content)->toContain('for #598 as Priya Nair')
        ->and($result->isError)->toBeFalse()
        ->and(ArmedMerge::query()->open()->sole()->user_id)->toBe($priya->id);
})->with(['private' => false, 'public' => true]);

it('keeps the choice for the thread when the tool arms the merge again, and takes a new choice from the menu', function () {
    [$thread, $priya] = recapWorld();
    $priya->forceFill(['github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token', 'github_linked_at' => now()])->save();
    $row = ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'menu', keepsOpen: true);
    startRecapTurn($thread, recapAsk($thread, $priya, 'Fix the typo, then merge it'));

    app(MergePullRequest::class)->handle(new Request(['after_push' => true]), new ToolCaller($priya, $thread, ToolSource::Thread));
    expect(ArmedMerge::query()->open()->sole()->keeps_open)->toBeTrue();

    app(ArmedMerges::class)->arm($thread, $row, $priya, 'abc123def', 'squash', 'menu', keepsOpen: false);
    expect(ArmedMerge::query()->open()->sole()->keeps_open)->toBeFalse();
});

it('the tool refuses when no person asked, or the person has no GitHub account to merge with', function () {
    [$thread, $priya, $jonas] = recapWorld();
    ThreadRepository::factory()->for($thread)->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
    $tool = app(MergePullRequest::class);

    $idle = $tool->handle(new Request([]), new ToolCaller(null, $thread, ToolSource::Thread));
    app(ThreadParticipants::class)->record($thread, $jonas);
    startRecapTurn($thread, recapAsk($thread, $jonas, 'Merge it'));
    $unlinked = $tool->handle(new Request([]), new ToolCaller($jonas, $thread, ToolSource::Thread));

    expect($idle->isError())->toBeTrue()
        ->and((string) $idle->content())->toContain('Only a person who asked in Yak or Slack can have Yak merge')
        ->and($unlinked->isError())->toBeTrue()
        ->and((string) $unlinked->content())->toContain('Call request_github_link')
        ->and(ArmedMerge::query()->count())->toBe(0);
});

it('holds instead of waiting a day when the checks passed but an approval is still required', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'baseRef' => ['branchProtectionRule' => ['requiredApprovingReviewCount' => 1]]], [armedMergeCheck('tests')]))]);

    $armed = runArmedCheck($armed);

    expect($armed->only('state', 'reason'))->toBe(['state' => 'held', 'reason' => 'approval_needed'])
        ->and($armed->detail)->toBe(['approvals' => [], 'required' => 1]);
    Http::assertNotSent(isMergeCall(...));
});

it('never merges past a required approval for an admin, also when GitHub would let them or the approval went away since the first read', function (array $reads) {
    $world = armedMergeWorld();
    $armed = armIt($world);
    $answers = Http::sequence();
    foreach ($reads as [$mergeState, $decision]) {
        $answers->push(armedMergePullRequest(['mergeStateStatus' => $mergeState, 'reviewDecision' => $decision, 'viewerCanMergeAsAdmin' => true], [armedMergeCheck('tests')]));
    }
    Http::fake(['api.github.com/graphql' => $answers]);

    expect(runArmedCheck($armed)->state)->toBe('held');
    Http::assertNotSent(isMergeCall(...));
})->with([
    'blocked' => [[['BLOCKED', 'REVIEW_REQUIRED']]],
    'clean for an admin' => [[['CLEAN', 'REVIEW_REQUIRED']]],
    'a block of another rule' => [[['BLOCKED', 'APPROVED'], ['BLOCKED', 'APPROVED']]],
    'approval dismissed between the reads' => [[['CLEAN', 'APPROVED'], ['CLEAN', 'REVIEW_REQUIRED']]],
]);

it('keeps waiting for an approval while the checks still run', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED'], [armedMergeCheck('tests', 'IN_PROGRESS', null)]))]);

    expect(runArmedCheck($armed)->state)->toBe('armed');
});

it('holds and names the block when GitHub keeps refusing for a reason waiting does not fix', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest(['mergeStateStatus' => 'BLOCKED'], [armedMergeCheck('tests')]))]);

    $armed = runArmedCheck($armed);

    expect($armed->only('state', 'reason'))->toBe(['state' => 'held', 'reason' => 'blocked'])
        ->and($armed->detail)->toBe(['blockers' => ['Blocked by the repository rules']]);
});

it('arms on the current head when the turn that was to push ended without a push', function () {
    $world = armedMergeWorld();
    $armed = armIt($world, null);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);
    $run = TaskRun::factory()->create(['thread_id' => $world['thread']->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->addMinute()]);

    $this->travel(3)->minutes();
    expect(runArmedCheck($armed)->head_sha)->toBeNull();

    $this->travel(CheckArmedMergeJob::PUSH_GRACE_SECONDS)->seconds();
    expect(runArmedCheck($armed)->head_sha)->toBe('abc123def');
});

require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';

/** A merge armed while Yak fixes review feedback: a review of the new head, a fix turn that pushed it. */
function armedMergeWithFixes(string $pushedHead = 'fff999000'): array
{
    $world = armedMergeWorld(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean']);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    $armed = armIt($world);
    ReviewAddressRound::factory()->create(['thread_id' => $world['thread']->id, 'repo' => 'acme/api', 'pr_number' => 598, 'pr_url' => 'https://github.com/acme/api/pull/598', 'pushed_shas' => [$pushedHead], 'state' => 'done']);
    addressReview(598, ['commit_sha_reviewed' => $pushedHead, 'verdict' => 'Approve'], 'acme/api');
    $world['row']->update(['pull_request_head_sha' => $pushedHead, 'pull_request_url' => 'https://github.com/acme/api/pull/598']);

    return [$world, $armed];
}

function armedMergeCommits(array $shas): array
{
    useGitHubAppKey();

    return [...gitHubTokenFake(), 'api.github.com/repos/acme/api/pulls/598/commits*' => Http::response(array_map(fn (string $sha): array => ['sha' => $sha], $shas))];
}

it('does not merge a head Yak pushed after the person armed the merge, and says it is ready instead', function () {
    [$world, $armed] = armedMergeWithFixes();
    $bot = (string) config('yak.channels.github.app_bot_login');
    Http::fake([
        ...armedMergeCommits(['abc123def', 'fff999000']),
        'api.github.com/graphql' => Http::response(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests')], [['createdAt' => now()->addMinute()->toIso8601String(), 'author' => ['__typename' => 'Bot', 'login' => str_replace('[bot]', '', $bot)], 'url' => 'https://github.com/c', 'bodyText' => 'Fixed in fff9990']])),
    ]);

    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('cancelled')->and($armed->reason)->toBe('ready')->and($armed->detail)->toBe(['sha' => 'fff999000']);
    Http::assertNotSent(isMergeCall(...));
});

it('pauses on a commit of a person among the fix commits', function () {
    [$world, $armed] = armedMergeWithFixes();
    Http::fake([
        ...armedMergeCommits(['abc123def', 'eee111000', 'fff999000']),
        'api.github.com/graphql' => Http::response(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests')])),
    ]);

    $armed = runArmedCheck($armed);

    expect($armed->state)->toBe('paused')->and($armed->reason)->toBe('commit');
});

it('still pauses on a comment of a person while Yak fixes', function () {
    [$world, $armed] = armedMergeWithFixes();
    Http::fake([
        ...armedMergeCommits(['abc123def', 'fff999000']),
        'api.github.com/graphql' => Http::response(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests')], [['createdAt' => now()->addMinute()->toIso8601String(), 'author' => ['login' => 'priya'], 'url' => 'https://github.com/c', 'bodyText' => 'Wait']])),
    ]);

    expect(runArmedCheck($armed))->state->toBe('paused')->reason->toBe('comment');
});

it('merges the head the person saw once the review is done', function () {
    [$world, $armed] = armedMergeWithFixes('abc123def');
    Http::fake([
        ...armedMergeCommits(['abc123def']),
        'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')])),
        'api.github.com/repos/acme/api/pulls/598/merge' => Http::response(['merged' => true]),
    ]);

    expect(runArmedCheck($armed)->state)->toBe('merged');
});

it('waits while Yak works on the review', function () {
    [$world, $armed] = armedMergeWithFixes('abc123def');
    addressFinding(PrReview::query()->latest('id')->first(), 'must_fix');
    Http::fake([...armedMergeCommits(['abc123def']), 'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);

    expect(runArmedCheck($armed)->state)->toBe('armed');
    Http::assertNotSent(isMergeCall(...));
});

it('keeps merging a pull request without a review loop as before', function () {
    $world = armedMergeWorld();
    $armed = armIt($world);
    Http::fake([
        'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')])),
        'api.github.com/repos/acme/api/pulls/598/merge' => Http::response(['merged' => true]),
    ]);

    expect(runArmedCheck($armed)->state)->toBe('merged');
});

it('never merges when the person only asked to be told', function () {
    $world = armedMergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    addressReview(598, ['commit_sha_reviewed' => 'abc123def', 'verdict' => 'Approve'], 'acme/api');
    $world['row']->update(['pull_request_url' => 'https://github.com/acme/api/pull/598', 'ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean']);

    $this->actingAs($world['user'])
        ->postJson(route('threads.pull-requests.armed-merge.store', ['thread' => $world['thread'], 'row' => $world['row']->id]), ['head_sha' => 'abc123def', 'tells_only' => true])
        ->assertCreated()->assertJsonPath('tellsOnly', true);

    expect(runArmedCheck(ArmedMerge::query()->sole()))->state->toBe('cancelled')->reason->toBe('ready');
    Http::assertNotSent(isMergeCall(...));
});

it('keeps waiting when the fix turn it waited for stopped or failed', function (string $stop) {
    [$world, $armed] = armedMergeWithFixes('abc123def');
    ReviewAddressRound::query()->delete();
    addressFinding(PrReview::query()->latest('id')->first(), 'must_fix');
    Http::fake([...armedMergeCommits(['abc123def']), 'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);
    expect(runArmedCheck($armed))->state->toBe('armed')->waits_for_review->toBeTrue();

    $world['row']->update(['review_stopped_for' => $stop]);

    expect(runArmedCheck($armed)->state)->toBe('armed');
    Http::assertNotSent(isMergeCall(...));
})->with(['failed', 'no_push', 'person', 'rounds']);

it('keeps waiting for the review, and never tells the agent to merge, when Yak addresses what stopped it', function () {
    [$world, $armed] = armedMergeWithFixes('abc123def');
    $armed->update(['state' => 'paused', 'reason' => 'comment', 'waits_for_review' => true, 'tells_only' => true, 'detail' => ['author' => 'priya']]);

    expect(ArmedMergeController::addressText($armed, $world['row']))->toContain('Do not merge it')->not->toContain('Yak merges');

    $rearmed = app(ArmedMerges::class)->arm($world['thread'], $world['row'], $world['user'], null, null, 'menu');
    expect($rearmed->waits_for_review)->toBeTrue();
});

it('judges a head a fix turn pushed only after the turn has ended', function () {
    [$world, $armed] = armedMergeWithFixes();
    ReviewAddressRound::query()->update(['pushed_shas' => null]);
    $world['row']->update(['review_fix_run_id' => TaskRun::factory()->create(['thread_id' => $world['thread']->id])->id]);
    Http::fake([...armedMergeCommits(['abc123def', 'fff999000']), 'api.github.com/graphql' => Http::response(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests')]))]);

    expect(runArmedCheck($armed)->state)->toBe('armed');

    $world['row']->update(['review_fix_run_id' => null]);

    expect(runArmedCheck($armed))->state->toBe('paused')->reason->toBe('commit');
});

it('tells the person when the checks pass on a pull request Yak does not review', function () {
    $world = armedMergeWorld();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => false]);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);
    $armed = armIt($world);
    $armed->update(['tells_only' => true]);

    expect(runArmedCheck($armed))->state->toBe('cancelled')->reason->toBe('ready');
    Http::assertNotSent(isMergeCall(...));
});

it('waits while only a question is open, and while new commits wait for their review', function (Closure $arrange) {
    [$world, $armed] = armedMergeWithFixes('abc123def');
    ReviewAddressRound::query()->delete();
    $arrange($world, PrReview::query()->latest('id')->first());
    Http::fake([...armedMergeCommits(['abc123def']), 'api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);

    expect(runArmedCheck($armed))->state->toBe('armed')->waits_for_review->toBeTrue();
    Http::assertNotSent(isMergeCall(...));
})->with([
    'a question' => [function (array $world, PrReview $review): void {
        $asked = addressFinding($review, 'should_fix', ['is_question' => true]);
        $run = TaskRun::factory()->create(['thread_id' => $world['thread']->id, 'turn_state' => TurnState::Completed]);
        ReviewQuestionCard::factory()->create(['thread_id' => $world['thread']->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);
    }],
    'the quiet time' => [function (array $world, PrReview $review): void {
        $review->update(['commit_sha_reviewed' => 'old000']);
        $world['row']->forceFill(['pull_request_head_moved_at' => now()])->saveQuietly();
    }],
]);

it('goes on waiting to tell the person after a comment and a new head', function () {
    [$world, $armed] = armedMergeWithFixes();
    $armed->update(['tells_only' => true]);
    Http::fake([
        ...armedMergeCommits(['abc123def', 'eee111000', 'fff999000']),
        'api.github.com/graphql' => Http::response(armedMergePullRequest(['headRefOid' => 'fff999000'], [armedMergeCheck('tests')], [['createdAt' => now()->addMinute()->toIso8601String(), 'author' => ['login' => 'priya'], 'url' => 'https://github.com/c', 'bodyText' => 'Nice']])),
    ]);

    expect(runArmedCheck($armed))->state->toBe('cancelled')->reason->toBe('ready');
});

it('tells the person when no review of the pull request will come', function () {
    $world = armedMergeWorld();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    Http::fake(['api.github.com/graphql' => Http::response(armedMergePullRequest([], [armedMergeCheck('tests')]))]);
    $armed = armIt($world);
    $armed->update(['tells_only' => true]);

    expect(ReviewStatusData::for($world['row']->refresh())['key'])->toBe('not_reviewed')
        ->and(runArmedCheck($armed))->state->toBe('cancelled')->reason->toBe('ready');
});
