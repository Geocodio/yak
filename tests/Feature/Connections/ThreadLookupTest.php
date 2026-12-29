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
use App\Services\Threads\YakToolRouter;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->current = Thread::factory()->create(['title' => 'Current work']);
    $this->team = Thread::factory()->create(['title' => 'Team pricing page', 'result_summary' => 'Done with the page.', 'last_activity_at' => now()]);
    $this->secret = Thread::factory()->create(['title' => 'Secret acquisition plan', 'result_summary' => 'Plan details', 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id]);

    $this->lookup = fn (string $tool, array $input): string => app(YakToolRouter::class)->handle($this->current->fresh(), new YakToolCall('c', $tool, $input))->content;
    $this->find = fn (array $input = []): string => ($this->lookup)('find_threads', $input);
    $this->read = fn (Thread $thread): string => ($this->lookup)('read_thread', ['thread' => $thread->public_id]);
});

it('shows only the threads that the person can open', function (?string $person) {
    actAs($person === null ? null : $this->{$person});

    expect(($this->find)())->toContain('Team pricing page')->not->toContain('Secret acquisition plan')
        ->and(($this->read)($this->secret))->not->toContain('Plan details')->not->toContain('Secret')
        ->and(($this->read)($this->team))->toContain($person === null ? '' : 'Done with the page.');
})->with(['a person who may not' => 'sam', 'the owner, in a team thread' => 'priya', 'a turn without a person' => null]);

it('shows a private thread only when everyone who sees the current thread can open it', function () {
    actAs($this->priya);
    $this->current->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();

    expect(($this->find)())->toContain('Secret acquisition plan')
        ->and(($this->read)($this->secret))->toContain('Plan details');

    ThreadShare::query()->create(['thread_id' => $this->current->id, 'user_id' => $this->sam->id]);

    expect(($this->find)())->not->toContain('Secret acquisition plan');
});

it('reads a thread that used a sensitive connection only when everybody here may use it, and the rule then follows', function () {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    $connection->users()->attach($this->priya->id);
    ThreadConnectionUse::query()->create(['root_thread_id' => $this->secret->id, 'connection_id' => $connection->id, 'first_used_by_user_id' => $this->priya->id]);
    $this->current->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();
    foreach ([$this->secret, $this->current] as $thread) {
        ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    }
    actAs($this->priya);

    expect(($this->find)())->not->toContain('Secret acquisition plan')
        ->and(($this->read)($this->secret))->not->toContain('Plan details')
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $this->current->id)->exists())->toBeFalse();

    $connection->users()->attach($this->sam->id);

    expect(($this->find)())->toContain('Secret acquisition plan')
        ->and(($this->read)($this->secret))->toContain('Plan details')
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $this->current->id)->where('connection_id', $connection->id)->exists())->toBeTrue();
});

it('removes secrets from an answer and keeps it under 32 KB', function () {
    actAs($this->sam);
    $this->team->forceFill(['result_summary' => 'Key is ghp_abcdefghijklmnopqrstuvwxyz0123456789 ok'])->save();

    expect(($this->read)($this->team))->toContain('Key is')->not->toContain('ghp_abcdefghijklmnopqrstuvwxyz0123456789');

    $this->team->forceFill(['result_summary' => str_repeat('word ', 12000)])->save();

    expect(strlen(($this->read)($this->team)))->toBeLessThan(32 * 1024 + 100);
});

it('filters by state and answers an unknown id like a hidden one', function () {
    actAs($this->sam);
    $this->team->forceFill(['status' => 'closed'])->save();

    expect(($this->find)(['state' => 'closed']))->toContain('Team pricing page')
        ->and(($this->find)(['state' => 'open', 'query' => 'pricing']))->toStartWith('No threads found.')
        ->and(($this->lookup)('read_thread', ['thread' => 'nope1234']))->toBe('There is no thread with that id that you may read.');
});

it('finds a thread by some of its words in any order, by its pull request and by its issue', function (string $query) {
    actAs($this->sam);
    $thread = Thread::factory()->create(['title' => 'Show an error when an invite link is too old']);
    ThreadRepository::factory()->withPullRequest(123)->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/123']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'external_id' => 'PROJ-42']);

    expect(($this->find)(['query' => $query]))
        ->toContain($thread->public_id)
        ->toContain('https://github.com/acme/app/pull/123')
        ->not->toContain('Team pricing page');
})->with(['invite link', 'Error, INVITE old', '#123', '123', 'PR 123', 'pull request #123', 'acme/app#123', 'https://github.com/acme/app/pull/123/files', 'PROJ-42', 'invite PR #123']);

it('finds the main thread by the pull request or the title of a sub-thread', function (string $query) {
    actAs($this->sam);
    $child = Thread::factory()->child($this->team)->create(['title' => 'Currency switcher']);
    ThreadRepository::factory()->withPullRequest(77)->create(['thread_id' => $child->id, 'repo' => 'acme/website', 'pull_request_url' => 'https://github.com/acme/website/pull/77']);

    expect(($this->find)(['query' => $query]))->toContain($this->team->public_id)
        ->and(($this->read)($this->team))->toContain('https://github.com/acme/website/pull/77');
})->with(['#77', 'currency pricing']);

it('finds nothing for another repository, a wildcard or a hidden thread, and says how to search again', function (string $query) {
    actAs($this->sam);
    ThreadRepository::factory()->withPullRequest(9)->create(['thread_id' => $this->secret->id, 'repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/9']);

    expect(($this->find)(['query' => $query]))->toStartWith('No threads found.')->toContain('fewer words');
})->with(['#9', 'acquisition', '%', 'acme/other#9', 'pricing unicorn']);

it('lists the kept API requests with the status of the newest response of this branch, never a body', function () {
    actAs($this->sam);
    $request = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->team->id, 'name' => 'Lists orders']);
    $response = fn (array $attributes) => ThreadApiResponse::factory()->create(['thread_api_request_id' => $request->id, 'path' => '/v1/orders', 'response_body' => '{"secret":"body text"}', ...$attributes]);
    $response(['status' => 200, 'expected_status' => 422]);
    $response(['status' => 500, 'expected_status' => 200, 'code_fingerprint' => 'base:0123456789abcdef0123456789abcdef01234567']);
    $hidden = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->team->id, 'name' => 'Explores', 'is_kept' => false]);
    ThreadApiResponse::factory()->create(['thread_api_request_id' => $hidden->id]);

    expect(($this->read)($this->team))->toContain('API requests:')->toContain('Lists orders | GET /v1/orders | 200, expected 422')
        ->not->toContain('500')->not->toContain('body text')->not->toContain('Explores');
});
