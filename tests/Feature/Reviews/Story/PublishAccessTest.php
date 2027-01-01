<?php

use App\Enums\GitHubVisibility;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

it('lets only the owner publish a private thread until that was confirmed, then everybody who can open it', function (): void {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    $mayPublish = fn (User $user): bool => rescue(function () use ($thread, $user): bool {
        app(OpenPullRequest::class)->assertMayPublish($thread->refresh(), $user);

        return true;
    }, false, report: false);

    expect([$mayPublish($owner), $mayPublish($guest)])->toBe([true, false]);

    ThreadPublishGuard::acknowledge($thread);

    expect($mayPublish($guest))->toBeTrue();
});

it('sends nothing to GitHub from a repository that the thread may not publish', function (bool $primaryBecamePublic, ?string $pushed, bool $isSent): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $primaryBecamePublic && Repository::query()->where('slug', 'acme/app')->sole()->update(['github_visibility' => GitHubVisibility::Public]);
    $calls = 0;

    $result = ThreadPublishGuard::publish($thread, function () use (&$calls): void {
        $calls++;
    }, $pushed);

    expect([$result, $calls])->toBe([$isSent, (int) $isSent]);
})->with([
    'its own private repository' => [false, null, true],
    'a public repository from a thread without the limits' => [false, 'acme/open', false],
    'an unknown repository' => [false, 'acme/unknown', false],
    'its repository that became public' => [true, null, false],
]);

it('starts the recording that was asked for once the pull request is open', function (): void {
    Queue::fake();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn');
    [$thread] = threadWithTask();
    $thread->update(['walkthrough_requested_at' => now()]);
    $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    app(ThreadPullRequestSync::class)->recordOpened($row, 5, "https://github.com/{$thread->repo}/pull/5", 'Add the report');

    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1);
});
