<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadSandboxState;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\YakToolRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);

    Repository::workspace();
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => Repository::WORKSPACE_SLUG, 'branch' => null]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response([
            'token' => 'ghs_scoped',
            'expires_at' => now()->addHour()->toIso8601String(),
            'repository_selection' => 'selected',
            'repositories' => [['name' => 'docs']],
            'permissions' => $request->data()['permissions'] ?? ['contents' => 'read', 'metadata' => 'read'],
        ], 201),
        'api.github.com/app/installations/42' => Http::response(['permissions' => ['contents' => 'write', 'metadata' => 'read']]),
        'api.github.com/repos/acme/docs' => Http::response(['description' => null, 'topics' => []]),
        'api.github.com/repos/*' => Http::response([], 404),
    ]);
});

function queueWorkspaceSetup(): void
{
    $sandbox = app(SandboxManager::class);
    foreach (range(1, 4) as $ignored) {
        $sandbox->queueExecResult(Process::result());
    }
    $sandbox->queueExecResult(Process::result("@@YAK_BEGIN 0\n\n@@YAK_EXIT 0 0 3\n"));
    $sandbox->queueExecResult(Process::result("@@YAK_INSPECT 0\n@@YAK_HEAD\nabc\n@@YAK_CONFIG\n\n@@YAK_FILES\n\n@@YAK_END\n"));
}

it('add_repository joins a repository with its own branch and pull request', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    queueWorkspaceSetup();

    $result = app(YakToolRouter::class)->handle($this->thread, new YakToolCall('call-1', 'add_repository', ['repo' => 'acme/docs', 'reason' => 'The docs need the change']));

    $row = $this->thread->repositories()->where('repo', 'acme/docs')->firstOrFail();
    expect($result->isError)->toBeFalse()
        ->and($row->role)->toBe(RepositoryRole::Changes)
        ->and($row->setup_status)->toBe(RepositorySetupStatus::Ready)
        ->and($row->branch)->toBe("yak/thread-{$this->thread->id}")
        ->and($row->getsPullRequest())->toBeTrue()
        ->and($this->thread->refresh()->branch)->toBeNull();
});

it('does not hand out the workspace as a repository to add', function () {
    $result = app(YakToolRouter::class)->handle($this->thread, new YakToolCall('call-2', 'add_repository', ['repo' => Repository::WORKSPACE_SLUG]));

    expect($result->isError)->toBeTrue()
        ->and($this->thread->repositories()->count())->toBe(1);
});
