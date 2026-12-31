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

function linearticketsTool(Thread $thread, array $input): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'link_linear_issue', $input));
}

function linearticketsToolFake(int $createdMinutesAgo = 5): void
{
    Http::fake(['api.linear.app/graphql' => function (Request $request) use ($createdMinutesAgo) {
        $query = $request['query'];

        if (str_contains($query, 'attachmentCreate')) {
            return Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-1']]]]);
        }

        return str_contains($query, 'issue(id: $id)') && ! str_contains($query, 'team { states {')
            ? Http::response(['data' => ['issue' => ['id' => 'issue-a', 'identifier' => 'ENG-123', 'title' => 'Fix it', 'createdAt' => now()->subMinutes($createdMinutesAgo)->toIso8601String(), 'url' => 'https://linear.app/t/issue/ENG-123', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => null]]])
            : Http::response(['data' => []]);
    }]);
}

it('links a ticket the agent just created without holding it', function (): void {
    LinearOauthConnection::factory()->create();
    linearticketsToolFake(createdMinutesAgo: 29);
    $thread = Thread::factory()->create();

    $result = linearticketsTool($thread, ['issue' => 'ENG-123', 'created' => true]);

    $row = ThreadLinearIssue::query()->sole();
    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('Linked ENG-123.')
        ->and($row->thread_id)->toBe($thread->id)
        ->and($row->origin)->toBe('created')
        ->and($row->check_state)->toBeNull()
        ->and($row->linked_by_user_id)->toBeNull();
});

it('holds an existing ticket from the first moment, until a person answers', function (array $input, int $createdMinutesAgo, bool $moveIt): void {
    LinearOauthConnection::factory()->create();
    linearticketsToolFake($createdMinutesAgo);
    $thread = Thread::factory()->create();
    $stateAtCreation = 'unset';
    ThreadLinearIssue::created(function (ThreadLinearIssue $row) use (&$stateAtCreation): void {
        $stateAtCreation = $row->check_state;
    });

    $result = linearticketsTool($thread, $input);

    $row = ThreadLinearIssue::query()->sole();
    expect($result->content)->toBe('Linked ENG-123. A person needs to confirm before Yak updates it.')
        ->and($stateAtCreation)->toBe('asking')
        ->and($row->origin)->toBe('linked')
        ->and($row->check_state)->toBe('asking')
        ->and($row->attachment_id)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'], 'issueUpdate') || str_contains($request['query'], 'attachmentCreate'));

    app(LinearIssueCheck::class)->answer($row, $moveIt);

    expect($row->refresh()->attachment_id)->toBe('attachment-1')
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request['query'], 'attachmentCreate')))->toHaveCount(1);
})->with([
    'named by the person, moved' => [['issue' => 'https://linear.app/t/issue/ENG-123/fix-it', 'created' => false], 5, true],
    'claimed as created long ago, left' => [['issue' => 'ENG-123', 'created' => true], 180, false],
]);

it('refuses junk input', function (): void {
    LinearOauthConnection::factory()->create();
    $thread = Thread::factory()->create();

    foreach (['not a ticket', 42, ''] as $issue) {
        $result = linearticketsTool($thread, ['issue' => $issue]);

        expect([$result->isError, $result->content])->toBe([true, 'Give issue as ENG-123 or a Linear link.']);
    }
});

it('says when Linear is not connected', function (): void {
    $result = linearticketsTool(Thread::factory()->create(), ['issue' => 'ENG-123']);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Linear is not connected.')
        ->and(ThreadLinearIssue::query()->count())->toBe(0);
});

it('tells a Linear that does not answer from a ticket that does not exist', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::sequence()->push('', 500)->push(['data' => ['issue' => null]])]);
    $thread = Thread::factory()->create();

    $failed = linearticketsTool($thread, ['issue' => 'ENG-999']);
    $missing = linearticketsTool($thread, ['issue' => 'ENG-999']);

    expect([$failed->isError, $failed->content])->toBe([true, 'Linear could not be reached. Try again.'])
        ->and([$missing->isError, $missing->content])->toBe([true, 'No Linear ticket ENG-999.'])
        ->and(ThreadLinearIssue::query()->count())->toBe(0);
});
