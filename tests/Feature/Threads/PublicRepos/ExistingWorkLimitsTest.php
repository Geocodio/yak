<?php

use App\DataTransferObjects\ExistingWork;
use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Exceptions\ThreadActionRefused;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Queue::fake();
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => new RepositoryAccessResult(true), 'state' => 'ready'];
        }
    });
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    Repository::factory()->unknownVisibility()->create(['slug' => 'acme/unknown', 'github_full_name' => 'acme/unknown']);
    Repository::factory()->create(['slug' => 'acme/inner', 'github_full_name' => 'acme/inner']);
});

function existingWorkLimitsStart(string $repo, ?ExistingWork $existingWork, array $extras = []): Thread
{
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $user->id]);

    return app(ThreadStarter::class)->start($user, $repo, TaskMode::Fix, 'Finish it', $account->id, null, extraRepositories: $extras, existingWork: $existingWork);
}

function existingWorkLimitsPullRequest(): ExistingWork
{
    return new ExistingWork('pricing-table', ['number' => 482, 'title' => 'Add a pricing table', 'html_url' => 'https://github.com/acme/open/pull/482', 'state' => 'open']);
}

it('refuses existing work when arranging makes another repo the primary', function (): void {
    foreach ([
        ['acme/open', existingWorkLimitsPullRequest(), 'pull_request'],
        ['acme/open', new ExistingWork('try/footer'), 'branch'],
        ['acme/unknown', existingWorkLimitsPullRequest(), 'pull_request'],
    ] as [$public, $existingWork, $field]) {
        $errors = [];

        try {
            existingWorkLimitsStart($public, $existingWork, [['repo' => 'acme/inner', 'role' => 'changes']]);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
        }

        expect($errors)->toBe([$field => [RepositoryMix::separateThread($public)]]);
    }

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('keeps existing work on a repo that stays the primary, limited only when that repo is public', function (): void {
    $public = existingWorkLimitsStart('acme/open', existingWorkLimitsPullRequest());
    $private = existingWorkLimitsStart('acme/inner', new ExistingWork('try/footer'), [['repo' => 'acme/open', 'role' => 'context']]);

    expect($public->repo)->toBe('acme/open')
        ->and($public->hasPublicRepoLimits())->toBeTrue()
        ->and($public->branch)->toBe('pricing-table')
        ->and($public->builds_on_existing_branch)->toBeTrue()
        ->and($private->repo)->toBe('acme/inner')
        ->and($private->hasPublicRepoLimits())->toBeFalse()
        ->and($private->branch)->toBe('try/footer');
});

/**
 * @param  list<string>  $slugs  the repos of the thread; the first is the primary
 */
function existingWorkLimitsPushList(array $slugs, array $attributes = []): array
{
    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturnTrue();
    app()->instance(GitHubWriteAccess::class, $writeAccess);

    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => $slugs[0], ...$attributes]);
    $task = YakTask::factory()->pending()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id, 'started_by_user_id' => $user->id, 'source' => 'dashboard']);

    foreach ($slugs as $slug) {
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $slug]);
    }

    $list = YakPromptBuilder::pushableRepositories($task, $thread->fresh());
    sort($list);

    return $list;
}

it('lists for a direct push never a public or unknown extra repo, and in a limited thread at most its own repo', function (): void {
    expect(existingWorkLimitsPushList(['acme/inner', 'acme/open', 'acme/unknown']))->toBe(['acme/inner'])
        ->and(existingWorkLimitsPushList(['acme/open', 'acme/inner']))->toBe(['acme/open'])
        ->and(existingWorkLimitsPushList(['acme/unknown']))->toBe(['acme/unknown']);

    $thread = Thread::query()->withoutGlobalScopes()->where('repo', 'acme/inner')->firstOrFail();
    $task = YakTask::query()->where('thread_id', $thread->id)->firstOrFail();

    expect(YakPromptBuilder::systemPrompt($task, thread: $thread))
        ->toContain('tag of acme/inner, and only of those repositories')
        ->not->toContain('acme/open, ')
        ->not->toContain('acme/inner, acme/open');
});

it('lists nothing once the repo of a thread with private access turned public', function (): void {
    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturnTrue();
    app()->instance(GitHubWriteAccess::class, $writeAccess);
    $thread = Thread::factory()->create(['repo' => 'acme/inner']);
    Repository::query()->where('slug', 'acme/inner')->update(['github_visibility' => GitHubVisibility::Public]);
    $user = User::factory()->create();
    $task = YakTask::factory()->pending()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id, 'started_by_user_id' => $user->id, 'source' => 'dashboard']);
    Repository::factory()->create(['slug' => 'acme/vault', 'github_full_name' => 'acme/vault']);

    // The second repo is still private; it stays out as well.
    foreach (['acme/inner', 'acme/vault'] as $slug) {
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $slug]);
    }

    expect($thread->fresh()->lostPrivateAccess())->toBeTrue()
        ->and(YakPromptBuilder::pushableRepositories($task, $thread->fresh()))->toBe([]);
});

it('starts no turn from the answer to an open question of a thread that lost its private access', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/answers', 'github_full_name' => 'acme/answers']);
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'acme/answers', 'owner_user_id' => $user->id, 'created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id]);
    $thread->forceFill(['open_questions' => [['id' => 'q1', 'userId' => $user->id, 'runId' => null, 'questions' => [['text' => 'Use the new endpoint?', 'options' => ['New', 'Old']]]]]])->save();
    $repository->forceFill(['github_visibility' => 'public'])->save();

    try {
        app(ThreadOpenQuestions::class)->answer($thread->fresh(), $user, ['New'], 'q1');
    } catch (Throwable $exception) {
        // The refusal is the answer; what matters is that nothing ran.
    }

    expect($thread->fresh()->lostPrivateAccess())->toBeTrue()
        ->and(fn () => app(ThreadTurns::class)->start($thread->headTask(), 'Go on.', null, null))->toThrow(ThreadActionRefused::class)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->exists())->toBeFalse();
});
