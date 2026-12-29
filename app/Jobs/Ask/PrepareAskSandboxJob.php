<?php

namespace App\Jobs\Ask;

use App\Models\Repository;
use App\Models\User;
use App\Services\Ask\AskSandboxes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Starts a person's sandbox before Claude asks for it, so the first command does not wait for all of it. */
class PrepareAskSandboxJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    // Not promoted: a job of the previous release has neither, and unserialize skips the constructor and its defaults.
    public int $pullRequest = 0;

    public ?string $headSha = null;

    public function __construct(public readonly int $personId, public readonly int $repositoryId, int $pullRequest = 0, ?string $headSha = null)
    {
        $this->pullRequest = $pullRequest;
        $this->headSha = $headSha;
        $this->onQueue('yak-ask');
    }

    public function handle(AskSandboxes $sandboxes): void
    {
        $person = User::query()->find($this->personId);
        $repository = Repository::query()->find($this->repositoryId);

        if ($person !== null && $repository !== null) {
            $sandboxes->sandboxFor($person, $repository, $this->pullRequest, $this->headSha);
        }
    }
}
