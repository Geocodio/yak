<?php

use App\Jobs\ResearchYakJob;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Http::fake();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->repo = Repository::factory()->create(['is_active' => true]);
    $this->payload = [
        'name' => $this->repo->name, 'slug' => $this->repo->slug,
        'path' => $this->repo->path, 'git_url' => 'https://github.com/acme/api.git',
        'default_branch' => 'main', 'ci_system' => 'github_actions',
        'pr_review_enabled' => true,
    ];
});

test('repository form does not store approval keys that no longer apply', function () {
    $this->payload['pr_review_policy']['blocked_paths'] = ['app/Billing/**'];
    $this->patch(route('repos.update', $this->repo), $this->payload)->assertSessionHasNoErrors();
    expect($this->repo->fresh()->reviewPolicy()['blocked_paths'])->toBe([]);
});

test('repository form no longer accepts an approval mode', function () {
    $this->payload['pr_review_policy']['mode'] = 'enforce';
    $this->patch(route('repos.update', $this->repo), $this->payload)->assertSessionHasNoErrors();
    expect($this->repo->fresh()->approvalMode())->toBe('off');
});

test('dashboard queues concerns research', function () {
    $this->post(route('repos.risk-profile', $this->repo), ['action' => 'generate'])
        ->assertRedirect()
        ->assertSessionHas('success', 'Concerns research queued. If it finishes and .yak/ can be read, Yak opens a PR with .yak/risk-profile.yml.');
    Queue::assertPushed(ResearchYakJob::class, fn ($job): bool => $job->task->source === 'dashboard');
});

test('concerns research requires authentication', function () {
    auth()->logout();
    $this->post(route('repos.risk-profile', $this->repo), ['action' => 'generate'])->assertRedirect();
    Queue::assertNotPushed(ResearchYakJob::class);
});

test('the old risk profile page turns away a signed out visitor', function () {
    auth()->logout();
    $this->get(route('repos.risk-profile.show', $this->repo))->assertRedirect(route('login'));
});

test('the old risk profile page redirects to approvals', function () {
    $this->get(route('repos.risk-profile.show', $this->repo))->assertRedirect(route('repos.approvals.show', $this->repo));
});
