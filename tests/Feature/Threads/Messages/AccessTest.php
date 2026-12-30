<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
use App\Http\Middleware\EnsureThreadDriveRights;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadRecovery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

require_once __DIR__ . '/Helpers.php';

beforeEach(function () {
    Queue::fake();
});

/**
 * A thread in a repository that only its member can open on GitHub.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: Thread, 1: User}
 */
function messageRewriteRepositoryThread(array $attributes = []): array
{
    askGitHubWhoOpensRepositories();
    $member = User::factory()->create();
    $repository = Repository::factory()->create();
    letOpen($repository, RepositoryPermission::Read, $member);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $member->id, ...$attributes]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);

    return [$thread, $member];
}

function messageRewritePlainInput(string $text = 'Hello', ?string $intent = null, string $source = 'thread'): ThreadMessageInput
{
    return new ThreadMessageInput($text, null, $intent, null, MessageDelivery::Steer, null, source: $source);
}

function messageRewriteNothingSent(): int
{
    return PendingSteeringMessage::query()->count() + TaskRun::query()->withoutGlobalScopes()->count() + TaskAttachment::query()->withoutGlobalScopes()->count()
        + Thread::query()->withoutVisibilityScope()->whereNotNull('continued_from_thread_id')->count();
}

it('answers 404 and keeps nothing when somebody who cannot open the repository writes, attaches, clears, retries or discards', function (string $routeName, array $payload) {
    Storage::fake('artifacts');
    [$thread, $member] = messageRewriteRepositoryThread();
    expect($member->can('drive', $thread))->toBeTrue();
    $outsider = User::factory()->admin()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $outsider->id]);
    $files = ($payload['file'] ?? false) ? ['attachments' => [UploadedFile::fake()->image('shot.png')]] : [];
    unset($payload['file']);

    $this->actingAs($outsider)->post(route($routeName, $thread), [...$payload, ...$files])->assertNotFound();

    expect(messageRewriteNothingSent())->toBe(0);
})->with([
    'a message with a file' => ['threads.messages.store', ['message' => 'Hello', 'file' => true]],
    'the clear command' => ['threads.messages.store', ['message' => '/clear']],
    'an empty message, before it is validated' => ['threads.messages.store', ['message' => '']],
    'retry of a waiting message' => ['threads.messages.retry', []],
    'discard of a waiting message' => ['threads.messages.discard', []],
    'retry of a failed request' => ['threads.retry', []],
]);

it('refuses to send for somebody who cannot open the repository, also without the web route', function (string $text) {
    [$thread] = messageRewriteRepositoryThread();

    expect(fn () => app(ThreadMessageSender::class)->send($thread, User::factory()->create(), messageRewritePlainInput($text)))
        ->toThrow(ThreadActionRefused::class, 'You cannot send messages to this thread.')
        ->and(messageRewriteNothingSent())->toBe(0);
})->with(['a message' => 'Hello', 'the clear command' => '/clear']);

it('lets only the owner and the people a private thread is shared with send into it', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    $guest = User::factory()->create();

    $this->actingAs($guest)->post(route('threads.messages.store', $thread), ['message' => 'Hello'])->assertNotFound();
    expect(TaskRun::query()->count())->toBe(0);

    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    $this->actingAs($guest)->post(route('threads.messages.store', $thread), ['message' => 'Hello'])->assertSessionHas('success', 'Message sent.');

    expect(TaskRun::query()->sole()->driver_user_id)->toBe($guest->id);
});

it('does not continue an old thread into a thread that the sender may not drive', function (bool $isContinuation) {
    $owner = User::factory()->create();
    $legacy = Thread::factory()->create(['is_legacy' => true, 'status' => ThreadStatus::Closed]);
    $private = Thread::factory()->private()->create(['owner_user_id' => $owner->id, 'continued_from_thread_id' => $isContinuation ? $legacy->id : null, 'status' => $isContinuation ? ThreadStatus::Closed : ThreadStatus::Open]);
    $root = YakTask::factory()->success()->create(['thread_id' => $isContinuation ? $legacy->id : $private->id, 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);
    $legacy->forceFill(['legacy_root_task_id' => $root->id])->save();

    expect(fn () => app(ThreadMessageSender::class)->send($legacy->refresh(), User::factory()->create(), messageRewritePlainInput()))
        ->toThrow(ThreadActionRefused::class, 'You cannot send messages to this thread.')
        ->and(YakTask::query()->count())->toBe(1)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
})->with(['the thread that already continues it' => true, 'the thread of its newest task' => false]);

it('does not let a message of Claude start stopped or closed old work again', function (array $threadAttributes, string $taskStatus) {
    $thread = Thread::factory()->create($threadAttributes);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => $taskStatus]);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, User::factory()->create(), messageRewritePlainInput(source: PendingSteeringMessage::AGENT_SOURCE)))
        ->toThrow(ThreadActionRefused::class, 'This work stopped. A person starts it again from the thread page.')
        ->and(messageRewriteNothingSent())->toBe(0);
})->with([
    'a failed task' => [[], 'failed'],
    'a closed thread from before threads' => [['is_legacy' => true, 'status' => ThreadStatus::Closed], 'success'],
]);

it('publishes a private thread from a message only for its owner and with the acknowledgement', function (bool $isOwner, bool $isAcknowledged, ?string $refusal, string $exception = ThreadActionRefused::class) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    [$thread] = threadWithTask();
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id])->save();
    $sender = $isOwner ? $owner : User::factory()->create();

    if (! $isOwner) {
        ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $sender->id]);
    }
    $input = new ThreadMessageInput('x', null, 'record_walkthrough_and_open_pr', null, MessageDelivery::Steer, null, $isAcknowledged);

    if ($refusal === null) {
        expect(app(ThreadMessageSender::class)->send($thread, $sender, $input)->status)->toBe('sent');
    } else {
        expect(fn () => app(ThreadMessageSender::class)->send($thread, $sender, $input))->toThrow($exception, $refusal)
            ->and(TaskRun::query()->count())->toBe(0);
    }
})->with([
    'the owner who acknowledged' => [true, true, null],
    'the owner who did not' => [true, false, 'private', ValidationException::class],
    'a person it is shared with' => [false, true, 'Only Jane Cooper can publish it to GitHub.'],
]);

it('continues a turn only for a person who may view and drive the thread', function (string $ability, ?int $status) {
    [$thread] = threadWithTask();
    $this->mock(ThreadRecovery::class)->shouldNotReceive('continueTurn');
    $ability === 'view'
        ? Gate::before(fn (User $user, string $asked): ?bool => $asked === 'view' ? false : null)
        : $this->partialMock(ThreadAccess::class)->shouldReceive('canDrive')->andReturnFalse();
    $this->withoutMiddleware(EnsureThreadDriveRights::class);

    $response = $this->actingAs(User::factory()->create())->post(route('threads.continue', $thread));

    $status === null ? $response->assertSessionHas('error', 'You cannot continue this thread.') : $response->assertStatus($status);
})->with(['may not view' => ['view', 404], 'may not drive' => ['drive', null]]);
