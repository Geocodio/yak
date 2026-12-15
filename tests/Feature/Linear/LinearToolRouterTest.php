<?php

use App\DataTransferObjects\YakToolCall;
use App\Models\LinearOauthConnection;
use App\Models\ThreadLinearIssue;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function callLinkLinearIssue(App\Models\Thread $thread, array $input): App\DataTransferObjects\YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'link_linear_issue', $input));
}

function fakeLinearIssue(): void
{
    Http::fake(function (Request $request) {
        $query = $request['query'] ?? '';

        return str_contains($query, 'issue(id: $id)') && ! str_contains($query, 'team { states {')
            ? Http::response(['data' => ['issue' => ['id' => 'issue-a', 'identifier' => 'ENG-123', 'title' => 'Fix it', 'url' => 'https://linear.app/t/issue/ENG-123', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => null]]])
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

it('records a named ticket as linked', function () {
    LinearOauthConnection::factory()->create();
    fakeLinearIssue();
    [$thread] = threadWithTask();

    callLinkLinearIssue($thread, ['issue' => 'https://linear.app/t/issue/ENG-123/fix-it', 'created' => false]);

    expect(ThreadLinearIssue::query()->sole()->origin)->toBe('linked');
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
