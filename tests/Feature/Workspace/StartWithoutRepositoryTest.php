<?php

use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\TaskDescription;
use App\Enums\RepositoryRole;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\RepoDetector;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    Storage::fake('artifacts');
    $this->user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::workspace();
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]), 'sonnet'));
    app()->instance(ClaudeAccountResolver::class, $resolver);
});

it('a thread starts without a repository from the dashboard, the API and Slack when the person says so', function () {
    $this->actingAs($this->user)->post(route('threads.store'), [
        'repo' => Repository::WORKSPACE_SLUG, 'mode' => 'fix', 'description' => 'Write the support reply',
    ])->assertRedirect();

    $fromDashboard = Thread::query()->latest('id')->firstOrFail();
    expect($fromDashboard->repo)->toBe(Repository::WORKSPACE_SLUG)
        ->and($fromDashboard->isWorkspaceOnly())->toBeTrue()
        ->and($fromDashboard->hasRepository())->toBeTrue()
        ->and($fromDashboard->repositories()->where('role', RepositoryRole::Primary)->value('repo'))->toBe(Repository::WORKSPACE_SLUG);

    $this->post('/api/app/v1/threads', [
        'repo' => Repository::WORKSPACE_SLUG, 'mode' => 'research', 'description' => 'Compare two vendors', 'send_key' => '5f0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f',
    ], phoneHeadersFor($this->user) + ['Accept' => 'application/json'])->assertCreated();

    expect(Thread::query()->latest('id')->firstOrFail()->isWorkspaceOnly())->toBeTrue();

    $result = app(RepoDetector::class)->detect(new TaskDescription(title: 'Help', body: 'Draft a reply --repo=none', channel: 'slack', externalId: 'SLACK-1'));

    expect($result->resolved)->toBeTrue()
        ->and($result->repositories->first()->slug)->toBe(Repository::WORKSPACE_SLUG);
});

it('does not guess the workspace when the person names nothing', function () {
    $result = app(RepoDetector::class)->detect(new TaskDescription(title: 'Fix', body: 'Fix the login bug', channel: 'slack', externalId: 'SLACK-2'));

    expect($result->repositories->pluck('slug')->all())->toBe(['acme/app']);
});

it('refuses the workspace as an extra repository of a thread', function () {
    $this->actingAs($this->user)->post(route('threads.store'), [
        'repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Fix the bug',
        'repositories' => [['repo' => Repository::WORKSPACE_SLUG, 'role' => 'changes']],
    ])->assertSessionHasErrors('repositories.0.repo');
});
