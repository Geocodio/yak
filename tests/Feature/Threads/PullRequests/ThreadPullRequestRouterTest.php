<?php

use App\Enums\ThreadStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\ThreadPullRequestRouter;

beforeEach(function () {
    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api']);
    $this->thread = Thread::factory()->create();
    $this->router = new ThreadPullRequestRouter;
});

it('routes by repository and number, or by the number in the address, closed threads too', function () {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $api = ThreadRepository::factory()->for($this->thread)->withPullRequest(3)->create(['repo' => 'acme-api']);
    $web = ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(3)->create(['repo' => 'acme-web']);
    $byAddress = ThreadRepository::factory()->for(Thread::factory()->create(['status' => ThreadStatus::Closed]))->create(['repo' => 'acme-api', 'pull_request_url' => 'https://github.com/acme/api/pull/12']);

    $routed = $this->router->route('acme/api', 3, null);

    expect($routed->row->is($api))->toBeTrue()->and($routed->thread->is($this->thread))->toBeTrue()->and($routed->isPrimary)->toBeTrue()
        ->and($this->router->route('acme/web', 3, null)->row->is($web))->toBeTrue()
        ->and($this->router->route('acme/web', 3, null)->isPrimary)->toBeFalse()
        ->and($this->router->route('acme/api', 12, null)->row->is($byAddress))->toBeTrue()
        ->and($this->router->route('nobody/nothing', 3, 'x'))->toBeNull();
});

it('takes a branch only with the pushed commit or a head in the base repository', function () {
    $row = ThreadRepository::factory()->for($this->thread)->create(['repo' => 'acme-api', 'branch' => 'yak/fix-it', 'last_pushed_sha' => 'abc123']);

    expect($this->router->route('acme/api', 99, 'yak/fix-it', 'abc123')->row->is($row))->toBeTrue()
        ->and($this->router->route('acme/api', null, 'yak/fix-it', 'abc123')->row->is($row))->toBeTrue()
        ->and($this->router->route('acme/api', null, 'yak/fix-it', 'other', 'Acme/API')->row->is($row))->toBeTrue()
        ->and($this->router->route('acme/api', null, 'yak/fix-it'))->toBeNull()
        ->and($this->router->route('acme/api', null, 'yak/fix-it', 'different'))->toBeNull()
        ->and($this->router->route('acme/api', null, 'yak/fix-it', 'different', 'evil/api'))->toBeNull();
});

it('never matches a context row or a closed thread by branch', function (Closure $makeRow) {
    $makeRow($this->thread);

    expect($this->router->route('acme/api', null, 'yak/fix-it', 'abc', 'acme/api'))->toBeNull();
})->with([
    'context' => [fn (Thread $thread) => ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme-api', 'branch' => 'yak/fix-it', 'last_pushed_sha' => 'abc'])],
    'closed' => [fn () => ThreadRepository::factory()->for(Thread::factory()->create(['status' => ThreadStatus::Closed]))->create(['repo' => 'acme-api', 'branch' => 'yak/fix-it', 'last_pushed_sha' => 'abc'])],
]);
