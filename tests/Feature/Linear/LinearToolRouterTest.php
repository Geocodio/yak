<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Services\Linear\LinearIssueCheck;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function callLinkLinearIssue(Thread $thread, array $input): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'link_linear_issue', $input));
}

function fakeLinearIssue(?string $createdAt = null): void
{
    $createdAt ??= now()->subMinutes(5)->toIso8601String();
    Http::fake(function (Request $request) use ($createdAt) {
        $query = $request['query'] ?? '';

        if (str_contains($query, 'attachmentCreate')) {
            return Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-1']]]]);
        }

        return str_contains($query, 'issue(id: $id)') && ! str_contains($query, 'team { states {')
            ? Http::response(['data' => ['issue' => ['id' => 'issue-a', 'identifier' => 'ENG-123', 'title' => 'Fix it', 'createdAt' => $createdAt, 'url' => 'https://linear.app/t/issue/ENG-123', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => null]]])
            : Http::response(['data' => []]);
    });
}

it('links a created ticket', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue();
    [$thread] = threadWithTask();

    $result = callLinkLinearIssue($thread, ['issue' => 'ENG-123', 'created' => true]);

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('Linked ENG-123.');
    $row = ThreadLinearIssue::query()->sole();
    expect($row->thread_id)->toBe($thread->id)
        ->and($row->origin)->toBe('created')
        ->and($row->linked_by_user_id)->toBeNull();
});

it('adds no attachment to a held ticket', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue();
    [$thread] = threadWithTask();

    callLinkLinearIssue($thread, ['issue' => 'ENG-123']);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'attachmentCreate'));
});

it('adds the attachment when a person answers', function (bool $moveIt) {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue();
    [$thread] = threadWithTask();
    callLinkLinearIssue($thread, ['issue' => 'ENG-123']);
    $row = ThreadLinearIssue::query()->sole();

    app(LinearIssueCheck::class)->answer($row, $moveIt);

    expect($row->refresh()->attachment_id)->toBe('attachment-1');
    expect(Http::recorded(fn (Request $request): bool => str_contains($request['query'] ?? '', 'attachmentCreate')))->toHaveCount(1);
})->with([true, false]);

it('holds an existing ticket the agent links', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue();
    [$thread] = threadWithTask();

    $result = callLinkLinearIssue($thread, ['issue' => 'https://linear.app/t/issue/ENG-123/fix-it', 'created' => false]);

    $row = ThreadLinearIssue::query()->sole();
    expect($result->content)->toBe('Linked ENG-123. A person needs to confirm before Yak updates it.')
        ->and($row->origin)->toBe('linked')
        ->and($row->check_state)->toBe('asking')
        ->and($row->attachment_id)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'issueUpdate'));
});

it('trusts a ticket created in the last 30 minutes', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue(now()->subMinutes(29)->toIso8601String());
    [$thread] = threadWithTask();

    callLinkLinearIssue($thread, ['issue' => 'ENG-123', 'created' => true]);

    expect(ThreadLinearIssue::query()->sole()->check_state)->not->toBe('asking');
});

it('holds a ticket the agent claims it created long ago', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue(now()->subHours(3)->toIso8601String());
    [$thread] = threadWithTask();

    $result = callLinkLinearIssue($thread, ['issue' => 'ENG-123', 'created' => true]);

    $row = ThreadLinearIssue::query()->sole();
    expect($row->origin)->toBe('linked')
        ->and($row->check_state)->toBe('asking')
        ->and($result->content)->toContain('A person needs to confirm');
});

it('refuses junk input', function (mixed $issue) {
    LinearOauthConnection::factory()->create();
    Http::fake();
    [$thread] = threadWithTask();

    $result = callLinkLinearIssue($thread, ['issue' => $issue]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Give issue as ENG-123 or a Linear link.');
    Http::assertNothingSent();
})->with(['text' => 'not a ticket', 'number' => 42, 'empty' => '']);

it('says when Linear is not connected', function () {
    Http::fake();
    [$thread] = threadWithTask();

    $result = callLinkLinearIssue($thread, ['issue' => 'ENG-123']);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Linear is not connected.');
    expect(ThreadLinearIssue::query()->count())->toBe(0);
});

it('says when the ticket does not exist', function () {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => null]])]);
    [$thread] = threadWithTask();

    $result = callLinkLinearIssue($thread, ['issue' => 'ENG-999']);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('No Linear ticket ENG-999.');
});

it('creates an existing ticket already held, with no window where it is not', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue();
    [$thread] = threadWithTask();
    $stateAtCreation = 'unset';
    ThreadLinearIssue::created(function (ThreadLinearIssue $row) use (&$stateAtCreation): void {
        $stateAtCreation = $row->check_state;
    });

    callLinkLinearIssue($thread, ['issue' => 'ENG-123']);

    expect($stateAtCreation)->toBe('asking');
});

it('says Linear could not be reached when the lookup fails, and names no ticket then', function () {
    LinearOauthConnection::factory()->create();
    [$thread] = threadWithTask();
    Http::fake(['api.linear.app/graphql' => Http::sequence()->push('', 500)->push(['data' => ['issue' => null]])]);

    $result = callLinkLinearIssue($thread, ['issue' => 'ENG-123']);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Linear could not be reached. Try again.')
        ->and(callLinkLinearIssue($thread, ['issue' => 'ENG-123'])->content)->toBe('No Linear ticket ENG-123.');
});
