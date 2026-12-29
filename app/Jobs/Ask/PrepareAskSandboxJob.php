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

    public function __construct(public readonly int $personId, public readonly int $repositoryId, public readonly int $pullRequest = 0, public readonly ?string $headSha = null)
    {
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
