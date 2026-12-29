<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Jobs\RunFollowUpJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ClaudeAccount;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\FollowUpTaskFactory;
use App\Services\Threads\ThreadBlockClearer;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake()->except(ResumeWaitingTurnJob::class);
    config()->set('yak.channels.github.installation_id', 4242);
    GitHubInstallationToken::create(['installation_id' => 4242, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    Http::fake(['*' => Http::response([])]);
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'path' => '/home/yak/repos/widgets', 'default_branch' => 'main']);
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund']);
});

it('a channel follow-up on a usage-limited thread holds before taking anything and a typed request stays queued', function () {
    $context = pendingRunYak(['repo' => 'acme/widgets', 'source' => 'dashboard', 'started_by_user_id' => $this->priya->id, 'branch_name' => 'yak/widgets-1', 'pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9]);
    $run = app(ThreadTurns::class)->start($context['task'], 'Add the export', $this->priya, null);
    $request = app(ThreadTurns::class)->steer($context['thread'], 'Rename the helper', $this->jonas, null, null, 'thread', null, true);
    $note = PendingSteeringMessage::queueFor($context['task'], 'CI failed on an earlier push', 'ci');
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    Thread::query()->whereKey($context['thread']->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null, 'blocked_reason' => ThreadBlockReason::UsageLimit->value, 'blocked_at' => now()]);

    $child = app(FollowUpTaskFactory::class)->create($context['task'], 'Also drop the column', 'slack', authorName: 'Sam Example');
    $job = new RunFollowUpJob($child);
    $job->withFakeQueueInteractions();
    $job->handle();

    expect(TaskRun::query()->where('yak_task_id', $child->id)->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->whereKey($request->id)->exists())->toBeTrue()
        ->and(PendingSteeringMessage::query()->whereKey($note->id)->exists())->toBeTrue()
        ->and(ThreadTurnMessage::query()->where('state', TurnMessageState::Cancelled)->count())->toBe(0);
    $job->assertReleased(300);
});

it('a message to a usage-limited idle thread waits on its pending turn and is sent once when the limit resets', function () {
    $context = pendingRunYak(['repo' => 'acme/widgets', 'source' => 'dashboard', 'started_by_user_id' => $this->priya->id]);
    $thread = $context['thread'];
    Thread::query()->whereKey($thread->id)->update(['blocked_reason' => ThreadBlockReason::UsageLimit->value, 'blocked_at' => now()]);
    ClaudeAccount::query()->whereKey($thread->claude_account_id)->update(['usage_limit_resets_at' => now()->addHour()]);

    app(ThreadMessageSender::class)->send($thread->refresh(), $this->priya, new ThreadMessageInput('Use the staging bucket', null, null, '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11', MessageDelivery::Steer, null));

    expect(array_column($context['sent'], 'command'))->not->toContain('turn')
        ->and(TaskRun::query()->where('thread_id', $thread->id)->sole()->turn_state)->toBe(TurnState::Pending);

    $this->travel(2)->hours();
    app(ThreadBlockClearer::class)->clearResolved();
    app(ThreadTurns::class)->resumeWaiting();
    app(ThreadTurns::class)->resumeWaiting();

    $turns = array_values(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'));

    expect($turns)->toHaveCount(1)
        ->and($turns[0]['text'])->toContain('Use the staging bucket');
});
