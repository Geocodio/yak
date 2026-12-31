<?php

use App\DataTransferObjects\RefreshResult;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ConnectionAccess;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Mcp\ThreadReadAccess;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Mcp\Tools\ListThreads;
use App\Mcp\Tools\RequestAccess;
use App\Mcp\Tools\RequestRefresh;
use App\Models\ArmedMerge;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

/** A running turn that the given person started with a message from the given source. */
function mcpAccessTurn(Thread $thread, ?User $person, string $source = 'thread'): void
{
    [, $run] = runningTurnFor();
    $run->forceFill(['thread_id' => $thread->id, 'turn_state' => TurnState::Running])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $person?->id, 'source' => $source, 'text' => 'Merge it']);
}

/** @param array<string, mixed> $input */
function mcpAccessCall(Thread $thread, string $tool, array $input = []): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', $tool, $input));
}

function mcpAccessThread(array $attributes = [], bool $isLimited = false): Thread
{
    $thread = Thread::factory()->create(['repo' => 'acme/open', ...$attributes]);

    Thread::query()->whereKey($thread->id)->update(['has_public_repo_limits' => $isLimited]);

    return $thread->refresh();
}

it('lets work that nobody asked for read only team threads of its own repositories', function () {
    $owner = User::factory()->create();
    $caller = mcpAccessThread();
    $team = mcpAccessThread();
    $private = mcpAccessThread(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    $elsewhere = mcpAccessThread(['repo' => 'acme/other']);
    $sensitive = mcpAccessThread();
    ThreadConnectionUse::query()->create(['root_thread_id' => $sensitive->id, 'connection_id' => Connection::factory()->create(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen])->id]);

    expect(ThreadReadAccess::mayRead(null, $caller, $team))->toBeTrue()
        ->and(ThreadReadAccess::mayRead(null, null, $team))->toBeFalse()
        ->and(ThreadReadAccess::mayRead(null, $caller, $private))->toBeFalse()
        ->and(ThreadReadAccess::mayRead(null, $caller, $elsewhere))->toBeFalse()
        // Text of a thread that read a sensitive connection moves into no team thread, also not for a person.
        ->and(ThreadReadAccess::mayRead(null, $caller, $sensitive))->toBeFalse()
        ->and(ThreadReadAccess::mayRead($owner, $caller, $sensitive))->toBeFalse();
});

it('lets work that nobody asked for in a public repository read only limited threads that hold no private text', function () {
    $caller = mcpAccessThread(isLimited: true);
    $limited = mcpAccessThread(isLimited: true);
    $unlimited = mcpAccessThread();
    $elsewhere = mcpAccessThread(['repo' => 'acme/other'], isLimited: true);
    $holdsText = mcpAccessThread(['holds_text_of_another_thread' => true], isLimited: true);
    $limitedUnderUnlimited = mcpAccessThread(['parent_thread_id' => $unlimited->id, 'root_thread_id' => $unlimited->id], isLimited: true);

    expect(ThreadReadAccess::mayRead(null, $caller, $limited))->toBeTrue()
        ->and(ThreadReadAccess::mayRead(null, $caller, $unlimited))->toBeFalse()
        ->and(ThreadReadAccess::mayRead(null, $caller, $elsewhere))->toBeFalse()
        ->and(ThreadReadAccess::mayRead(null, $caller, $holdsText))->toBeFalse()
        // A thread that goes on from another takes its private text along unless both always had the limits.
        ->and(ThreadReadAccess::passesOnPrivateText($limited))->toBeFalse()
        ->and(ThreadReadAccess::passesOnPrivateText($unlimited))->toBeTrue()
        ->and(ThreadReadAccess::passesOnPrivateText($limitedUnderUnlimited))->toBeTrue()
        ->and(ThreadReadAccess::passesOnPrivateText($holdsText))->toBeTrue();
});

it('lists a limited thread its parent by role only, and only its limited sub-threads', function () {
    $list = fn (Thread $thread): string => (string) app(ListThreads::class)->handle(new Request([]), new ToolCaller(User::factory()->create(), $thread, ToolSource::Thread))->content();
    $main = mcpAccessThread(['title' => 'secret-main'], isLimited: true);
    $child = mcpAccessThread(['title' => 'limited-child', 'parent_thread_id' => $main->id, 'root_thread_id' => $main->id], isLimited: true);
    $unlimited = mcpAccessThread(['title' => 'unlimited-child', 'parent_thread_id' => $main->id, 'root_thread_id' => $main->id]);

    expect($list($main))->toContain($child->name, 'this thread')->not->toContain($unlimited->name)
        ->and($list($child))->toMatch('/^- this thread \(/m')->toMatch('/^- parent \(/m')->not->toContain($main->name)->not->toContain($unlimited->name);
});

it('merges only for a person who asked and connected GitHub, and only a pull request of the thread', function () {
    Queue::fake();
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
    $connected = User::factory()->withGitHub()->create(['github_access_token_expires_at' => null, 'github_access_token' => 'person-token', 'github_refresh_token' => 'refresh']);
    $unconnected = User::factory()->create();
    $threadFor = function (?User $person, string $source = 'thread'): Thread {
        $thread = Thread::factory()->create();
        ThreadRepository::factory()->for($thread)->changes()->withPullRequest(598)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def']);
        mcpAccessTurn($thread, $person, $source);

        return $thread;
    };

    foreach (['nobody' => $threadFor(null, 'automation'), 'a GitHub comment' => $threadFor($connected, 'github')] as $case => $thread) {
        $refused = mcpAccessCall($thread, 'merge_pull_request');
        expect($refused->isError)->toBeTrue($case)->and($refused->content)->toContain('Only a person who asked');
    }

    $unlinked = mcpAccessCall($threadFor($unconnected), 'merge_pull_request');
    $own = $threadFor($connected);
    $otherRepository = mcpAccessCall($own, 'merge_pull_request', ['repo' => 'acme/web']);

    expect($unlinked->isError)->toBeTrue()->and($unlinked->content)->toContain('have not connected one')
        ->and($otherRepository->isError)->toBeTrue()->and($otherRepository->content)->toContain('no open pull request in acme/web')
        ->and(ArmedMerge::query()->count())->toBe(0);

    $armed = mcpAccessCall($own, 'merge_pull_request');

    expect($armed->isError)->toBeFalse($armed->content)->and(ArmedMerge::query()->sole()->thread_id)->toBe($own->id);

    $cancelled = mcpAccessCall($own, 'merge_pull_request', ['cancel' => true]);

    expect($cancelled->content)->toBe('Cancelled the merge of #598.')->and(ArmedMerge::query()->open()->count())->toBe(0);
});

it('asks for a follow-up review only for a pull request that the calling thread holds itself', function () {
    Queue::fake();
    ['thread' => $thread, 'jane' => $jane] = addressScenario();
    $child = Thread::factory()->create(['parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id, 'created_by_user_id' => $jane->id, 'repo' => 'acme/app']);
    addressPullRequest($child, 215);
    addressReview(215);
    mcpAccessTurn($thread, $jane);

    $ofChild = mcpAccessCall($thread, 'request_follow_up_review', ['pr' => 215]);
    $unknown = mcpAccessCall($thread, 'request_follow_up_review', ['pr' => 999]);
    $unknownList = mcpAccessCall($thread, 'review_items', ['pr' => 999]);

    expect($ofChild->isError)->toBeTrue()->and($ofChild->content)->toContain('A sub-thread holds #215')
        ->and($unknown->isError)->toBeTrue()->and($unknown->content)->toContain('does not hold #999')
        ->and($unknownList->isError)->toBeTrue()->and($unknownList->content)->toContain('does not hold #999');
    Queue::assertNothingPushed();
});

it('takes stored credentials out of the output of a refresh', function () {
    $thread = Thread::factory()->create();
    $this->mock(RefreshTriggers::class, function ($refresh) {
        $refresh->shouldReceive('run')->andReturn([new RefreshResult('composer install', 0, 'token s3cret-token from https://user:hunter2@repo.example.test')]);
        $refresh->shouldReceive('storedCredentials')->andReturn(['', 's3cret-token']);
    });

    $text = (string) app(RequestRefresh::class)->handle(new Request([]), new ToolCaller(User::factory()->create(), $thread, ToolSource::Thread))->content();

    expect($text)->toContain('token [redacted] from https://[redacted]@repo.example.test')->not->toContain('s3cret-token')->not->toContain('hunter2');
});

it('lets a person ask for access ten times a minute', function () {
    $person = User::factory()->create();
    $ask = fn (): bool => ! app(RequestAccess::class)->handle(new Request(['thread' => 'nonexistent']), new ToolCaller($person, null, ToolSource::Device))->isError();
    $askThroughTool = function () use ($ask): bool {
        try {
            return $ask();
        } catch (ToolRefused) {
            return false;
        }
    };

    foreach (range(1, 10) as $attempt) {
        expect($askThroughTool())->toBeTrue("attempt {$attempt}");
    }

    $this->travel(30)->seconds();
    expect($askThroughTool())->toBeFalse();

    $this->travel(31)->seconds();
    expect($askThroughTool())->toBeTrue();
});
