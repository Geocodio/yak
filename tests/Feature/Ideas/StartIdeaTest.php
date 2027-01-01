<?php

use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Jobs\RunYakJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/AppApiHelpers.php';

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->person = User::factory()->create(['default_thread_visibility' => ThreadVisibility::Team, 'last_thread_picks' => ['repo' => 'acme/app', 'repositories' => [], 'claudeAccountId' => null]]);
    $this->account = ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->person->id, 'validated_at' => now()]);
    $this->actingAs($this->person);
});

it('starts an idea private and without a repository, whatever the form still holds', function () {
    $this->post(route('threads.store'), ['mode' => 'idea', 'description' => 'What if customers could rename in bulk?', 'repo' => 'acme/app', 'repositories' => [['repo' => 'acme/docs', 'role' => 'changes']], 'pull_request' => 12])->assertSessionHasNoErrors()->assertRedirect();

    $idea = Thread::query()->sole();

    expect($idea->is_idea)->toBeTrue()
        ->and($idea->visibility)->toBe(ThreadVisibility::Private)
        ->and($idea->owner_user_id)->toBe($this->person->id)
        ->and($idea->isWorkspaceOnly())->toBeTrue()
        ->and($idea->started_from_pull_request)->toBeNull()
        ->and($idea->repositories()->pluck('repo')->all())->toBe([Repository::WORKSPACE_SLUG])
        ->and($idea->tasks()->sole()->mode)->toBe(TaskMode::Fix)
        ->and($idea->claude_account_id)->toBe($this->account->id);
    Queue::assertPushed(RunYakJob::class);
});

it('starts an idea for the team when the person picks that', function () {
    $this->post(route('threads.store'), ['mode' => 'idea', 'description' => 'Faster search', 'visibility' => 'team'])->assertSessionHasNoErrors();

    expect(Thread::query()->sole()->visibility)->toBe(ThreadVisibility::Team);
});

it('leaves the default visibility and the last picks alone', function () {
    $this->post(route('threads.store'), ['mode' => 'idea', 'description' => 'Faster search', 'visibility' => 'private'])->assertSessionHasNoErrors();

    expect($this->person->fresh()->default_thread_visibility)->toBe(ThreadVisibility::Team)
        ->and($this->person->fresh()->last_thread_picks['repo'])->toBe('acme/app');
});

it('starts a change in the picked repository, not an idea', function () {
    $this->post(route('threads.store'), ['mode' => 'fix', 'description' => 'Fix the login', 'repo' => 'acme/app'])->assertSessionHasNoErrors();

    expect(Thread::query()->sole()->is_idea)->toBeFalse()->and(Thread::query()->sole()->repo)->toBe('acme/app');
});

it('does not take an idea from the phone app', function () {
    [, $headers] = phoneWithHeaders(['user_id' => $this->person->id]);

    $this->postJson('/api/app/v1/threads', ['mode' => 'idea', 'description' => 'Faster search', 'repo' => 'acme/app', 'send_key' => (string) Str::uuid()], $headers)->assertStatus(422);

    expect(Thread::query()->count())->toBe(0);
});
