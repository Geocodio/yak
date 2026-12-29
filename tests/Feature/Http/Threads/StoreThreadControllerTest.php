<?php

use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\RunYakJob;
use App\Jobs\SetupYakJob;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Linear\LinearTickets;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    Queue::fake();
});

/** Posts the start form as the signed-in person, who gets an account of their own. */
function postNewThread(array $input = []): TestResponse
{
    $user = test()->user;
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id]);

    return test()->actingAs($user)->post(route('threads.store'), ['repo' => 'acme/widgets', 'mode' => 'fix', 'description' => 'Fix the bug', 'claude_account_id' => $account->id, ...$input]);
}

function startedThread(): Thread
{
    return Thread::query()->latest('id')->firstOrFail();
}

it('starts a thread with the picked account, model and effort, and remembers the picks', function () {
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    Repository::factory()->create(['slug' => 'acme/lib']);

    $response = $this->actingAs($this->user)->post(route('threads.store'), [
        'repo' => 'acme/widgets', 'mode' => 'fix', 'description' => 'Fix the bug', 'claude_account_id' => $account->id, 'model' => 'haiku', 'effort' => 'high',
        'repositories' => [['repo' => 'acme/lib', 'role' => 'context']],
    ]);

    $thread = startedThread();
    $response->assertRedirect(route('threads.show', $thread));
    expect($thread->claude_account_id)->toBe($account->id)
        ->and($thread->model)->toBe('haiku')
        ->and($thread->effort)->toBe('high')
        ->and($thread->visibility)->toBe(ThreadVisibility::Team)
        ->and($thread->publish_acknowledged_at)->toBeNull()
        ->and($this->user->fresh()->last_thread_picks)->toBe(['repo' => 'acme/widgets', 'repositories' => [['repo' => 'acme/lib', 'role' => 'context']]]);
    Queue::assertNotPushed(ResolveExistingWorkJob::class);
    Queue::assertNotPushed(LinkThreadLinearIssueJob::class);
});

it('starts a thread from a former slug on the current slug', function () {
    Repository::query()->where('slug', 'acme/widgets')->firstOrFail()->slugAliases()->create(['slug' => 'acme/gadgets']);

    postNewThread(['repo' => 'acme/gadgets'])->assertSessionHasNoErrors();

    expect(startedThread()->repo)->toBe('acme/widgets');
});

it('stores the files of a new thread against its first task', function () {
    Storage::fake('artifacts');

    postNewThread([
        'description' => 'Fix the bug [Image #1]',
        'attachments' => [UploadedFile::fake()->image('my shot?.png')],
        'attachment_refs' => ['Image #1'],
    ])->assertRedirect();

    $attachment = TaskAttachment::query()->sole();

    expect($attachment->yak_task_id)->toBe(startedThread()->tasks()->firstOrFail()->id)
        ->and($attachment->original_name)->toBe('my-shot.png')
        ->and($attachment->mime_type)->toBe('image/png')
        ->and($attachment->uploaded_by_user_id)->toBe($this->user->id)
        ->and($attachment->reference)->toBe('Image #1');
    Storage::disk('artifacts')->assertExists($attachment->disk_path);
});

it('rejects a bad value of the start form and starts nothing', function (Closure $input, string $field) {
    Repository::factory()->inactive()->create(['slug' => 'acme/old']);

    $form = ['repo' => 'acme/widgets', 'mode' => 'fix', 'description' => 'Fix the bug', ...$input()];
    $threads = Thread::query()->count();

    $this->actingAs($this->user)->post(route('threads.store'), $form)->assertSessionHasErrors($field);

    expect(Thread::query()->count())->toBe($threads)->and(TaskAttachment::query()->count())->toBe(0);
})->with([
    'no repository' => [fn () => ['repo' => ''], 'repo'],
    'an inactive repository' => [fn () => ['repo' => 'acme/old'], 'repo'],
    'an unknown repository' => [fn () => ['repo' => 'acme/none'], 'repo'],
    'an unknown mode' => [fn () => ['mode' => 'review'], 'mode'],
    'no description' => [fn () => ['description' => ''], 'description'],
    'two characters' => [fn () => ['description' => 'ab'], 'description'],
    'a description too long' => [fn () => ['description' => str_repeat('a', 10001)], 'description'],
    'pull request zero' => [fn () => ['pull_request' => 0], 'pull_request'],
    'pull request too large' => [fn () => ['pull_request' => 2147483648], 'pull_request'],
    'a branch too long' => [fn () => ['branch' => str_repeat('a', 256)], 'branch'],
    'a branch and a pull request' => [fn () => ['branch' => 'fix', 'pull_request' => 1], 'branch'],
    'eleven repositories' => [fn () => ['repositories' => array_map(fn (int $number) => ['repo' => "acme/{$number}", 'role' => 'context'], range(1, 11))], 'repositories'],
    'the primary as an extra' => [fn () => ['repositories' => [['repo' => 'acme/widgets', 'role' => 'context']]], 'repositories.0.repo'],
    'an extra twice' => [fn () => ['repositories' => [['repo' => 'acme/lib', 'role' => 'context'], ['repo' => 'acme/lib', 'role' => 'context']]], 'repositories.0.repo'],
    'an extra as primary role' => [fn () => ['repositories' => [['repo' => 'acme/lib', 'role' => 'primary']]], 'repositories.0.role'],
    'a ticket id in small letters' => [fn () => ['linear_issue' => 'eng-1'], 'linear_issue'],
    'an account that is no number' => [fn () => ['claude_account_id' => 'mine'], 'claude_account_id'],
    'an unknown model' => [fn () => ['model' => 'gpt'], 'model'],
    'an unknown effort' => [fn () => ['effort' => 'extreme'], 'effort'],
    'an unknown visibility' => [fn () => ['visibility' => 'public'], 'visibility'],
    'a follow-up of an open thread' => [fn () => ['follows' => Thread::factory()->create()->public_id], 'follows'],
    'a follow-up of a hidden thread' => [fn () => ['follows' => Thread::factory()->private()->closed()->create()->public_id], 'follows'],
    'nine files' => [fn () => ['attachments' => array_map(fn (int $number) => UploadedFile::fake()->create("{$number}.txt", 1), range(1, 9))], 'attachments'],
    'a file over 10 MB' => [fn () => ['attachments' => [UploadedFile::fake()->create('big.txt', 10241)]], 'attachments.0'],
    'a wrong file label' => [fn () => ['attachment_refs' => ['Picture 1']], 'attachment_refs.0'],
]);

it('accepts the largest values of the start form', function (array $input) {
    // The unknown mode keeps the request from starting a thread, so only the other fields are judged.
    $this->actingAs($this->user)->post(route('threads.store'), ['repo' => 'acme/widgets', 'mode' => 'none', 'description' => 'abc', ...$input])
        ->assertSessionHasErrors('mode')
        ->assertSessionDoesntHaveErrors(array_keys($input));
})->with([
    'shortest' => [['description' => 'abc', 'pull_request' => 1]],
    'longest' => [['description' => str_repeat('a', 10000), 'pull_request' => 2147483647, 'repositories' => array_map(fn (int $number) => ['repo' => "acme/{$number}", 'role' => 'changes'], range(1, 10))]],
    'longest branch' => [['branch' => str_repeat('a', 255)]],
]);

it('puts a missing or foreign account on the account field', function (bool $isForeign) {
    $account = $isForeign ? ClaudeAccount::factory()->create() : null;
    if ($isForeign) {
        ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    }

    $this->actingAs($this->user)->post(route('threads.store'), ['repo' => 'acme/widgets', 'mode' => 'research', 'description' => 'Look into it', 'claude_account_id' => $account?->id])
        ->assertSessionHasErrors('claude_account_id');

    expect(Thread::query()->count())->toBe(0);
})->with(['no account at all' => [false], 'the account of somebody else' => [true]]);

it('removes uploaded attachments when the start fails', function () {
    Storage::fake('artifacts');
    $this->mock(ThreadStarter::class)->shouldReceive('start')->once()->andThrow(new RuntimeException('boom'));

    $this->withoutExceptionHandling()->actingAs($this->user);

    expect(fn () => $this->post(route('threads.store'), [
        'repo' => 'acme/widgets', 'mode' => 'fix', 'description' => 'Fix the bug',
        'attachments' => [UploadedFile::fake()->image('shot.png')],
    ]))->toThrow(RuntimeException::class, 'boom');

    expect(TaskAttachment::query()->count())->toBe(0)->and(Storage::disk('artifacts')->allFiles())->toBe([]);
});

it('shows the first message as pending before the first turn writes its own', function () {
    postNewThread();
    $thread = startedThread();

    expect(ThreadMessagesData::for($thread))->toHaveCount(1)
        ->{0}->toMatchArray(['id' => 'initial-message', 'uuid' => null, 'state' => 'pending', 'text' => 'Fix the bug', 'authorName' => $this->user->name]);

    $run = TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->firstOrFail()->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Fix the bug']);

    expect(array_column(ThreadMessagesData::for($thread), 'id'))->toHaveCount(1)->not->toContain('initial-message');
});

it('lets the thread wait for a repository that is still being set up', function () {
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/pending']);

    postNewThread(['repo' => 'acme/pending'])->assertSessionHasNoErrors();

    expect(startedThread()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
});

it('queues a fresh setup for a repository whose setup failed, and lets the thread wait for it', function () {
    $repository = Repository::factory()->pendingSetup()->create(['slug' => 'acme/broken', 'setup_status' => 'failed']);

    postNewThread(['repo' => 'acme/broken'])->assertSessionHasNoErrors();

    expect(startedThread()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository)
        ->and($repository->fresh()->setup_status)->toBe('pending')
        ->and(YakTask::query()->where('mode', TaskMode::Setup)->where('repo', 'acme/broken')->count())->toBe(1);
    Queue::assertPushed(SetupYakJob::class);
    Queue::assertNotPushed(RunYakJob::class);
});

it('starts a private thread when picked and remembers that choice', function () {
    postNewThread(['visibility' => 'private'])->assertSessionHasNoErrors();

    expect(startedThread()->visibility)->toBe(ThreadVisibility::Private)
        ->and(startedThread()->publish_acknowledged_at)->not->toBeNull()
        ->and($this->user->fresh()->default_thread_visibility)->toBe(ThreadVisibility::Private);
});

it('keeps the follow-up of a private thread private whatever was picked', function () {
    $previous = Thread::factory()->private($this->user)->closed()->create();

    postNewThread(['follows' => $previous->public_id, 'visibility' => 'team'])->assertSessionHasNoErrors();

    expect(startedThread()->visibility)->toBe(ThreadVisibility::Private)
        ->and(startedThread()->follows_thread_id)->toBe($previous->id)
        ->and($this->user->fresh()->default_thread_visibility)->toBe(ThreadVisibility::Team);
});

it('starts an idea privately in the empty workspace and leaves the picks alone', function () {
    postNewThread(['mode' => 'idea', 'repo' => 'acme/widgets', 'branch' => 'fix', 'linear_issue' => 'ENG-1'])->assertSessionHasNoErrors();

    $thread = startedThread();
    expect($thread->repo)->toBe(Repository::WORKSPACE_SLUG)
        ->and($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->is_idea)->toBeTrue()
        ->and($thread->tasks()->firstOrFail()->mode)->toBe(TaskMode::Fix)
        ->and($this->user->fresh()->last_thread_picks)->toBeNull();
    Queue::assertNotPushed(ResolveExistingWorkJob::class);
    Queue::assertNotPushed(LinkThreadLinearIssueJob::class);
});

it('queues the check of the work that the thread continues', function (array $input, ?int $pullRequest, ?string $branch) {
    postNewThread($input)->assertSessionHasNoErrors();

    Queue::assertPushed(ResolveExistingWorkJob::class, fn (ResolveExistingWorkJob $job) => $job->threadId === startedThread()->id && $job->pullRequest === $pullRequest && $job->branch === $branch);
})->with([
    'a pull request' => [['pull_request' => '12'], 12, null],
    'a branch' => [['branch' => 'fix/cache'], null, 'fix/cache'],
]);

it('starts a thread for a Linear ticket with the text of the ticket and links it', function () {
    $this->mock(LinearTickets::class)->shouldReceive('startingText')->once()
        ->withArgs(fn (User $viewer, string $identifier, string $note, int $attachedImages) => $viewer->is($this->user) && $identifier === 'ENG-12' && $note === '' && $attachedImages === 2)
        ->andReturn(['title' => 'Cache is stale', 'text' => 'ENG-12: the cache is stale', 'images' => []]);
    Storage::fake('artifacts');

    postNewThread(['linear_issue' => 'ENG-12', 'description' => '', 'attachments' => [UploadedFile::fake()->image('shot.png')], 'attachment_refs' => ['Image #2']])
        ->assertSessionHasNoErrors();

    expect(startedThread()->title)->toBe('Cache is stale')
        ->and(startedThread()->tasks()->firstOrFail()->description)->toBe('ENG-12: the cache is stale');
    Queue::assertPushed(LinkThreadLinearIssueJob::class, 1);
});

it('starts nothing while Linear has not sent the text of the ticket', function () {
    $this->mock(LinearTickets::class)->shouldReceive('startingText')->once()->andReturnNull();

    postNewThread(['linear_issue' => 'ENG-12'])
        ->assertSessionHasErrors(['linear_issue' => 'Linear has not sent the text of ENG-12 yet. Your note is still here. Try again in a moment.']);

    expect(Thread::query()->count())->toBe(0);
});
