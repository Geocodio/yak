<?php

use App\DataTransferObjects\ExistingWork;
use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\TaskMode;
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

it('refuses existing work when arranging makes another repo the primary', function (string $public, ?array $existingWork, string $field) {
    $threadsBefore = Thread::query()->withoutGlobalScopes()->count();

    try {
        existingWorkLimitsStart($public, $existingWork === null ? new ExistingWork('try/footer') : existingWorkLimitsPullRequest(), [['repo' => 'acme/inner', 'role' => 'changes']]);
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors)->toBe([$field => [RepositoryMix::separateThread($public)]])
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe($threadsBefore);
})->with([
    'pull request of a public repo' => ['acme/open', [], 'pull_request'],
    'branch of a public repo' => ['acme/open', null, 'branch'],
    'pull request of a repo of unknown visibility' => ['acme/unknown', [], 'pull_request'],
]);

it('keeps existing work on a public repo that stays the primary, as a limited thread', function () {
    $thread = existingWorkLimitsStart('acme/open', existingWorkLimitsPullRequest());

    expect($thread->repo)->toBe('acme/open')
        ->and($thread->hasPublicRepoLimits())->toBeTrue()
        ->and($thread->branch)->toBe('pricing-table')
        ->and($thread->builds_on_existing_branch)->toBeTrue();
});

it('keeps existing work on a private repo that stays the primary next to a public one', function () {
    $thread = existingWorkLimitsStart('acme/inner', new ExistingWork('try/footer'), [['repo' => 'acme/open', 'role' => 'context']]);

    expect($thread->repo)->toBe('acme/inner')
        ->and($thread->hasPublicRepoLimits())->toBeFalse()
        ->and($thread->branch)->toBe('try/footer');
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

it('never lists a public or unknown repo for a direct push in a thread without limits', function () {
    expect(existingWorkLimitsPushList(['acme/inner', 'acme/open', 'acme/unknown']))->toBe(['acme/inner']);
});

it('lists at most its own repo for a direct push in a limited thread', function () {
    expect(existingWorkLimitsPushList(['acme/open', 'acme/inner']))->toBe(['acme/open'])
        ->and(existingWorkLimitsPushList(['acme/unknown']))->toBe(['acme/unknown']);
});

it('lists nothing once the repo of a thread with private access turned public', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/turning', 'github_full_name' => 'acme/turning']);
    $thread = Thread::factory()->create(['repo' => 'acme/turning']);
    $repository->forceFill(['github_visibility' => 'public'])->save();
    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturnTrue();
    app()->instance(GitHubWriteAccess::class, $writeAccess);
    $user = User::factory()->create();
    $task = YakTask::factory()->pending()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id, 'started_by_user_id' => $user->id, 'source' => 'dashboard']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/turning']);

    expect($thread->fresh()->lostPrivateAccess())->toBeTrue()
        ->and(YakPromptBuilder::pushableRepositories($task, $thread->fresh()))->toBe([]);
});

it('does not promise a direct push in the prompt of a public repo it may not name', function () {
    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturnTrue();
    app()->instance(GitHubWriteAccess::class, $writeAccess);
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'acme/inner']);
    $task = YakTask::factory()->pending()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id, 'started_by_user_id' => $user->id, 'source' => 'dashboard']);

    foreach (['acme/inner', 'acme/open'] as $slug) {
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $slug]);
    }

    expect(YakPromptBuilder::systemPrompt($task, thread: $thread->fresh()))
        ->toContain('tag of acme/inner, and only of those repositories')
        ->not->toContain('acme/open, ')
        ->not->toContain('acme/inner, acme/open');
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
        ->and(TaskRun::query()->where('thread_id', $thread->id)->exists())->toBeFalse();
});
