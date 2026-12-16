<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAccess;
use App\Enums\ThreadVisibility;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Lookup\ThreadLookupToolRouter;
use App\Services\Threads\YakToolRouter;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

function lookupThreadTool(Thread $from, string $tool, array $input): string
{
    return app(ThreadLookupToolRouter::class, ['inner' => app(YakToolRouter::class)])->handle($from, new YakToolCall('c', $tool, $input))->content;
}

beforeEach(function () {
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->current = Thread::factory()->create(['title' => 'Current work']);
    $this->team = Thread::factory()->create(['title' => 'Team pricing page', 'result_summary' => 'Done with the page.', 'last_activity_at' => now()]);
    $this->secret = Thread::factory()->create(['title' => 'Secret acquisition plan', 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id]);
});

it('only threads the person can open', function () {
    actAs($this->sam);

    $found = lookupThreadTool($this->current, 'find_threads', ['query' => '']);

    expect($found)->toContain('Team pricing page')->not->toContain('Secret acquisition plan')
        ->and(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->secret->public_id]))->not->toContain('Secret')
        ->and(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->team->public_id]))->toContain('Done with the page.');
});

it('a private thread only when everyone here can open it', function () {
    actAs($this->priya);

    // The current thread is a team thread: Sam can see it but not the private one.
    expect(lookupThreadTool($this->current, 'find_threads', []))->not->toContain('Secret acquisition plan')
        ->and(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->secret->public_id]))->not->toContain('Secret');

    // Everybody who sees the current thread can open the private one.
    $this->current->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();
    $this->secret->forceFill(['result_summary' => 'Plan details'])->save();

    expect(lookupThreadTool($this->current->fresh(), 'find_threads', []))->toContain('Secret acquisition plan')
        ->and(lookupThreadTool($this->current->fresh(), 'read_thread', ['thread' => $this->secret->public_id]))->toContain('Plan details');

    ThreadShare::query()->create(['thread_id' => $this->current->id, 'user_id' => $this->sam->id]);

    expect(lookupThreadTool($this->current->fresh(), 'find_threads', []))->not->toContain('Secret acquisition plan');
});

it('a turn without a person sees team threads only', function () {
    actAs(null);

    expect(lookupThreadTool($this->current, 'find_threads', []))->toContain('Team pricing page')->not->toContain('Secret acquisition plan')
        ->and(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->secret->public_id]))->not->toContain('Secret');
});

it('answers stay under 32 KB', function () {
    actAs($this->sam);
    $this->team->forceFill(['result_summary' => str_repeat('word ', 12000)])->save();

    expect(strlen(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->team->public_id])))->toBeLessThan(32 * 1024 + 100);
});

it('secrets are removed', function () {
    actAs($this->sam);
    $this->team->forceFill(['result_summary' => 'Key is ghp_abcdefghijklmnopqrstuvwxyz0123456789 ok'])->save();

    expect(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->team->public_id]))->not->toContain('ghp_abcdefghijklmnopqrstuvwxyz0123456789');
});

it('filters by state and limit and answers an unknown id like a hidden one', function () {
    actAs($this->sam);
    $this->team->forceFill(['status' => 'closed'])->save();

    expect(lookupThreadTool($this->current, 'find_threads', ['state' => 'closed']))->toContain('Team pricing page')
        ->and(lookupThreadTool($this->current, 'find_threads', ['state' => 'open', 'query' => 'pricing']))->toStartWith('No threads found.')
        ->and(lookupThreadTool($this->current, 'read_thread', ['thread' => 'nope1234']))->toBe('There is no thread with that id that you may read.');
});

it('a thread that used a sensitive connection is read only when everybody here may use it, and the rule then follows', function () {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    $connection->users()->attach($this->priya->id);
    ThreadConnectionUse::query()->create(['root_thread_id' => $this->secret->id, 'connection_id' => $connection->id, 'first_used_by_user_id' => $this->priya->id]);
    $this->secret->forceFill(['result_summary' => 'Plan details'])->save();
    ThreadShare::query()->create(['thread_id' => $this->secret->id, 'user_id' => $this->sam->id]);
    $this->current->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();
    ThreadShare::query()->create(['thread_id' => $this->current->id, 'user_id' => $this->sam->id]);
    actAs($this->priya);

    // Sam sees both threads but may not use the connection.
    expect(lookupThreadTool($this->current->fresh(), 'find_threads', []))->not->toContain('Secret acquisition plan')
        ->and(lookupThreadTool($this->current->fresh(), 'read_thread', ['thread' => $this->secret->public_id]))->not->toContain('Plan details')
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $this->current->id)->exists())->toBeFalse();

    $connection->users()->attach($this->sam->id);

    expect(lookupThreadTool($this->current->fresh(), 'find_threads', []))->toContain('Secret acquisition plan')
        ->and(lookupThreadTool($this->current->fresh(), 'read_thread', ['thread' => $this->secret->public_id]))->toContain('Plan details')
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $this->current->id)->where('connection_id', $connection->id)->exists())->toBeTrue();
});

it('finds a thread by some of its words in any order, by its pull request and by its issue', function (string $query) {
    actAs($this->sam);
    $thread = Thread::factory()->create(['title' => 'Show an error when an invite link is too old']);
    ThreadRepository::factory()->withPullRequest(123)->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/123']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'external_id' => 'PROJ-42']);

    expect(lookupThreadTool($this->current, 'find_threads', ['query' => $query]))
        ->toContain($thread->public_id)
        ->toContain('https://github.com/acme/app/pull/123')
        ->not->toContain('Team pricing page');
})->with(['invite link', 'old invite link', 'Error, INVITE link', '#123', '123', 'PR 123', 'pull request #123', 'acme/app#123', 'https://github.com/acme/app/pull/123', 'https://github.com/acme/app/pull/123/files', 'PROJ-42', 'invite PR #123']);

it('finds the main thread by the pull request or the title of a sub-thread', function (string $query) {
    actAs($this->sam);
    $child = Thread::factory()->child($this->team)->create(['title' => 'Currency switcher']);
    ThreadRepository::factory()->withPullRequest(77)->create(['thread_id' => $child->id, 'repo' => 'acme/website', 'pull_request_url' => 'https://github.com/acme/website/pull/77']);

    expect(lookupThreadTool($this->current, 'find_threads', ['query' => $query]))->toContain($this->team->public_id)
        ->and(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->team->public_id]))->toContain('https://github.com/acme/website/pull/77');
})->with(['#77', 'currency pricing']);

it('finds nothing for another repository, a wildcard or a hidden thread, and says how to search again', function () {
    actAs($this->sam);
    ThreadRepository::factory()->withPullRequest(9)->create(['thread_id' => $this->secret->id, 'repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/9']);

    foreach (['#9', 'acquisition', '%', 'acme/other#9', 'pricing unicorn'] as $query) {
        expect(lookupThreadTool($this->current, 'find_threads', ['query' => $query]))->toStartWith('No threads found.')->toContain('fewer words');
    }
});

it('lists the kept API requests of a thread with their status, never a body', function () {
    actAs($this->sam);
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->team->id, 'name' => 'Lists orders']);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'path' => '/v1/orders', 'status' => 200, 'expected_status' => 422, 'response_body' => '{"secret":"body text"}']);
    $hidden = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->team->id, 'name' => 'Explores', 'is_kept' => false]);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $hidden->id]);

    $read = lookupThreadTool($this->current, 'read_thread', ['thread' => $this->team->public_id]);

    expect($read)->toContain('API requests:')->toContain('Lists orders | GET /v1/orders | 200, expected 422')->not->toContain('body text')->not->toContain('Explores');
});

it('shows the status of the newest response of this branch, never a default branch one', function () {
    actAs($this->sam);
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->team->id, 'name' => 'Lists orders']);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'path' => '/v1/orders', 'status' => 200, 'expected_status' => 200]);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'path' => '/v1/orders', 'status' => 500, 'expected_status' => 200, 'code_fingerprint' => 'base:0123456789abcdef0123456789abcdef01234567']);

    expect(lookupThreadTool($this->current, 'read_thread', ['thread' => $this->team->public_id]))->toContain('Lists orders | GET /v1/orders | 200')->not->toContain('500');
});
