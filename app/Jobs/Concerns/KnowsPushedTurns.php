<?php

namespace App\Jobs\Concerns;

use App\Contracts\SandboxShell;
use App\Models\TaskRun;
use App\Services\IncusSandboxManager;

trait KnowsPushedTurns
{
    /**
     * Whether GitHub already has the commit that this turn made. The work of a sub-thread is pushed the moment its turn
     * ends, so a sandbox that matches GitHub does not mean that the turn changed nothing.
     */
    private function isCommitOfTurnPushed(SandboxShell $shell, string $container): bool
    {
        $primary = $this->task->thread?->primaryRepository;
        $run = TaskRun::query()->where('yak_task_id', $this->task->id)->latest('id')->first();

        if ($primary === null || $run === null) {
            return false;
        }

        $head = trim($shell->run($container, 'cd ' . IncusSandboxManager::workspacePath() . ' && git rev-parse HEAD', timeout: 10)->output());

        return $primary->receivedCommitSince($head, $run->agent_started_at ?? $run->started_at);
    }
}
