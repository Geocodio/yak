<?php

namespace App\Http\Controllers;

use App\Enums\TemplateCopyStatus;
use App\Http\Resources\ServersData;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Sandboxes\SandboxServers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Try again" on a failed template copy.
 */
class RetryTemplateCopyController extends Controller
{
    private const string NOT_FAILED = 'This copy is being removed or is no longer failed.';

    public function __invoke(Request $request, SandboxServers $servers, string $server, SandboxTemplateCopy $copy): RedirectResponse
    {
        abort_unless($copy->server === $server, 404);
        // The repository scope hides what this person cannot open on GitHub.
        abort_unless($copy->repository_id === null || Repository::query()->whereKey($copy->repository_id)->exists(), 404);
        // Refused before the row changes: the page hides the failed run of a row that waits.
        if (! $servers->isReachable($server)) {
            throw ValidationException::withMessages(['copy' => "{$server} gives no answer, so Yak cannot copy to it now."]);
        }

        if (SandboxServer::isDraining($server)) {
            throw ValidationException::withMessages(['copy' => "{$server} is draining, so Yak copies nothing to it."]);
        }

        if ($copy->status !== TemplateCopyStatus::Failed) {
            throw ValidationException::withMessages(['copy' => self::NOT_FAILED]);
        }

        /** @var User $user */
        $user = $request->user();

        ActionRuns::startAndDispatch($copy, ServersData::RUN_KIND, $user, function (ActionRun $run) use ($copy): void {
            // Stamped first, so the sync does not queue the copy too.
            if (! $copy->updateIfStatus(TemplateCopyStatus::Failed, ['status' => TemplateCopyStatus::Pending, 'last_attempt_at' => now()])) {
                $run->fail(self::NOT_FAILED);

                throw ValidationException::withMessages(['copy' => self::NOT_FAILED]);
            }

            CopyTemplateToServerJob::dispatch($copy->id, $run->id);
        });

        return back();
    }
}
