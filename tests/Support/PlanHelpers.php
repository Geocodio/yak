<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\JointTestState;
use App\Enums\RepositoryRole;
use App\Enums\TurnState;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;

/**
 * A main thread in acme/app with the active repositories acme/app and acme/website; every repository can be reached.
 */
function planParent(array $attributes = []): Thread
{
    // The close after a merge is the one job these tests let run: they check that the family closes.
    Queue::fake()->except(CloseEndedThreadJob::class);

    foreach (['acme/app', 'acme/website'] as $slug) {
        Repository::query()->where('slug', $slug)->exists() || Repository::factory()->create(['slug' => $slug, 'is_active' => true]);
    }

    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true);
        }
    });

    $parent = Thread::factory()->create(['repo' => 'acme/app', 'branch' => 'yak/plan', 'claude_account_id' => ClaudeAccount::factory()->create()->id, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary]);
    YakTask::factory()->create(['thread_id' => $parent->id]);

    return $parent;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function planPart(string $key, array $overrides = []): array
{
    return ['key' => $key, 'name' => ucfirst($key), 'title' => "Build the {$key} part", 'repo' => 'acme/app', 'brief' => "Do the {$key} work.", ...$overrides];
}

/**
 * @param  list<array<string, mixed>>  $parts
 * @param  array<string, mixed>  $extra
 */
function proposePlan(Thread $thread, array $parts, array $extra = [], string $callId = 'c1'): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall($callId, 'propose_plan', ['headline' => 'Add the export', 'parts' => $parts, ...$extra]));
}

/** The running turn of the main thread in which Yak asks for the test of all parts. */
function jointTestTurn(Thread $parent): TaskRun
{
    $plan = ThreadPlan::query()->where('thread_id', $parent->id)->sole();
    $plan->forceFill(['joint_test_state' => JointTestState::Running])->save();
    $run = TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $parent->tasks()->value('id'), 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'source' => PendingSteeringMessage::STACK_SOURCE, 'send_key' => "joint-test-{$plan->id}-1"]);

    return $run;
}
