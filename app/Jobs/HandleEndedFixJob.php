<?php

namespace App\Jobs;

use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\DefaultBranchCi;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hands the failure back to a branch whose awaited fix ended without a merge. A job of its own, because it downloads the
 * log of every failed job. When GitHub fails the branch keeps waiting, and the next look at the waits starts this again.
 */
class HandleEndedFixJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 150;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly YakTask|ThreadRepository $holder)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->holder->getTable() . ':' . $this->holder->getKey();
    }

    public function handle(DefaultBranchCi $defaultBranchCi): void
    {
        try {
            $defaultBranchCi->handleEndedFix($this->holder);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Could not hand a failure back after its fix ended', ['holder' => $this->uniqueId(), 'error' => $exception->getMessage()]);
        }
    }
}
