<?php

namespace App\Jobs\Threads;

use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Acts on a red CI result that arrived in a web request: whether the failing checks are required is read from GitHub
 * here, never in the request, and the result then goes on as a pass (only optional checks failed) or a failure.
 */
class SettleCiFailureJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $threadRepositoryId, public readonly ?string $output, public readonly ?string $commitSha)
    {
        $this->onQueue('default');
    }

    public function handle(RepositoryCiRetry $retry): void
    {
        $row = ThreadRepository::query()->find($this->threadRepositoryId);

        if ($row !== null) {
            $retry->handleResult($row, false, $this->output, $this->commitSha);
        }
    }
}
