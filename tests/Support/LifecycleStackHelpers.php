<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\ThreadSandboxState;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Repos\RepositoryAccess;

/**
 * A main thread in acme/widgets with a running sandbox and one Claude account.
 *
 * @param  array<string, mixed>  $attributes
 */
function stackLifeParent(array $attributes = []): Thread
{
    Repository::query()->where('slug', 'acme/widgets')->exists() || Repository::factory()->create(['slug' => 'acme/widgets']);

    $parent = Thread::factory()->create([
        'repo' => 'acme/widgets',
        'title' => 'Ship the widget',
        'branch' => 'yak/parent',
        'sandbox_container' => 'yak-thread-parent',
        'sandbox_state' => ThreadSandboxState::Running,
        'claude_account_id' => $attributes['claude_account_id'] ?? ClaudeAccount::factory()->create()->id,
        ...$attributes,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => $parent->repo]);

    return $parent;
}

/** Yak reaches every repository and everyone can open it, with no call to GitHub. */
function stackLifeOpenRepositoryAccess(): void
{
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true);
        }

        public function refusalForThread(Thread $thread, string $slug): ?string
        {
            return null;
        }
    });
}
