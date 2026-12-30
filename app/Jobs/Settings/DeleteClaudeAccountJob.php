<?php

namespace App\Jobs\Settings;

use App\Enums\RunnerState;
use App\Enums\TurnState;
use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\Threads\ThreadCommands;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes a Claude account. Resting runners on its secret are killed first, so none stays warm on a secret
 * that no longer exists.
 */
class DeleteClaudeAccountJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly int $accountId, public readonly int $actionRunId)
    {
        $this->onQueue('yak-interactive');
    }

    public static function runKind(ClaudeAccount $account): string
    {
        return "claude-account.delete:{$account->id}";
    }

    public function handle(ThreadCommands $commands): void
    {
        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        $account = ClaudeAccount::query()->find($this->accountId);

        if ($account === null) {
            $run->succeed();

            return;
        }

        $run->heartbeat('Stopping the runners that use it…');
        $activeStates = [TurnState::Pending, TurnState::WaitingForAccount, TurnState::WaitingForSandbox, TurnState::Running];

        Thread::query()
            ->withoutVisibilityScope()
            ->where(fn (Builder $threads) => $threads->where('claude_account_id', $account->id)->orWhere('runner_claude_account_id', $account->id))
            ->where('runner_state', '!=', RunnerState::None)
            ->whereDoesntHave('runs', fn ($runs) => $runs->whereIn('turn_state', $activeStates))
            ->get()
            ->each(function (Thread $thread) use ($commands): void {
                try {
                    $commands->kill($thread);
                    $thread->forceFill(['runner_state' => RunnerState::None])->save();
                } catch (Throwable $exception) {
                    Log::warning('Could not stop a runner while removing a Claude account', ['thread_id' => $thread->id, 'exception' => $exception::class]);
                }
            });

        $run->heartbeat('Removing the account…');
        $account->delete();
        $run->succeed();
    }
}
